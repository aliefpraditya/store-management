<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

/**
 * Lives in the central database. One product of a transfer, with a side per store because the two stores name the same
 * article differently and nothing links one store's product to the other's except this row:
 *
 * - the giver's side (`from_*`, `entered_*`, `sent_*`): the product the requester picked from the giver's catalog, and what
 *   the giver sends of it (a line it cannot fill is sent as 0, the product stays on the line). `requested_*` is how many the
 *   requester asked for, in the unit it picked of that product;
 * - the requester's side (`to_*`): its own product that the goods go in, picked when they arrive;
 * - what arrived (`received_*`).
 *
 * A line the giver adds (a substitute, `is_added`) is told apart only by that flag: like every other line it has no
 * requester side until the requester picks its own product on receiving.
 */
#[Fillable(['stock_transfer_id', 'is_added', 'from_product_id', 'from_sku', 'from_name', 'from_barcode', 'base_unit_code', 'requested_unit_code', 'requested_quantity', 'requested_base_quantity', 'entered_unit_code', 'entered_quantity', 'conversion_snapshot', 'sent_quantity', 'sent_packs', 'selling_price', 'selling_price_unit_code', 'to_product_id', 'to_sku', 'to_name', 'received_quantity', 'received_packs', 'applied_cost', 'variance_note'])]
class StockTransferItem extends Model
{
    use CentralConnection;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_added' => 'boolean',
            'requested_quantity' => 'decimal:3',
            'requested_base_quantity' => 'decimal:3',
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

    /**
     * Whether the giver actually sends this line: it paired a product and gave a quantity above zero.
     */
    public function isShipped(): bool
    {
        return $this->from_product_id !== null && BigDecimal::of((string) $this->sent_quantity)->isPositive();
    }
}
