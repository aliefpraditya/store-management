<?php

namespace App\Services;

use App\Enums\StockMovementType;
use App\Enums\StockReferenceType;
use App\Exceptions\SaleException;
use App\Exceptions\StockTransferException;
use App\Models\CustomerOrderItem;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockLayers\LayerCost;
use App\Services\StockLayers\StockLayerHint;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The half of a transfer that writes stock: the movements in the database of the store that is open (tenancy must be
 * initialized for it), in the main sellable warehouse. Every method is safe to run again for the same transfer: it finds
 * the movements it already wrote and gives their result instead of writing twice, which is what lets an interrupted step be
 * continued. The central document is the caller's business, see {@see StockTransferService}.
 */
class StockTransferStockPoster
{
    public function __construct(
        private readonly StockService $stockLedger,
        private readonly ProductPurchasePriceService $purchasePrices,
    ) {}

    /**
     * Refuses goods the sender does not have free, before anything is written. A plain read: {@see self::sendOut()} checks
     * again under the stock locks, this only spares the sender a half-made document when the answer is plainly no.
     *
     * @param  list<array{product_id: int, product_name: string, base_unit_code: string, sent_quantity: string}>  $lines
     *
     * @throws StockTransferException
     */
    public function assertStockCovers(array $lines): void
    {
        $warehouse = $this->mainWarehouse();
        $productIds = array_column($lines, 'product_id');
        $quantities = Stock::query()->where('warehouse_id', $warehouse->id)->whereIn('product_id', $productIds)->pluck('quantity', 'product_id');
        $reserved = CustomerOrderItem::reservedQuantities($warehouse->id, $productIds);

        foreach ($lines as $line) {
            $available = $this->freeQuantity((string) ($quantities[$line['product_id']] ?? '0'), $reserved[$line['product_id']] ?? '0');

            if (BigDecimal::of($line['sent_quantity'])->isGreaterThan($available)) {
                throw StockTransferException::insufficientStock($line['product_name'], SaleException::quantityText($available, $line['base_unit_code']));
            }
        }
    }

    /**
     * Takes the sent goods off the sender's shelf, in one transaction. Whole sealed packs that customer orders have set
     * aside stay behind, and a unit smaller than the pack takes loose pieces first and opens a pack only when they run out.
     *
     * Lines the giver could not fill (no product, or a quantity of 0) are left alone.
     *
     * @return array<int, int> whole sealed packs sent, by transfer item id
     *
     * @throws StockTransferException when the shelf no longer covers a line
     */
    public function sendOut(StockTransfer $transfer, int $userId): array
    {
        $warehouse = $this->mainWarehouse();

        return DB::transaction(function () use ($transfer, $warehouse, $userId): array {
            $items = $transfer->items()->get()->filter(fn (StockTransferItem $item): bool => $item->isShipped());
            $written = $this->movementsOf($transfer, StockMovementType::TransferOut);

            if ($written->isNotEmpty()) {
                return $items->mapWithKeys(fn (StockTransferItem $item): array => [$item->id => -(int) ($written[$item->from_product_id]->pack_change ?? 0)])->all();
            }

            $productIds = $items->pluck('from_product_id')->sort()->values()->all();
            $products = Product::query()->with(['productUnits', 'baseUnit'])->whereKey($productIds)->get()->keyBy('id');
            $lockedStocks = $this->stockLedger->lockedStocks($productIds, $warehouse->id);
            $reservedQuantities = CustomerOrderItem::reservedQuantities($warehouse->id, $productIds, isReadForDecision: true);
            $reservedPacks = CustomerOrderItem::reservedPacks($warehouse->id, $productIds, isReadForDecision: true);
            $destinationName = $transfer->toStore->name;
            $packsByItem = [];

            foreach ($items->sortBy('from_product_id') as $item) {
                $product = $products[$item->from_product_id] ?? throw StockTransferException::productUnavailable($item->from_name);
                $locked = $lockedStocks[$item->from_product_id];
                $available = $this->freeQuantity($locked['quantity'], $reservedQuantities[$item->from_product_id] ?? '0');

                if (BigDecimal::of($item->sent_quantity)->isGreaterThan($available)) {
                    throw StockTransferException::insufficientStock($item->from_name, SaleException::quantityText($available, $item->base_unit_code));
                }

                $packsByItem[$item->id] = $this->packsToTake($product, $item, $locked, $reservedPacks[$item->from_product_id] ?? 0);

                $this->stockLedger->record(
                    $item->from_product_id,
                    $warehouse->id,
                    StockMovementType::TransferOut,
                    (string) BigDecimal::of($item->sent_quantity)->negated(),
                    $transfer,
                    $userId,
                    "Transfer ke {$destinationName}",
                    $locked['quantity'],
                    -$packsByItem[$item->id],
                );
            }

            return $packsByItem;
        }, StockService::DEADLOCK_ATTEMPTS);
    }

