<?php

namespace App\Services;

use App\Enums\PurchaseStatus;
use App\Enums\StockLayerDirection;
use App\Models\Product;
use App\Models\PurchaseItem;
use App\Models\StockLayer;
use App\Models\StockLayerAllocation;
use App\Models\StockMovement;
use App\Services\StockLayers\LayerCost;
use App\Services\StockLayers\StockLayerHint;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * FIFO costing on top of the stock ledger. Goods that come in make a layer worth what they cost; goods that go out are taken
 * from the oldest layer that still has something, and the cost of what was taken is written on the movement. A void or a
 * return puts goods back into the layers they were taken from. Called by {@see StockService::record()} for every movement, inside
 * the transaction that already holds the stock row lock, so nothing here opens its own.
 *
 * Stock that no layer holds (rows written straight to `stocks`, or a count that went below what the layers add up to) is never
 * refused: its cost falls back to a given or the product's own cost per base unit and is marked as estimated.
 */
class StockLayerService
{
    /**
     * Goods came in: a new layer worth what they cost, and the same figure on the movement.
     *
     * @param  string  $quantity  positive, in the base unit
     */
    public function receive(StockMovement $movement, string $quantity, LayerCost $cost): StockLayer
    {
        $layer = $this->createLayer($movement, $quantity, $cost);

        $this->stampCost($movement, BigDecimal::of($quantity)->multipliedBy($cost->unitCost()), $cost->isEstimated);

        return $layer;
    }

    /**
     * Goods went out: they come from the oldest layers first, each take is written down, and the cost of all of it goes on the
     * movement. What no layer holds is costed at `$fallbackUnitCost`, or else the product's cost price, and marked as estimated.
     *
     * @param  string  $quantity  positive, in the base unit
     */
    public function consume(StockMovement $movement, string $quantity, ?string $fallbackUnitCost = null): void
    {
        $toTake = BigDecimal::of($quantity);
        $total = BigDecimal::zero();
        $isEstimated = false;

        $layers = StockLayer::query()
            ->where('product_id', $movement->product_id)
            ->where('warehouse_id', $movement->warehouse_id)
            ->where('remaining_quantity', '>', 0)
            ->orderBy('entered_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($layers as $layer) {
            if (! $toTake->isPositive()) {
                break;
            }

            $remaining = BigDecimal::of((string) $layer->remaining_quantity);
            $take = $remaining->isLessThan($toTake) ? $remaining : $toTake;

            $layer->forceFill(['remaining_quantity' => (string) $remaining->minus($take)])->save();
            $this->allocate($layer, $movement, StockLayerDirection::Consume, $take);

            $total = $total->plus($take->multipliedBy((string) $layer->unit_cost));
            $isEstimated = $isEstimated || $layer->is_cost_estimated;
            $toTake = $toTake->minus($take);
        }

        if ($toTake->isPositive()) {
            $total = $total->plus($toTake->multipliedBy($fallbackUnitCost ?? $this->defaultCost($movement->product_id)->unitCost()));
            $isEstimated = true;
        }

        $this->stampCost($movement, $total, $isEstimated);
    }

    /**
     * Goods went out that were the very goods an earlier movement brought in (a cancelled receipt): they are taken from the
     * layer that movement made, whatever older layers hold. The caller has checked that the layer is still whole; what the
     * layer no longer holds is costed at the layer's cost and marked as estimated.
     *
     * @param  string  $quantity  positive, in the base unit
     */
    public function consumeLayerOf(StockMovement $movement, string $quantity, int $sourceMovementId): void
    {
        $layer = StockLayer::query()->where('source_movement_id', $sourceMovementId)->lockForUpdate()->firstOrFail();

        $remaining = BigDecimal::of((string) $layer->remaining_quantity);
        $take = $remaining->isLessThan($quantity) ? $remaining : BigDecimal::of($quantity);
        $uncovered = BigDecimal::of($quantity)->minus($take);

        $layer->forceFill(['remaining_quantity' => (string) $remaining->minus($take)])->save();
        $this->allocate($layer, $movement, StockLayerDirection::Consume, $take);

        $this->stampCost($movement, BigDecimal::of($quantity)->multipliedBy((string) $layer->unit_cost), $layer->is_cost_estimated || $uncovered->isPositive());
    }

    /**
     * Goods came in. With a hint that names the movement they come back from they go back into the layers it took them from
     * (only inside the same warehouse); into another warehouse they make a layer worth what they cost on the way out. Otherwise
     * they make a layer at the hinted cost, or at the product's cost price.
     *
     * @param  string  $quantity  positive, in the base unit
     */
    public function receiveOrRestore(StockMovement $movement, string $quantity, ?StockLayerHint $hint = null): void
    {
        $original = $hint?->restoresMovementId === null ? null : StockMovement::query()->find($hint->restoresMovementId);

        if ($original === null) {
            $this->receive($movement, $quantity, $hint?->incomingCost ?? $this->defaultCost($movement->product_id));

            return;
        }

        if ($original->warehouse_id !== $movement->warehouse_id) {
            $this->receive($movement, $quantity, $this->averageCostOf($original));

            return;
        }

        $this->restore($movement, $quantity, $original);
    }

