<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Lives in the central database. One product of a transfer: what the sender typed and sent (in the sender's own sku and
 * name, snapshotted), and, once the receiver has picked the product it matches in its own store, what arrived. The two
 * stores name the same article differently, so nothing here links one store's product to the other's except this row.
 */
#[Fillable(['stock_transfer_id', 'from_product_id', 'from_sku', 'from_name', 'base_unit_code', 'entered_unit_code', 'entered_quantity', 'conversion_snapshot', 'sent_quantity', 'sent_packs', 'selling_price', 'selling_price_unit_code', 'to_product_id', 'to_sku', 'to_name', 'received_quantity', 'received_packs', 'variance_note'])]
class StockTransferItem extends Model
{
    use CentralConnection;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entered_quantity' => 'decimal:3',
            'conversion_snapshot' => 'decimal:3',
            'sent_quantity' => 'decimal:3',
            'sent_packs' => 'integer',
            'selling_price' => 'decimal:2',
            'received_quantity' => 'decimal:3',
            'received_packs' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<StockTransfer, $this>
     */
    public function stockTransfer(): BelongsTo
    {
        return $this->belongsTo(StockTransfer::class);
    }

    public function isMatched(): bool
    {
        return $this->to_product_id !== null;
    }
}
