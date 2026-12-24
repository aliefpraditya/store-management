<?php

namespace App\Http\Resources;

use App\Models\ShipmentContainer;
use App\Models\ShipmentLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A container as the warehouse sees it before and while it is checked: where it came from and what its packing list says it
 * holds. Expects `shipment.carrier` and `lines.purchaseItem.purchase.supplier` plus `lines.purchaseItem.product` loaded.
 *
 * @mixin ShipmentContainer
 */
class ReceivingContainerResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->displayNumber(),
            'shipment_number' => $this->shipment->number,
            'carrier_name' => $this->shipment->carrierName(),
            'carrier_type' => $this->shipment->loadType()->payload(),
            'is_delivered_by_store' => $this->shipment->isDeliveredByStore(),
            'vessel_name' => $this->shipment->vessel_name,
            'departure_date' => $this->shipment->departure_date?->toDateString(),
            'expected_arrival_date' => $this->shipment->expectedArrivalDate()?->toDateString(),
            'is_overdue' => $this->shipment->isOverdueAt(today()),
            'lines_count' => $this->lines->count(),
            'default_warehouse_id' => $this->lines->first()?->purchaseItem->purchase->warehouse_id,
            'lines' => $this->lines->map(fn (ShipmentLine $line): array => [
                'shipment_line_id' => $line->id,
                'purchase_number' => $line->purchaseItem->purchase->number,
                'supplier_name' => $line->purchaseItem->purchase->supplier->name,
                'sku' => $line->purchaseItem->product->sku,
                'product_name' => $line->purchaseItem->product->name,
                'unit_code' => $line->purchaseItem->unit_code,
                'quantity' => $line->quantity,
            ])->values(),
            'create_url' => route('tenant.goods-receipts.create', ['tenant' => tenant('code'), 'container' => $this->id]),
        ];
    }
}
