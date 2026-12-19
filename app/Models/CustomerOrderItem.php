<?php

namespace App\Models;

use App\Enums\OrderStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lives in the store database. One line of a customer order. The name, unit, conversion and price are copied when the
 * order is made: the price stays what the customer agreed to, even if the list price changes before they collect.
 */
#[Fillable(['customer_order_id', 'product_id', 'product_unit_id', 'product_name', 'unit_name', 'quantity', 'conversion_snapshot', 'is_sealed_pack', 'base_quantity', 'ready_quantity', 'ready_base_quantity', 'collected_quantity', 'collected_base_quantity', 'unit_price', 'subtotal'])]
class CustomerOrderItem extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'conversion_snapshot' => 'decimal:3',
            'is_sealed_pack' => 'boolean',
            'base_quantity' => 'decimal:3',
            'ready_quantity' => 'decimal:3',
            'ready_base_quantity' => 'decimal:3',
            'collected_quantity' => 'decimal:3',
            'collected_base_quantity' => 'decimal:3',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
        ];
    }

    /**
     * What of the line the customer has not taken yet, set aside or not.
     */
    public function untakenQuantity(): BigDecimal
    {
        return BigDecimal::of((string) $this->quantity)->minus((string) $this->collected_quantity);
    }

    /**
     * What of the line still has to come in: not taken and not set aside.
     */
    public function missingQuantity(): BigDecimal
    {
        return $this->untakenQuantity()->minus((string) $this->ready_quantity);
    }

    /**
     * Whether everything the customer has not taken yet is set aside for them.
     */
    public function isFullyReady(): bool
    {
        return ! $this->missingQuantity()->isPositive();
    }

    /**
     * What the part of the line the customer has taken is worth, at the price agreed. A line taken whole is worth its
     * subtotal, so the parts add up to the order total without a cent lost to rounding.
     */
    public function collectedValue(): BigDecimal
    {
        if (BigDecimal::of((string) $this->collected_quantity)->isEqualTo((string) $this->quantity)) {
            return BigDecimal::of((string) $this->subtotal);
        }

        return BigDecimal::of((string) $this->collected_quantity)->multipliedBy((string) $this->unit_price)->toScale(2, RoundingMode::HalfUp);
    }

    /**
     * How much of each product is set aside for customers whose goods have arrived, in the base unit. A sale of
     * something else must not take these goods. Pass the order being collected as `$exceptOrderId` so it can take its own.
     *
     * `$isReadForDecision` is for a caller that has locked the stock rows and is about to decide on what it reads: the
     * read is then a locking one, which sees what other transactions committed while this one waited for the lock, where
     * a plain read keeps showing the snapshot of the transaction's first read.
     *
     * @param  list<int>  $productIds
     * @return array<int, numeric-string> base quantity by product id, only for products that have something set aside
     */
    public static function reservedQuantities(int $warehouseId, array $productIds, ?int $exceptOrderId = null, bool $isReadForDecision = false): array
    {
        if ($productIds === []) {
            return [];
        }

        return self::readyItemsQuery($warehouseId, $productIds, $exceptOrderId, $isReadForDecision)
            ->selectRaw('customer_order_items.product_id, sum(customer_order_items.ready_base_quantity) as reserved')
            ->pluck('reserved', 'product_id')
            ->map(fn (mixed $reserved): string => (string) $reserved)
            ->all();
    }

    /**
     * How many whole sealed packs of each product are set aside, for the lines of ready orders that ask for a pack unit
     * (a roll of wire). They are part of {@see self::reservedQuantities()} too; a sale of loose pieces may not open them.
     * `$isReadForDecision` is explained there.
     *
     * @param  list<int>  $productIds
     * @return array<int, int> whole packs by product id, only for products that have packs set aside
     */
    public static function reservedPacks(int $warehouseId, array $productIds, ?int $exceptOrderId = null, bool $isReadForDecision = false): array
    {
        if ($productIds === []) {
            return [];
        }

        return self::readyItemsQuery($warehouseId, $productIds, $exceptOrderId, $isReadForDecision)
            ->where('customer_order_items.is_sealed_pack', true)
            ->selectRaw('customer_order_items.product_id, sum(customer_order_items.ready_quantity) as reserved')
            ->pluck('reserved', 'product_id')
            ->map(fn (mixed $reserved): int => (int) $reserved)
            ->all();
    }

    /**
     * A join, not a `whereHas`: a locking read locks the rows of every table of its own statement, but reads a nested
     * subquery from the old snapshot, which could still show an order as not ready after it was marked ready.
     *
     * @param  list<int>  $productIds
     * @return Builder<self>
     */
    private static function readyItemsQuery(int $warehouseId, array $productIds, ?int $exceptOrderId, bool $isReadForDecision): Builder
    {
        return self::query()
            ->join('customer_orders', 'customer_orders.id', '=', 'customer_order_items.customer_order_id')
            ->whereIn('customer_orders.status', array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::unfinished()))
            ->where('customer_orders.warehouse_id', $warehouseId)
            ->when($exceptOrderId, fn (Builder $query) => $query->where('customer_orders.id', '!=', $exceptOrderId))
            ->whereIn('customer_order_items.product_id', $productIds)
            ->groupBy('customer_order_items.product_id')
            ->when($isReadForDecision, fn (Builder $query) => $query->sharedLock());
    }

    /**
     * @return HasMany<CustomerOrderArrival, $this>
     */
    public function arrivals(): HasMany
    {
        return $this->hasMany(CustomerOrderArrival::class);
    }

    /**
     * @return BelongsTo<CustomerOrder, $this>
     */
    public function customerOrder(): BelongsTo
    {
        return $this->belongsTo(CustomerOrder::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
