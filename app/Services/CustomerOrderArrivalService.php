<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\StockReferenceType;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderArrival;
use App\Models\CustomerOrderItem;
use App\Models\Product;
use App\Models\Stock;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sets goods aside for customer orders the moment the stock can serve them, so nobody has to mark that goods came in.
 * Whenever stock of a product goes up (a goods receipt, an opname, a transfer, a return), the waiting order lines of that
 * product are served from what is free: the oldest order first, a line at a time, as much of each line as the stock allows,
 * after what other orders already hold. A line may be served in parts as goods come in at different times. An order whose
 * every line is served becomes ready to be collected.
 *
 * The document that brought the goods is kept with every part (`customer_order_arrivals`), which is how it can tell which
 * orders it served. Nothing here moves stock: "set aside" is only the ready quantity of the lines, which
 * {@see CustomerOrderItem::reservedQuantities()} subtracts from what others may sell.
 */
class CustomerOrderArrivalService
{
    /** A line misses goods when what the customer took and what is set aside for them do not make up what they ordered. */
    private const MISSING_GOODS_CONDITION = 'customer_order_items.ready_quantity + customer_order_items.collected_quantity < customer_order_items.quantity';

    public function __construct(private readonly StockService $stockLedger) {}

    /**
     * Serves the waiting lines of the given products in one warehouse from the stock that is free now. Cheap when nothing
     * waits for these products, which is the usual case.
     *
     * @param  list<int>  $productIds
     * @param  Model|null  $reference  the document that brought the goods in, when there is one
     */
    public function allocate(int $warehouseId, array $productIds, ?Model $reference = null): void
    {
        $productIds = collect($productIds)->unique()->sort()->values()->all();

        if ($productIds === [] || ! $this->waitingLinesQuery($warehouseId, $productIds)->exists()) {
            return;
        }

        DB::transaction(function () use ($warehouseId, $productIds, $reference): void {
            $lockedStocks = $this->stockLedger->lockedStocks($productIds, $warehouseId);
            $reservedQuantities = CustomerOrderItem::reservedQuantities($warehouseId, $productIds, isReadForDecision: true);
            $reservedPacks = CustomerOrderItem::reservedPacks($warehouseId, $productIds, isReadForDecision: true);

            $lines = $this->waitingLinesQuery($warehouseId, $productIds)
                ->with('product.productUnits')
                ->orderBy('customer_orders.id')
                ->orderBy('customer_order_items.id')
                ->select('customer_order_items.*')
                ->lockForUpdate()
                ->get();

            $touchedOrderIds = [];

            foreach ($lines->groupBy('product_id') as $productId => $productLines) {
                $free = BigDecimal::max(BigDecimal::of($lockedStocks[$productId]['quantity'])->minus($reservedQuantities[$productId] ?? '0'), '0');
                $shelf = $this->shelfOf($productLines->first()->product, $lockedStocks[$productId], $reservedPacks[$productId] ?? 0);

                foreach ($productLines as $line) {
                    $servedBase = $this->serve($line, $free, $shelf, $reference);

                    if ($servedBase !== null) {
                        $free = $free->minus($servedBase);
                        $touchedOrderIds[$line->customer_order_id] = true;
                    }
                }
            }

            $this->markReadyWhereComplete(array_keys($touchedOrderIds));
        }, StockService::DEADLOCK_ATTEMPTS);
    }

    /**
     * Serves every waiting line the stock can serve, for orders whose goods were in stock before this existed or when a
     * posting failed to do it.
     */
    public function allocateAllWaiting(): void
    {
        $waiting = CustomerOrderItem::query()
            ->join('customer_orders', 'customer_orders.id', '=', 'customer_order_items.customer_order_id')
            ->whereIn('customer_orders.status', $this->unfinishedStatuses())
            ->whereRaw(self::MISSING_GOODS_CONDITION)
            ->get(['customer_orders.warehouse_id', 'customer_order_items.product_id'])
            ->groupBy('warehouse_id');

        foreach ($waiting as $warehouseId => $rows) {
            $this->allocate($warehouseId, $rows->pluck('product_id')->all());
        }
    }

