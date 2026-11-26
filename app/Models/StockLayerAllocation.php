<?php

namespace App\Models;

use App\Enums\StockLayerDirection;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lives in the store database. How much of a stock layer one ledger movement took (`consume`) or put back (`restore`). A
 * restore points at the take it undoes (`restores_allocation_id`), so a void or return can only give back what was taken.
 */
#[Fillable(['stock_layer_id', 'stock_movement_id', 'direction', 'quantity', 'restores_allocation_id'])]
class StockLayerAllocation extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['direction' => StockLayerDirection::class, 'quantity' => 'decimal:3'];
    }

    /**
     * @return BelongsTo<StockLayer, $this>
     */
    public function layer(): BelongsTo
    {
        return $this->belongsTo(StockLayer::class, 'stock_layer_id');
    }
}
