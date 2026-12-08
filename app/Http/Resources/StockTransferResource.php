<?php

namespace App\Http\Resources;

use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A transfer in full. Expects `items`, `fromStore` and `toStore`; the users behind each step (`requestedBy`, `preparedBy`,
 * `sentBy`, `receivedBy`, `cancelledBy`, `rejectedBy`) are named when loaded. The store that is open decides which side of the
 * transfer it is (`is_giver`, `is_requester`). Each line carries the item the requester picked from the giver's list and how
 * many it asked for (`from_*`, `requested_*`), what the giver sends of it (`entered_*`, `sent_*`, and the giver's selling
 * price as a hint for the requester's own price, never its cost), the requester's own item it went into (`to_*`, empty until
 * the goods are received) and what arrived.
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
            'requested_at' => $this->requested_at?->toIso8601String(),
            'prepared_at' => $this->prepared_at?->toIso8601String(),
            'sent_at' => $this->sent_at?->toIso8601String(),
            'received_at' => $this->received_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'rejected_at' => $this->rejected_at?->toIso8601String(),
            'reject_reason' => $this->reject_reason,
            'requested_by_name' => $this->whenLoaded('requestedBy', fn (): ?string => $this->requestedBy?->name),
            'prepared_by_name' => $this->whenLoaded('preparedBy', fn (): ?string => $this->preparedBy?->name),
            'sent_by_name' => $this->whenLoaded('sentBy', fn (): ?string => $this->sentBy?->name),
            'received_by_name' => $this->whenLoaded('receivedBy', fn (): ?string => $this->receivedBy?->name),
            'cancelled_by_name' => $this->whenLoaded('cancelledBy', fn (): ?string => $this->cancelledBy?->name),
            'rejected_by_name' => $this->whenLoaded('rejectedBy', fn (): ?string => $this->rejectedBy?->name),
            'notes' => $this->notes,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'pending_action' => $this->pending_action?->value,
            'has_variance' => $this->has_variance,
            'from_store_name' => $this->fromStore->name,
            'from_store_phone' => $this->fromStore->phone,
            'to_store_name' => $this->toStore->name,
            'to_store_phone' => $this->toStore->phone,
            'is_giver' => $this->isSentBy($store),
            'is_requester' => $this->isReceivedBy($store),
            'items' => $this->items->map(fn (StockTransferItem $item): array => [
                'id' => $item->id,
                'is_added' => $item->is_added,
                'is_shipped' => $item->isShipped(),
                'base_unit_code' => $item->base_unit_code,
                'to_product_id' => $item->to_product_id,
                'to_sku' => $item->to_sku,
                'to_name' => $item->to_name,
                'requested_unit_code' => $item->requested_unit_code,
                'requested_quantity' => $item->requested_quantity,
                'requested_base_quantity' => $item->requested_base_quantity,
                'from_product_id' => $item->from_product_id,
                'from_sku' => $item->from_sku,
                'from_name' => $item->from_name,
                'entered_unit_code' => $item->entered_unit_code,
                'entered_quantity' => $item->entered_quantity,
                'sent_quantity' => $item->sent_quantity,
                'selling_price' => $item->selling_price,
                'selling_price_unit_code' => $item->selling_price_unit_code,
                'received_quantity' => $item->received_quantity,
                'variance_note' => $item->variance_note,
            ])->all(),
        ];
    }
}
