<?php

namespace App\Services;

use App\Exceptions\SaleException;
use App\Models\ProductUnit;
use App\Models\TintingTemplate;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Turns a priced cart line into a tinted paint: the line is the base, its price is the one the Nippon system showed (typed
 * by the cashier, so it is the only price that does not come from the item form), and the colorants the machine mixed in
 * are components that take stock and add to the line's cost but are not sold.
 *
 * The price is kept as the line's subtotal exactly, never rounded to the store's price step: the unit price is only what the
 * subtotal comes to per unit of the base, for display. Colorants are priced like any line is costed, by the cost price of the
 * unit, so the line's profit is its price less the cost of the base and every colorant.
 *
 * @phpstan-import-type PricedLine from CartPricer
 *
 * @phpstan-type TintingInput array{color_code: string, color_name: string, price: numeric-string|float|int, components?: list<array{product_unit_id: int, quantity: numeric-string|float|int}>}
 * @phpstan-type PricedComponent array{product_id: int, product_name: string, base_unit_code: string, base_quantity: string, attributes: array<string, mixed>}
 */
class TintedLinePricer
{
    /**
     * @param  PricedLine  $line
     * @param  TintingInput  $tinting
     * @return PricedLine&array{components: list<PricedComponent>}
     *
     * @throws SaleException
     */
    public function tint(array $line, array $tinting): array
    {
        $components = $this->priceComponents($tinting['components'] ?? []);
        $price = BigDecimal::of((string) $tinting['price'])->toScale(2, RoundingMode::HalfUp);
        $attributes = $line['attributes'];

        $attributes['unit_price'] = (string) $price->dividedBy($attributes['quantity'], 2, RoundingMode::HalfUp);
        $attributes['subtotal'] = (string) $price;
        $attributes['is_manual_price'] = true;
        $attributes['color_code'] = TintingTemplate::normalizeColorCode($tinting['color_code']);
        $attributes['color_name'] = trim($tinting['color_name']);
        $attributes['cost_total'] = (string) array_reduce(
            $components,
            fn (BigDecimal $cost, array $component): BigDecimal => $cost->plus($component['attributes']['cost_total']),
            BigDecimal::of($attributes['cost_total']),
        )->toScale(2);

        return [...$line, 'subtotal' => $price, 'attributes' => $attributes, 'components' => $components];
    }

    /**
     * @param  list<array{product_unit_id: int, quantity: numeric-string|float|int}>  $componentInputs
     * @return list<PricedComponent>
     *
     * @throws SaleException
     */
    private function priceComponents(array $componentInputs): array
    {
        $productUnitsById = ProductUnit::query()
            ->with(['product.productUnits'])
            ->whereIn('id', array_column($componentInputs, 'product_unit_id'))
            ->get()
            ->keyBy('id');

        return array_map(function (array $componentInput) use ($productUnitsById): array {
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

            if ($product->sealedPackUnit() !== null) {
                throw SaleException::colorantIsSealedPack($product->name);
            }

            $quantity = BigDecimal::of((string) $componentInput['quantity']);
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
