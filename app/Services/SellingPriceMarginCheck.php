<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductUnit;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Tells what a rise of a product's purchase price does to what it sells for. A selling price is kept as an amount per unit, so
 * it does not follow the cost: when a goods receipt raises the cost the margin shrinks, and the price can even end up below
 * what the goods cost. The check looks at every unit the product is sold in and reports the one left with the thinnest margin.
 * Expects `productUnits` loaded.
 */
class SellingPriceMarginCheck
{
    /**
     * Null when the cost did not rise or no unit has a selling price to compare. A margin is a percent of the selling price,
     * `(price - cost) / price`; the one before is null when the old cost was nothing, since it then says nothing.
     *
     * @param  BigDecimal  $oldBaseCost  the cost of one base unit before
     * @param  BigDecimal  $newBaseCost  the cost of one base unit after
     * @return array{unit_code: string, selling_price: string, unit_cost: string, margin_before: string|null, margin_after: string, is_below_cost: bool}|null
     */
    public function thinnestMarginAfterRise(Product $product, BigDecimal $oldBaseCost, BigDecimal $newBaseCost): ?array
    {
        if (! $newBaseCost->isGreaterThan($oldBaseCost)) {
            return null;
        }

        $thinnest = null;

        foreach ($product->productUnits as $unit) {
            if (! $this->isPricedForSale($unit)) {
                continue;
            }

            $price = BigDecimal::of((string) $unit->selling_price);
            $unitCost = $newBaseCost->multipliedBy((string) $unit->conversion_factor)->toScale(2, RoundingMode::HalfUp);
            $marginAfter = $this->marginPercent($price, $unitCost);

            if ($thinnest === null || $marginAfter->isLessThan($thinnest['margin_after'])) {
                $thinnest = ['unit' => $unit, 'price' => $price, 'unit_cost' => $unitCost, 'margin_after' => $marginAfter];
            }
        }

        if ($thinnest === null) {
            return null;
        }

        $oldUnitCost = $oldBaseCost->multipliedBy((string) $thinnest['unit']->conversion_factor)->toScale(2, RoundingMode::HalfUp);

        return [
            'unit_code' => $thinnest['unit']->unit_code,
            'selling_price' => (string) $thinnest['price'],
            'unit_cost' => (string) $thinnest['unit_cost'],
            'margin_before' => $oldBaseCost->isPositive() ? (string) $this->marginPercent($thinnest['price'], $oldUnitCost) : null,
            'margin_after' => (string) $thinnest['margin_after'],
            'is_below_cost' => $thinnest['price']->isLessThan($thinnest['unit_cost']),
        ];
    }

    /**
     * A unit that cannot be sold, whose conversion nobody confirmed or that has no price yet has no margin to protect.
     */
    private function isPricedForSale(ProductUnit $unit): bool
    {
        return $unit->is_sellable && $unit->is_conversion_confirmed && BigDecimal::of((string) $unit->selling_price)->isPositive();
    }

    private function marginPercent(BigDecimal $price, BigDecimal $cost): BigDecimal
    {
        return $price->minus($cost)->multipliedBy(100)->dividedBy($price, 1, RoundingMode::HalfUp);
    }
}
