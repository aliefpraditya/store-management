<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Services\StockTurnoverService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the stock turnover table. Expects `category`, `brand` and `productUnits` to be loaded and the stock totals and
 * figures of {@see StockTurnoverService::page()}.
 *
 * @mixin Product
 */
class StockTurnoverResource extends JsonResource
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
            'brand' => $this->brand?->name,
            'is_damaged_goods' => $this->is_damaged_goods,
            'sellable_stock' => $this->getAttribute('sellable_stock'),
            'sold_quantity' => $this->getAttribute('sold_quantity'),
            'turnover' => $this->getAttribute('turnover'),
            'days_left' => $this->getAttribute('days_left'),
            'cost_price' => $this->cost_price,
            'stock_value' => (string) BigDecimal::of((string) $this->getAttribute('stock_value'))->toScale(2, RoundingMode::HalfUp),
            'base_unit' => $this->base_unit_code,
            ...ProductListResource::unitDisplay($this->resource),
        ];
    }
}