    /**
     * Puts the received goods on the receiver's shelf, in one transaction: what was counted as received, in the product the
     * receiver picked. Whole packs go in as far as the product has a sealed pack unit and the quantity holds them. A line with
     * an `applied_cost` is costed at it, and it becomes the product's modal.
     *
     * @return array<int, int> whole sealed packs received, by transfer item id
     */
    public function receiveIn(StockTransfer $transfer, User $receiver): array
    {
        $warehouse = $this->mainWarehouse();

        return DB::transaction(function () use ($transfer, $warehouse, $receiver): array {
            $items = $transfer->items()->get();
            $written = $this->movementsOf($transfer, StockMovementType::TransferIn);

            if ($written->isNotEmpty()) {
                return $items->mapWithKeys(fn (StockTransferItem $item): array => [$item->id => $item->to_product_id === null ? 0 : (int) ($written[$item->to_product_id]->pack_change ?? 0)])->all();
            }

            $arrivals = $items->filter(fn (StockTransferItem $item): bool => BigDecimal::of($item->received_quantity ?? '0')->isPositive());
            $productIds = $arrivals->pluck('to_product_id')->sort()->values()->all();
            $products = Product::query()->with('productUnits')->whereKey($productIds)->get()->keyBy('id');
            $lockedStocks = $this->stockLedger->lockedStocks($productIds, $warehouse->id);
            $originName = $transfer->fromStore->name;
            $packsByItem = $items->mapWithKeys(fn (StockTransferItem $item): array => [$item->id => 0])->all();

            foreach ($arrivals->sortBy('to_product_id') as $item) {
                $packsByItem[$item->id] = $this->packsToReceive($products[$item->to_product_id], $item);

                $this->stockLedger->record(
                    $item->to_product_id,
                    $warehouse->id,
                    StockMovementType::TransferIn,
                    (string) BigDecimal::of($item->received_quantity),
                    $transfer,
                    $receiver->id,
                    "Transfer dari {$originName}",
                    $lockedStocks[$item->to_product_id]['quantity'],
                    $packsByItem[$item->id],
                    layerHint: $item->applied_cost === null ? null : StockLayerHint::cost(new LayerCost($item->applied_cost)),
                );

                if ($item->applied_cost !== null) {
                    $this->purchasePrices->setFromTransfer($products[$item->to_product_id], BigDecimal::of($item->applied_cost), $transfer, $receiver);
                }
            }

            return $packsByItem;
        }, StockService::DEADLOCK_ATTEMPTS);
    }

    /**
     * Gives a sent transfer's goods back to the sender's shelf, in one transaction, exactly as the sending took them (the
     * quantity and the whole packs of each `transfer_out` movement).
     */
    public function cancelOut(StockTransfer $transfer, int $userId): void
    {
        DB::transaction(function () use ($transfer, $userId): void {
            if ($this->movementsOf($transfer, StockMovementType::TransferCancel)->isNotEmpty()) {
                return;
            }

            $sent = $this->movementsOf($transfer, StockMovementType::TransferOut)->sortKeys();
            $lockedStocks = $this->stockLedger->lockedStocks($sent->keys()->all(), $sent->first()?->warehouse_id ?? $this->mainWarehouse()->id);

            foreach ($sent as $productId => $movement) {
                $this->stockLedger->record(
                    $productId,
                    $movement->warehouse_id,
                    StockMovementType::TransferCancel,
                    (string) BigDecimal::of((string) $movement->quantity)->negated(),
                    $transfer,
                    $userId,
                    'Transfer dibatalkan, barang kembali',
                    $lockedStocks[$productId]['quantity'],
                    -$movement->pack_change,
                );
            }
        }, StockService::DEADLOCK_ATTEMPTS);
    }

    /**
     * What a transfer has already written in this store, by product.
     *
     * @return Collection<int, StockMovement>
     */
    private function movementsOf(StockTransfer $transfer, StockMovementType $type): Collection
    {
        return StockMovement::query()
            ->where('reference_type', StockReferenceType::StockTransfer->value)
            ->where('reference_id', $transfer->id)
            ->where('type', $type)
            ->get()
            ->keyBy('product_id');
    }

    /**
     * @param  array{quantity: string, intact_packs: int}  $locked
     */
    private function packsToTake(Product $product, StockTransferItem $item, array $locked, int $reservedPacks): int
    {
        $packUnit = $product->sealedPackUnit();

        if ($packUnit === null) {
            return 0;
        }

        $shelf = new SealedPackStock(
            BigDecimal::of($locked['quantity']),
            $locked['intact_packs'],
            BigDecimal::of($packUnit->conversion_factor),
            $item->from_name,
            $packUnit->unit_code,
            $item->base_unit_code,
            $reservedPacks,
        );

        try {
            $packChange = $item->entered_unit_code === $packUnit->unit_code
                ? $shelf->takeSealedPacks(BigDecimal::of($item->entered_quantity)->toInt())
                : $shelf->takeLoose(BigDecimal::of($item->sent_quantity));
        } catch (SaleException $exception) {
            throw new StockTransferException($exception->getMessage(), previous: $exception);
        }

        return -$packChange;
    }

    private function packsToReceive(Product $product, StockTransferItem $item): int
    {
        $packUnit = $product->sealedPackUnit();

        if ($packUnit === null || $item->sent_packs === 0) {
            return 0;
        }

        $fittingPacks = BigDecimal::of($item->received_quantity)->dividedBy($packUnit->conversion_factor, 0, RoundingMode::Down)->toInt();

        return min($item->sent_packs, $fittingPacks);
    }

    /**
     * What may leave the shelf: the quantity less what ready customer orders have set aside, never below zero.
     */
    private function freeQuantity(string $quantity, string $reserved): BigDecimal
    {
        return BigDecimal::max(BigDecimal::of($quantity)->minus($reserved), '0');
    }

    private function mainWarehouse(): Warehouse
    {
        return Warehouse::mainSellable() ?? throw StockTransferException::noWarehouse();
    }
}
