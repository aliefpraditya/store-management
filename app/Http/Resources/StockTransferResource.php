<?php

namespace App\Http\Resources;

use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A transfer in full. Expects `items`, `fromStore` and `toStore`. The store that is open decides which side of the
 * transfer it is (`is_sender`, `is_receiver`); the receiver sees the sender's product to match against its own.
 *
 * @mixin StockTransfer
 */
class StockTransferResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $store = tenant();

        return [
            'id' => $this->id,
            'number' => $this->number,
            'created_at' => $this->created_at->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'received_at' => $this->received_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'notes' => $this->notes,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'pending_action' => $this->pending_action?->value,
            'has_variance' => $this->has_variance,
            'from_store_name' => $this->fromStore->name,
            'to_store_name' => $this->toStore->name,
            'is_sender' => $this->isSentBy($store),
            'is_receiver' => $this->isReceivedBy($store),
            'items' => $this->items->map(fn (StockTransferItem $item): array => [
                'id' => $item->id,
                'from_sku' => $item->from_sku,
                'from_name' => $item->from_name,
                'base_unit_code' => $item->base_unit_code,
                'entered_unit_code' => $item->entered_unit_code,
                'entered_quantity' => $item->entered_quantity,
                'sent_quantity' => $item->sent_quantity,
                'selling_price' => $item->selling_price,
                'selling_price_unit_code' => $item->selling_price_unit_code,
                'to_sku' => $item->to_sku,
                'to_name' => $item->to_name,
                'received_quantity' => $item->received_quantity,
                'variance_note' => $item->variance_note,
            ])->all(),
        ];
    }
}