    /**
     * Gives goods back to the layers an earlier movement took them from, the last one it took from first, and never more than it
     * took from a layer. What is left over (more than the layers gave) makes a new layer at the average cost of that movement.
     */
    private function restore(StockMovement $movement, string $quantity, StockMovement $original): void
    {
        $toGive = BigDecimal::of($quantity);
        $total = BigDecimal::zero();
        $isEstimated = false;

        $takes = StockLayerAllocation::query()
            ->where('stock_movement_id', $original->id)
            ->where('direction', StockLayerDirection::Consume)
            ->orderByDesc('id')
            ->get();

        foreach ($takes as $take) {
            if (! $toGive->isPositive()) {
                break;
            }

            $alreadyBack = BigDecimal::of((string) StockLayerAllocation::query()->where('restores_allocation_id', $take->id)->sum('quantity'));
            $restorable = BigDecimal::of((string) $take->quantity)->minus($alreadyBack);

            if (! $restorable->isPositive()) {
                continue;
            }

            $give = $restorable->isLessThan($toGive) ? $restorable : $toGive;
            $layer = StockLayer::query()->lockForUpdate()->findOrFail($take->stock_layer_id);

            $layer->forceFill(['remaining_quantity' => (string) BigDecimal::of((string) $layer->remaining_quantity)->plus($give)])->save();
            $this->allocate($layer, $movement, StockLayerDirection::Restore, $give, $take->id);

            $total = $total->plus($give->multipliedBy((string) $layer->unit_cost));
            $isEstimated = $isEstimated || $layer->is_cost_estimated;
            $toGive = $toGive->minus($give);
        }

        if ($toGive->isPositive()) {
            $cost = $this->averageCostOf($original);
            $this->createLayer($movement, (string) $toGive, $cost);

            $total = $total->plus($toGive->multipliedBy($cost->unitCost()));
            $isEstimated = true;
        }

        $this->stampCost($movement, $total, $isEstimated);
    }

    /**
     * What a base unit of the goods a movement took out cost on average, purchase price and freight apart, weighted by how much
     * came from each layer. A movement with no layers behind it (stock that had none) is worth its recorded cost per unit.
     */
    private function averageCostOf(StockMovement $original): LayerCost
    {
        $takes = StockLayerAllocation::query()
            ->where('stock_movement_id', $original->id)
            ->where('direction', StockLayerDirection::Consume)
            ->with('layer')
            ->get();

        $quantity = BigDecimal::of((string) $original->quantity)->abs();
        $takenQuantity = $takes->reduce(fn (BigDecimal $sum, StockLayerAllocation $take): BigDecimal => $sum->plus((string) $take->quantity), BigDecimal::zero());

        if (! $takenQuantity->isPositive()) {
            $unitCost = $quantity->isPositive() && $original->cost_total !== null
                ? BigDecimal::of((string) $original->cost_total)->dividedBy($quantity, 4, RoundingMode::HalfUp)
                : $this->defaultCost($original->product_id)->unitCost();

            return new LayerCost($unitCost, '0', true);
        }

        $purchaseSum = BigDecimal::zero();
        $freightSum = BigDecimal::zero();

        foreach ($takes as $take) {
            $purchaseSum = $purchaseSum->plus(BigDecimal::of((string) $take->quantity)->multipliedBy((string) $take->layer->purchase_cost));
            $freightSum = $freightSum->plus(BigDecimal::of((string) $take->quantity)->multipliedBy((string) $take->layer->freight_cost));
        }

        return new LayerCost(
            $purchaseSum->dividedBy($takenQuantity, 4, RoundingMode::HalfUp),
            $freightSum->dividedBy($takenQuantity, 4, RoundingMode::HalfUp),
            $takes->contains(fn (StockLayerAllocation $take): bool => $take->layer->is_cost_estimated) || $takenQuantity->isLessThan($quantity),
        );
    }

    private function createLayer(StockMovement $movement, string $quantity, LayerCost $cost): StockLayer
    {
        return StockLayer::query()->create([
            'product_id' => $movement->product_id,
            'warehouse_id' => $movement->warehouse_id,
            'entered_at' => $movement->moved_at,
            'original_quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'purchase_cost' => (string) $cost->purchaseCost,
            'freight_cost' => (string) $cost->freightCost,
            'unit_cost' => (string) $cost->unitCost(),
            'is_cost_estimated' => $cost->isEstimated,
            'source_movement_id' => $movement->id,
        ]);
    }

    private function allocate(StockLayer $layer, StockMovement $movement, StockLayerDirection $direction, BigDecimal $quantity, ?int $restoresAllocationId = null): void
    {
        StockLayerAllocation::query()->create([
            'stock_layer_id' => $layer->id,
            'stock_movement_id' => $movement->id,
            'direction' => $direction,
            'quantity' => (string) $quantity,
            'restores_allocation_id' => $restoresAllocationId,
        ]);
    }

    /** Written on every movement that moves goods, so the ledger shows what each change was worth. */
    private function stampCost(StockMovement $movement, BigDecimal $total, bool $isEstimated): void
    {
        $movement->forceFill(['cost_total' => (string) $total->toScale(2, RoundingMode::HalfUp), 'is_cost_estimated' => $isEstimated])->save();
    }

    /**
     * The stand-in cost for goods whose cost is not known (opening stock, a surplus found by a count): what the latest confirmed
     * purchase of the product paid per base unit, or without any purchase the product's own cost price. Always estimated, since
     * the goods did not come from that purchase.
     */
    private function defaultCost(int $productId): LayerCost
    {
        $purchaseCost = PurchaseItem::query()
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->where('purchase_items.product_id', $productId)
            ->whereIn('purchases.status', [PurchaseStatus::Ordered, PurchaseStatus::Shipped, PurchaseStatus::Completed])
            ->orderByDesc('purchases.purchase_date')
            ->orderByDesc('purchase_items.id')
            ->value('purchase_items.base_unit_cost');

        $costPrice = $purchaseCost ?? Product::query()->withTrashed()->whereKey($productId)->value('cost_price');

        return new LayerCost((string) ($costPrice ?? '0'), '0', true);
    }
}