    /**
     * What one document (a goods receipt, an opname) set aside for customer orders, for the note on that document.
     *
     * @return Collection<int, CustomerOrderArrival> with `item.customerOrder`, oldest first
     */
    public function arrivalsOf(StockReferenceType $type, int $referenceId): Collection
    {
        return CustomerOrderArrival::query()
            ->with('item.customerOrder')
            ->where('reference_type', $type->value)
            ->where('reference_id', $referenceId)
            ->orderBy('id')
            ->get();
    }

    /**
     * The lines that still miss goods, of orders that are not finished, for these products. Joined, not nested, so the
     * locking read of {@see self::allocate()} locks the order rows as well.
     *
     * @param  list<int>  $productIds
     * @return Builder<CustomerOrderItem>
     */
    private function waitingLinesQuery(int $warehouseId, array $productIds): Builder
    {
        return CustomerOrderItem::query()
            ->join('customer_orders', 'customer_orders.id', '=', 'customer_order_items.customer_order_id')
            ->whereIn('customer_orders.status', $this->unfinishedStatuses())
            ->where('customer_orders.warehouse_id', $warehouseId)
            ->whereIn('customer_order_items.product_id', $productIds)
            ->whereRaw(self::MISSING_GOODS_CONDITION);
    }

    /**
     * @return list<string>
     */
    private function unfinishedStatuses(): array
    {
        return array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::unfinished());
    }

    /**
     * @param  array{quantity: string, intact_packs: int}  $lockedStock
     */
    private function shelfOf(Product $product, array $lockedStock, int $reservedPacks): ?SealedPackStock
    {
        $packUnit = $product->sealedPackUnit();

        if ($packUnit === null) {
            return null;
        }

        return new SealedPackStock(
            BigDecimal::of($lockedStock['quantity']),
            $lockedStock['intact_packs'],
            BigDecimal::of($packUnit->conversion_factor),
            $product->name,
            $packUnit->unit_code,
            $product->base_unit_code,
            $reservedPacks,
        );
    }

    /**
     * Sets aside as much of the line as `$free` (base unit) and the shelf allow. A line for sealed packs takes whole packs
     * only; a loose line takes loose pieces first and opens packs nobody holds, as a sale would.
     *
     * @return BigDecimal|null how much of the base unit was set aside, or null when nothing was
     */
    private function serve(CustomerOrderItem $line, BigDecimal $free, ?SealedPackStock $shelf, ?Model $reference): ?BigDecimal
    {
        $served = $this->servableQuantity($line, $free, $shelf);

        if (! $served->isPositive()) {
            return null;
        }

        $newReady = BigDecimal::of((string) $line->ready_quantity)->plus($served);
        $servedBase = $this->baseQuantityAfterServing($line, $newReady)->minus((string) $line->ready_base_quantity);

        $line->is_sealed_pack ? $shelf?->takeSealedPacks($served->toInt()) : $shelf?->takeLoose($servedBase);

        $line->forceFill(['ready_quantity' => (string) $newReady, 'ready_base_quantity' => (string) $this->baseQuantityAfterServing($line, $newReady)])->save();
        $line->arrivals()->create([
            'quantity' => (string) $served,
            'reference_type' => $reference === null ? null : $this->referenceTypeOf($reference)?->value,
            'reference_id' => $reference?->getKey(),
        ]);

        return $servedBase;
    }

    /**
     * How much of the line (in its unit) can be set aside from `$free` of the base unit: what the line still misses, as
     * far as the stock and the shelf allow. Sealed packs go in whole packs only.
     */
    private function servableQuantity(CustomerOrderItem $line, BigDecimal $free, ?SealedPackStock $shelf): BigDecimal
    {
        $conversion = BigDecimal::of((string) $line->conversion_snapshot);
        $missing = $line->missingQuantity();

        $servable = $line->is_sealed_pack
            ? BigDecimal::of(min($shelf?->freePacks() ?? 0, $free->dividedBy($conversion, 0, RoundingMode::Down)->toInt()))
            : BigDecimal::min($free, $shelf?->looseCapacity() ?? $free)->dividedBy($conversion, 3, RoundingMode::Down);

        return BigDecimal::min($missing, $servable);
    }

    /**
     * The base quantity a line holds once `$ready` of it is set aside; a line that is complete holds exactly what is left
     * of what it ordered, so no rounding is lost on the last part.
     */
    private function baseQuantityAfterServing(CustomerOrderItem $line, BigDecimal $ready): BigDecimal
    {
        return $ready->isEqualTo($line->untakenQuantity())
            ? BigDecimal::of((string) $line->base_quantity)->minus((string) $line->collected_base_quantity)
            : $ready->multipliedBy((string) $line->conversion_snapshot)->toScale(3, RoundingMode::Down);
    }

    /**
     * What would be set aside for waiting orders if the given goods came in now, for a note on a document that is not
     * posted yet. Nothing is locked or written, and whole sealed packs are not looked at (the shelf is not simulated), so
     * it is an estimate: what the document really does is decided when it is posted.
     *
     * @param  array<int, string>  $incomingBaseByProduct  base quantity that comes in, by product id
     * @return Collection<int, CustomerOrderArrival> unsaved, with `item.customerOrder`, oldest order first
     */
    public function previewArrival(int $warehouseId, array $incomingBaseByProduct): Collection
    {
        $incomingBaseByProduct = array_filter($incomingBaseByProduct, fn (string $quantity): bool => BigDecimal::of($quantity)->isPositive());
        $productIds = array_keys($incomingBaseByProduct);

        if ($productIds === []) {
            return collect();
        }

        $stocks = Stock::query()->where('warehouse_id', $warehouseId)->whereIn('product_id', $productIds)->pluck('quantity', 'product_id');
        $reserved = CustomerOrderItem::reservedQuantities($warehouseId, $productIds);

        $lines = $this->waitingLinesQuery($warehouseId, $productIds)
            ->with('customerOrder')
            ->orderBy('customer_orders.id')
            ->orderBy('customer_order_items.id')
            ->select('customer_order_items.*')
            ->get();

        $preview = collect();

        foreach ($lines->groupBy('product_id') as $productId => $productLines) {
            $free = BigDecimal::max(BigDecimal::of((string) ($stocks[$productId] ?? 0))->plus($incomingBaseByProduct[$productId])->minus($reserved[$productId] ?? '0'), '0');

            foreach ($productLines as $line) {
                $served = $this->servableQuantity($line, $free, null);

                if ($served->isPositive()) {
                    $free = $free->minus($this->baseQuantityAfterServing($line, BigDecimal::of((string) $line->ready_quantity)->plus($served))->minus((string) $line->ready_base_quantity));
                    $preview->push((new CustomerOrderArrival(['quantity' => (string) $served]))->setRelation('item', $line));
                }
            }
        }

        return $preview;
    }

    private function referenceTypeOf(Model $reference): ?StockReferenceType
    {
        foreach (StockReferenceType::cases() as $type) {
            if ($reference instanceof ($type->modelClass())) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @param  list<int>  $orderIds
     */
    private function markReadyWhereComplete(array $orderIds): void
    {
        if ($orderIds === []) {
            return;
        }

        /** @var Collection<int, CustomerOrder> $orders */
        $orders = CustomerOrder::query()->with('items')->whereIn('id', $orderIds)->where('status', OrderStatus::Ordered)->get();

        foreach ($orders as $order) {
            if ($order->items->every(fn (CustomerOrderItem $item): bool => $item->isFullyReady())) {
                $order->forceFill(['status' => OrderStatus::Ready, 'ready_at' => now()])->save();
            }
        }
    }
}
