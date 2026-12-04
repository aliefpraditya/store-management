<?php

namespace App\Http\Resources;

use App\Models\StockTransfer;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the transfer list, seen from the store that is open: the other store is the one it was sent to or came from.
 * Expects `fromStore` and `toStore`.
 *
 * @mixin StockTransfer
 */
class StockTransferListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'created_at' => $this->created_at->toIso8601String(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'is_interrupted' => $this->pending_action !== null,
            'has_variance' => $this->has_variance,
            'from_store_name' => $this->fromStore->name,
            'to_store_name' => $this->toStore->name,
            'show_url' => route('tenant.stock-transfers.show', ['tenant' => tenant('code'), 'stock_transfer' => $this->id]),
        ];
    }
}
