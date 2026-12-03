<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lives in the store database. A colorant mixed into a tinted receipt line: it took `base_quantity` off the stock and its
 * `cost_total` is part of the line's cost, but it has no price of its own. The name, unit and conversion are copied at the
 * time of sale, like on the line itself.
 */
#[Fillable(['sale_item_id', 'product_id', 'product_unit_id', 'product_name', 'unit_name', 'quantity', 'conversion_snapshot', 'base_quantity', 'cost_total'])]
class SaleItemComponent extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'conversion_snapshot' => 'decimal:3',
            'base_quantity' => 'decimal:3',
            'cost_total' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<SaleItem, $this>
     */
    public function saleItem(): BelongsTo
    {
        return $this->belongsTo(SaleItem::class);
    }
}
