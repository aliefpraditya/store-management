<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Services\StockValuationService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the stock valuation table. Expects `category` to be loaded and the columns of
 * {@see StockValuationService::productsPage()}.
 *
 * @mixin Product
 */
class StockValuationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'category' => $this->category->name,
            'is_active' => $this->is_active,
            'base_unit' => $this->base_unit_code,
            'layer_quantity' => $this->scaled('layer_quantity', 3),
            'stock_quantity' => $this->scaled('stock_quantity', 3),
            'layer_value' => $this->scaled('layer_value', 2),
            'average_cost' => StockValuationService::averageCost($this->getAttribute('layer_value'), $this->getAttribute('layer_quantity')),
            'is_cost_estimated' => (float) $this->getAttribute('estimated_value') > 0,
            'has_mismatch' => (bool) $this->getAttribute('has_mismatch'),
            'oldest_entered_at' => $this->getAttribute('oldest_entered_at') === null ? null : CarbonImmutable::parse($this->getAttribute('oldest_entered_at'))->toIso8601String(),
            'layers_url' => route('tenant.reports.stock.valuation.layers', ['tenant' => tenant('code'), 'product' => $this->id]),
        ];
    }

    /**
     * A figure the query summed, as a decimal string with the scale of what it counts (the database gives it with the scale of
     * its sum, or as a bare 0 when nothing was summed).
     */
    private function scaled(string $attribute, int $scale): string
    {
        return (string) BigDecimal::of((string) $this->getAttribute($attribute))->toScale($scale, RoundingMode::HalfUp);
    }
}
