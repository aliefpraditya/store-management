<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Lives in the store database. One lot of a product in one warehouse for FIFO costing: how much came in, how much is left, and
 * what a base unit of it cost (`purchase_cost` and `freight_cost` apart, `unit_cost` their sum). `entered_at` orders the lots;
 * the oldest with something left is sold first. `is_cost_estimated` marks a cost that was not read from a purchase.
 */
#[Fillable(['product_id', 'warehouse_id', 'entered_at', 'original_quantity', 'remaining_quantity', 'purchase_cost', 'freight_cost', 'unit_cost', 'is_cost_estimated', 'source_movement_id'])]
class StockLayer extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entered_at' => 'datetime',
            'original_quantity' => 'decimal:3',
            'remaining_quantity' => 'decimal:3',
            'purchase_cost' => 'decimal:4',
            'freight_cost' => 'decimal:4',
            'unit_cost' => 'decimal:4',
            'is_cost_estimated' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return BelongsTo<Warehouse, $this>
     */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /**
     * The movement of the stock ledger that brought these goods in.
     *
     * @return BelongsTo<StockMovement, $this>
     */
    public function sourceMovement(): BelongsTo
    {
        return $this->belongsTo(StockMovement::class, 'source_movement_id');
    }

    /**
     * @return HasMany<StockLayerAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(StockLayerAllocation::class);
    }
}
