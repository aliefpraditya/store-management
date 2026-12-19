<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Enums\StockReferenceType;
use App\Exceptions\StockLedgerException;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Services\StockLayers\StockLayerHint;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The only writer of the stock ledger: every change to `stocks` goes together with a `stock_movements` row.
 * All quantities are in the product's base unit; a product with a sealed pack unit also moves whole packs. Callers wrap it in their own transaction, because a stock
 * change is always part of a bigger document (an opname, a sale).
 */
class StockService
{
    public function __construct(private readonly StockLayerService $layers) {}

    /**
     * How often a transaction that locks stock rows is run when it loses a deadlock. A retry is safe because the
     * whole document rolls back first.
     */
    public const DEADLOCK_ATTEMPTS = 3;

    /**
     * Locks the stock row (creating it at zero) and returns its quantity; the lock lasts until the
     * surrounding transaction ends, so the quantity cannot change before {@see self::record()}.
     *
     * The row is locked first and only inserted when missing: an `insertOrIgnore` on an existing row takes a
     * shared lock, and two registers selling the same product would then deadlock upgrading it. Two writers
     * creating the same missing row can still deadlock on each other's gap lock, hence {@see self::DEADLOCK_ATTEMPTS}.
     */
    public function lockedQuantity(int $productId, int $warehouseId): string
    {
        $lockedQuantity = $this->lockStockRow($productId, $warehouseId);

        if ($lockedQuantity === null) {
            Stock::query()->insertOrIgnore([
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'quantity' => 0,
                'updated_at' => now(),
            ]);

            $lockedQuantity = $this->lockStockRow($productId, $warehouseId);
        }

        return (string) $lockedQuantity;
    }

    /**
     * {@see self::lockedQuantity()} for many products of one warehouse at once: one locking query for the rows that
     * exist, one insert for those that do not, and a second lock for the new ones. The rows are locked in product
     * order, the same order a sale locks them in, so the two do not deadlock on existing rows.
     *
     * @param  list<int>  $productIds
     * @return array<int, string> locked quantity by product id
     */
    public function lockedQuantities(array $productIds, int $warehouseId): array
    {
        return array_map(fn (array $stock): string => $stock['quantity'], $this->lockedStocks($productIds, $warehouseId));
    }

