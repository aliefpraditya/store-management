<?php

namespace App\Http\Resources;

use App\Models\StockLayer;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the layer list of an item. Expects `warehouse` and `sourceMovement` to be loaded.
 *
 * @mixin StockLayer
 */
class StockLayerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'entered_at' => $this->entered_at->toIso8601String(),
            'warehouse' => $this->warehouse->name,
            'source' => $this->sourceMovement?->type->label(),
            'original_quantity' => $this->original_quantity,
            'remaining_quantity' => $this->remaining_quantity,
            'purchase_cost' => $this->purchase_cost,
            'freight_cost' => $this->freight_cost,
            'unit_cost' => $this->unit_cost,
            'remaining_value' => (string) BigDecimal::of($this->remaining_quantity)->multipliedBy($this->unit_cost)->toScale(2, RoundingMode::HalfUp),
            'is_cost_estimated' => $this->is_cost_estimated,
        ];
    }
}
