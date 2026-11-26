<?php

namespace App\Services\StockLayers;

use Brick\Math\BigDecimal;

/**
 * What a base unit of goods cost when it came onto the shelf: the purchase price and the freight apart. `isEstimated` marks a
 * cost that was not read from a purchase (stock counted in, a product's current cost price used as a stand-in).
 */
final readonly class LayerCost
{
    public BigDecimal $purchaseCost;

    public BigDecimal $freightCost;

    public function __construct(string|BigDecimal $purchaseCost, string|BigDecimal $freightCost = '0', public bool $isEstimated = false)
    {
        $this->purchaseCost = BigDecimal::of((string) $purchaseCost);
        $this->freightCost = BigDecimal::of((string) $freightCost);
    }

    public function unitCost(): BigDecimal
    {
        return $this->purchaseCost->plus($this->freightCost);
    }
}
