<?php

namespace App\Http\Resources;

use App\Models\PriceHistory;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the price history of an item: the unit (null for a purchase price a goods receipt set, which is per base unit),
 * what the price was and became, by how many percent it moved, where the change came from and who made it.
 *
 * @mixin PriceHistory
 */
class PriceHistoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'created_at' => $this->created_at->toIso8601String(),
            'unit_code' => $this->unit_code,
            'old_value' => $this->old_value,
            'new_value' => $this->new_value,
            'change_percent' => $this->changePercent(),
            'source_label' => $this->source->label(),
            'user_name' => $this->user_name,
            'note' => $this->note,
        ];
    }

    /**
     * How far the price moved from what it was, in percent to one decimal; null when it was 0, which has no percentage.
     */
    private function changePercent(): ?string
    {
        $oldValue = BigDecimal::of($this->old_value);

        if ($oldValue->isZero()) {
            return null;
        }

        return (string) BigDecimal::of($this->new_value)->minus($oldValue)->multipliedBy(100)->dividedBy($oldValue, 1, RoundingMode::HalfUp);
    }
}
