<?php

namespace App\Models;

use App\Enums\StockMovementType;
use App\Services\StockHistoryService;
use Database\Factories\StockMovementFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lives in the store database. The stock ledger: one signed row (base unit) per change, never edited or
 * deleted. `pack_change` is the signed change in whole sealed packs (0 for products without one) and `packs_after` the
 * count after it. `reference_type` is a short name such as `stock_opname`, see {@see StockHistoryService}. `cost_total` is what the
 * goods that went out or came in were worth, from the FIFO layers (`is_cost_estimated` when part of it was a stand-in).
 * `user_id` is the central user who caused the movement (no foreign key across databases), empty for rows brought over from the
 * old system.
 */
#[Fillable(['product_id', 'warehouse_id', 'moved_at', 'type', 'quantity', 'balance_after', 'pack_change', 'packs_after', 'reference_type', 'reference_id', 'user_id', 'note', 'cost_total', 'is_cost_estimated'])]
class StockMovement extends Model
{
    /** @use HasFactory<StockMovementFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'moved_at' => 'datetime',
            'type' => StockMovementType::class,
            'quantity' => 'decimal:3',
            'balance_after' => 'decimal:3',
            'pack_change' => 'integer',
            'packs_after' => 'integer',
            'cost_total' => 'decimal:2',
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
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
