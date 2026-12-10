<?php

namespace App\Services;

use App\Exceptions\SaleException;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\TintingTemplate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Turns a priced cart line into tinted paint: the line is the base, its price is the one the Nippon system showed (typed by
 * the cashier, so it is the only price that does not come from the item form), and the colorants the machine mixed in are
 * components that take stock and add to the line's cost but are not sold.
 *
 * A mix is sold by the can. The line's quantity is the number of cans and the unit is {@see self::CAN_UNIT_NAME}; what one can
 * holds (the base quantity, in the unit the cashier chose, and the colorants) and its price are for ONE can, and the line works
 * out the rest: the conversion of the line is the base one can takes, so quantity times conversion is what leaves the stock,
 * and the colorants of the line are those of one can times the cans.
 *
 * The price is kept as the subtotal exactly, never rounded to the store's price step. The base and every colorant are costed
 * like any line, from the FIFO layers when the sale is recorded ({@see SaleService::recordLines()}); the cost price of the unit
 * given here is only the stand-in for stock that no layer holds. So the profit of the line is its price less that cost.
 *
 * @phpstan-import-type PricedLine from CartPricer
 *
 * @phpstan-type TintingInput array{color_code: string, color_name: string, price: numeric-string|float|int, base_quantity: numeric-string|float|int, components?: list<array{product_unit_id: int, quantity: numeric-string|float|int}>}
 * @phpstan-type PricedComponent array{product_id: int, product_name: string, base_unit_code: string, base_quantity: string, attributes: array<string, mixed>}
 */
class TintedLinePricer
{
    public const CAN_UNIT_NAME = 'Kaleng';

    /**
     * @param  PricedLine  $line  priced by the number of cans in the unit the base was chosen in
     * @param  TintingInput  $tinting
     * @return PricedLine&array{components: list<PricedComponent>}
     *
     * @throws SaleException
     */
    public function tint(array $line, array $tinting): array
    {
        $this->requireTintingItem($line['product']);

        $attributes = $line['attributes'];
        $cans = BigDecimal::of($attributes['quantity']);

        if (! $cans->isEqualTo($cans->toScale(0, RoundingMode::Down))) {
            throw SaleException::tintedCansNotWhole();
        }

        $baseQuantityOfCan = BigDecimal::of((string) $tinting['base_quantity']);
        $baseUnitsOfCan = $baseQuantityOfCan->multipliedBy($attributes['conversion_snapshot']);
        $baseUnits = $cans->multipliedBy($baseUnitsOfCan)->toScale(3, RoundingMode::HalfUp);
        $components = $this->priceComponents($tinting['components'] ?? [], $cans);
        $pricePerCan = BigDecimal::of((string) $tinting['price'])->toScale(2, RoundingMode::HalfUp);
        $subtotal = $pricePerCan->multipliedBy($cans)->toScale(2, RoundingMode::HalfUp);

        // The line was costed as one unit of the base per can; the real base per can scales that cost.
        $baseCost = BigDecimal::of($attributes['cost_total'])->multipliedBy($baseQuantityOfCan)->toScale(2, RoundingMode::HalfUp);

        $attributes['unit_name'] = self::CAN_UNIT_NAME;
        $attributes['conversion_snapshot'] = (string) $baseUnitsOfCan->toScale(3, RoundingMode::HalfUp);
        $attributes['base_quantity'] = (string) $baseUnits;
        $attributes['is_sealed_pack'] = false;
        $attributes['unit_price'] = (string) $pricePerCan;
        $attributes['subtotal'] = (string) $subtotal;
        $attributes['is_manual_price'] = true;
        $attributes['color_code'] = TintingTemplate::normalizeColorCode($tinting['color_code']);
        $attributes['color_name'] = trim($tinting['color_name']);
        $attributes['cost_total'] = (string) array_reduce(
            $components,
            fn (BigDecimal $cost, array $component): BigDecimal => $cost->plus($component['attributes']['cost_total']),
            $baseCost,
        )->toScale(2);

        return [...$line, 'base_quantity' => (string) $baseUnits, 'is_sealed_pack' => false, 'subtotal' => $subtotal, 'attributes' => $attributes, 'components' => $components];
    }

    /**
     * @throws SaleException
     */
    private function requireTintingItem(Product $product): void
    {
        $product->loadMissing('category');

        if ($product->category?->isTinting() !== true) {
            throw SaleException::notTintingItem($product->name);
        }
    }

    /**
     * @param  list<array{product_unit_id: int, quantity: numeric-string|float|int}>  $componentInputs  the colorants of one can
     * @param  BigDecimal  $cans  how many cans the line is
     * @return list<PricedComponent> the colorants of the whole line
     *
     * @throws SaleException
     */
    private function priceComponents(array $componentInputs, BigDecimal $cans): array
    {
        $productUnitsById = ProductUnit::query()
            ->with(['product.productUnits', 'product.category'])
            ->whereIn('id', array_column($componentInputs, 'product_unit_id'))
            ->get()
            ->keyBy('id');

        return array_map(function (array $componentInput) use ($productUnitsById, $cans): array {
            $productUnit = $productUnitsById->get($componentInput['product_unit_id']);
            $product = $productUnit?->product;

            if ($productUnit === null || $product === null) {
                throw SaleException::lineNotFound();
            }

            if ($product->trashed() || ! $product->is_active) {
                throw SaleException::productUnavailable($product->name);
            }

            if (! $productUnit->is_conversion_confirmed) {
                throw SaleException::conversionNotConfirmed($product->name, $productUnit->unit_code);
            }

            $this->requireTintingItem($product);

            if ($product->sealedPackUnit() !== null) {
                throw SaleException::colorantIsSealedPack($product->name);
            }

            $quantity = BigDecimal::of((string) $componentInput['quantity'])->multipliedBy($cans)->toScale(3, RoundingMode::HalfUp);
            $baseQuantity = $quantity->multipliedBy($productUnit->conversion_factor)->toScale(3, RoundingMode::HalfUp);

            return [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'base_unit_code' => $product->base_unit_code,
                'base_quantity' => (string) $baseQuantity,
                'attributes' => [
                    'product_id' => $product->id,
                    'product_unit_id' => $productUnit->id,
                    'product_name' => $product->name,
                    'unit_name' => $productUnit->unit_code,
                    'quantity' => (string) $quantity,
                    'conversion_snapshot' => $productUnit->conversion_factor,
                    'base_quantity' => (string) $baseQuantity,
                    'cost_total' => (string) $quantity->multipliedBy($productUnit->cost_price)->toScale(2, RoundingMode::HalfUp),
                ],
            ];
        }, $componentInputs);
    }
}