    /**
     * {@see self::lockedQuantities()} with the number of whole sealed packs of each row, read in the same locking query: a
     * second read would be a plain one, which can show an older version of the row than the lock does.
     *
     * @param  list<int>  $productIds
     * @return array<int, array{quantity: string, intact_packs: int}> by product id
     */
    public function lockedStocks(array $productIds, int $warehouseId): array
    {
        $lockedStocks = $this->lockStockRows($productIds, $warehouseId);
        $missingProductIds = array_values(array_diff($productIds, array_keys($lockedStocks)));

        if ($missingProductIds !== []) {
            Stock::query()->insertOrIgnore(array_map(fn (int $productId): array => [
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'quantity' => 0,
                'updated_at' => now(),
            ], $missingProductIds));

            $lockedStocks += $this->lockStockRows($missingProductIds, $warehouseId);
        }

        return $lockedStocks;
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, array{quantity: string, intact_packs: int}>
     */
    private function lockStockRows(array $productIds, int $warehouseId): array
    {
        return Stock::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->orderBy('product_id')
            ->lockForUpdate()
            ->get(['product_id', 'quantity', 'intact_packs'])
            ->mapWithKeys(fn (Stock $stock): array => [$stock->product_id => ['quantity' => (string) $stock->quantity, 'intact_packs' => (int) $stock->intact_packs]])
            ->all();
    }

    private function lockStockRow(int $productId, int $warehouseId): mixed
    {
        return Stock::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->lockForUpdate()
            ->value('quantity');
    }

    /**
     * Starts counting whole packs for a product whose sealed pack unit was just set, changed or removed: each stock row is
     * given as many packs as fit in its quantity (a guess that the next opname corrects), or none when the product no
     * longer has a sealed pack unit. The quantity does not change, but every row whose pack count does gets a movement of
     * quantity 0, so the `packs_after` chain of the ledger stays unbroken. The movements are `PackAdjustment`s of the user who
     * changed the unit, not opname adjustments: no goods moved and no opname was involved.
     */
    public function resetIntactPacks(Product $product, ?int $userId = null): void
    {
        $packConversion = $product->sealedPackUnit()?->conversion_factor;
        $note = $packConversion === null ? 'Kemasan utuh tidak dihitung lagi (satuan kemasan dilepas)' : 'Hitungan kemasan utuh dimulai dari perkiraan (satuan kemasan diubah), dikoreksi opname berikutnya';

        $stocks = Stock::query()->where('product_id', $product->id)->get(['product_id', 'warehouse_id', 'quantity', 'intact_packs']);

        foreach ($stocks as $stock) {
            $newPacks = $packConversion === null ? 0 : BigDecimal::of((string) $stock->quantity)->dividedBy($packConversion, 0, RoundingMode::Down)->toInt();

            if ($newPacks !== (int) $stock->intact_packs) {
                $this->record($product->id, $stock->warehouse_id, StockMovementType::PackAdjustment, '0', userId: $userId, note: $note, packChange: $newPacks - (int) $stock->intact_packs);
            }
        }
    }

    /**
     * Adds a signed quantity to the stock and writes the ledger row with the balance after it.
     *
     * @param  string  $quantity  signed, positive adds stock
     * @param  int  $packChange  signed change in whole sealed packs, for a product that has a sealed pack unit; a change that
     *                           would take the count below zero is refused
     * @param  string|null  $lockedQuantity  the quantity when the caller already holds the row lock (see
     *                                       {@see self::lockedQuantities()}), so it is not locked and read again
     * @param  StockLayerHint|null  $layerHint  what the caller knows about the cost of the goods, see {@see StockLayerHint}; the
     *                                          movement is costed with FIFO layers either way ({@see StockLayerService})
     *
     * @throws StockLedgerException when the whole packs on the shelf are fewer than the packs taken
     */
    public function record(
        int $productId,
        int $warehouseId,
        StockMovementType $type,
        string $quantity,
        ?Model $reference = null,
        ?int $userId = null,
        ?string $note = null,
        ?string $lockedQuantity = null,
        int $packChange = 0,
        ?StockLayerHint $layerHint = null,
    ): StockMovement {
        $balanceAfter = BigDecimal::of($lockedQuantity ?? $this->lockedQuantity($productId, $warehouseId))->plus($quantity);

        if ($packChange < 0) {
            $this->requireWholePacks($productId, $warehouseId, -$packChange);
        }

        $stockRow = Stock::query()->where('product_id', $productId)->where('warehouse_id', $warehouseId);

        $stockRow->update([
            'quantity' => (string) $balanceAfter,
            'intact_packs' => DB::raw('intact_packs + '.$packChange),
            'updated_at' => now(),
        ]);

        $packsAfter = (int) $stockRow->value('intact_packs');

        $movement = StockMovement::query()->create([
            'product_id' => $productId,
            'warehouse_id' => $warehouseId,
            'moved_at' => now(),
            'type' => $type,
            'quantity' => $quantity,
            'balance_after' => (string) $balanceAfter,
            'pack_change' => $packChange,
            'packs_after' => $packsAfter,
            'reference_type' => $reference === null ? null : $this->referenceTypeOf($reference)->value,
            'reference_id' => $reference?->getKey(),
            'user_id' => $userId,
            'note' => $note,
        ]);

        $this->costWithLayers($movement, $quantity, $layerHint);

        if (BigDecimal::of($quantity)->isPositive()) {
            $this->offerToWaitingOrders($productId, $warehouseId, $reference);
        }

        return $movement;
    }

    /**
     * Goods that come in may be what a customer order waits for. The orders are served once the document that brought the
     * goods has committed, in a transaction of their own, so a failure there never undoes a posted receipt or opname; the
     * failure is reported, and the next arrival (or `orders:set-aside`) serves the order.
     */
    private function offerToWaitingOrders(int $productId, int $warehouseId, ?Model $reference): void
    {
        DB::afterCommit(function () use ($productId, $warehouseId, $reference): void {
            try {
                app(CustomerOrderArrivalService::class)->allocate($warehouseId, [$productId], $reference);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * The `intact_packs` column is unsigned, so a count that would go below zero fails as a raw database error; this says it
     * in words first. The row is read with a lock so the count is the latest one, not the one an earlier read of the transaction saw.
     */
    private function requireWholePacks(int $productId, int $warehouseId, int $packsTaken): void
    {
        $wholePacks = (int) Stock::query()->where('product_id', $productId)->where('warehouse_id', $warehouseId)->lockForUpdate()->value('intact_packs');

        if ($wholePacks < $packsTaken) {
            throw StockLedgerException::notEnoughWholePacks($productId, $warehouseId, $wholePacks, $packsTaken);
        }
    }

    /**
     * Goods that go out are taken from the oldest layers, goods that come in make or refill a layer; a movement of nothing
     * (a change in whole packs only) leaves the layers alone.
     */
    private function costWithLayers(StockMovement $movement, string $quantity, ?StockLayerHint $layerHint): void
    {
        $change = BigDecimal::of($quantity);

        if ($change->isNegative() && $layerHint?->reversesMovementId !== null) {
            $this->layers->consumeLayerOf($movement, (string) $change->abs(), $layerHint->reversesMovementId);
        } elseif ($change->isNegative()) {
            $this->layers->consume($movement, (string) $change->abs(), $layerHint?->fallbackUnitCost);
        } elseif ($change->isPositive()) {
            $this->layers->receiveOrRestore($movement, (string) $change, $layerHint);
        }
    }

    private function referenceTypeOf(Model $reference): StockReferenceType
    {
        foreach (StockReferenceType::cases() as $type) {
            if ($reference instanceof ($type->modelClass())) {
                return $type;
            }
        }

        throw new \InvalidArgumentException('Unsupported stock reference: '.$reference::class);
    }
}
