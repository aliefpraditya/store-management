<?php

namespace App\Services;

use App\Models\GoodsReceiptLine;
use App\Models\PurchaseItem;
use App\Models\ShipmentLine;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Works out what a line of a goods receipt is worth, from the purchase line it comes from and the packing list line that
 * carried it: the cost per base unit (the purchase price plus the carrier's charge for the line spread over what was shipped, so
 * it does not change when some of it arrived damaged or short) and what is refunded for the goods that did not arrive good.
 * The same figures serve the preview on a draft and the posting, so what was previewed is what is written.
 *
 * What is refunded, per the receiving rules: goods short on the carrier's side and goods that arrived damaged are refunded at
 * their purchase price plus their share of the freight; goods short on the supplier's side (on the nota but never on the
 * packing list) are refunded at their purchase price only, because they never travelled.
 *
 * @phpstan-type LineFigures array{conversion_factor: BigDecimal, received_base_quantity: BigDecimal, purchase_cost: BigDecimal, freight_cost: BigDecimal, unit_cost: BigDecimal, carrier_shortage_quantity: BigDecimal, carrier_refund_amount: BigDecimal}
 */
class GoodsReceiptCostCalculator
{
    private const COST_SCALE = 4;

    private const MONEY_SCALE = 2;

    /**
     * Needs `shipmentLine.purchaseItem` loaded.
     *
     * @return LineFigures
     */
    public function figuresOf(GoodsReceiptLine $line): array
    {
        $shipmentLine = $line->shipmentLine;
        $conversionFactor = BigDecimal::of((string) $shipmentLine->purchaseItem->conversion_factor);

        $purchaseCost = BigDecimal::of((string) $shipmentLine->purchaseItem->base_unit_cost)->toScale(self::COST_SCALE, RoundingMode::HalfUp);
        $freightCost = $this->freightCostPerBaseUnit($shipmentLine);
        $carrierShortage = $line->carrierShortageQuantity();

        $notGoodQuantity = $carrierShortage->plus((string) $line->damaged_quantity)->multipliedBy($conversionFactor);

        return [
            'conversion_factor' => $conversionFactor,
            'received_base_quantity' => BigDecimal::of((string) $line->received_quantity)->multipliedBy($conversionFactor)->toScale(3, RoundingMode::HalfUp),
            'purchase_cost' => $purchaseCost,
            'freight_cost' => $freightCost,
            'unit_cost' => $purchaseCost->plus($freightCost),
            'carrier_shortage_quantity' => $carrierShortage,
            'carrier_refund_amount' => $purchaseCost->plus($freightCost)->multipliedBy($notGoodQuantity)->toScale(self::MONEY_SCALE, RoundingMode::HalfUp),
        ];
    }

    /**
     * What the nota holds beyond all the containers it is in: the shortage on the supplier's side, in the purchase unit.
     * Zero or negative never happens, since a shipment cannot hold more than the nota says.
     *
     * @param  BigDecimal  $shippedQuantity  what all the packing list lines of the purchase line hold
     */
    public function supplierShortageQuantity(PurchaseItem $item, BigDecimal $shippedQuantity): BigDecimal
    {
        $shortage = BigDecimal::of((string) $item->quantity)->minus($shippedQuantity);

        return $shortage->isPositive() ? $shortage->toScale(3, RoundingMode::HalfUp) : BigDecimal::zero()->toScale(3);
    }

    /** The value of goods that never left the supplier: their purchase price, with no freight. */
    public function supplierRefundAmount(PurchaseItem $item, BigDecimal $shortageQuantity): BigDecimal
    {
        return BigDecimal::of((string) $item->unit_cost)->multipliedBy($shortageQuantity)->toScale(self::MONEY_SCALE, RoundingMode::HalfUp);
    }

    private function freightCostPerBaseUnit(ShipmentLine $shipmentLine): BigDecimal
    {
        $shippedBaseQuantity = BigDecimal::of((string) $shipmentLine->base_quantity);

        if (! $shippedBaseQuantity->isPositive()) {
            return BigDecimal::zero()->toScale(self::COST_SCALE);
        }

        return BigDecimal::of((string) $shipmentLine->freight_cost)->dividedBy($shippedBaseQuantity, self::COST_SCALE, RoundingMode::HalfUp);
    }
}
