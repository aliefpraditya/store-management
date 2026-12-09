<?php

namespace App\Http\Resources;

use App\Models\GoodsReceipt;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the goods receipt list. Expects `container.shipment.carrier` and `warehouse` loaded.
 *
 * @mixin GoodsReceipt
 */
class GoodsReceiptListResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'number' => $this->number,
            'container_number' => $this->container->displayNumber(),
            'shipment_number' => $this->container->shipment->number,
            'carrier_name' => $this->container->shipment->carrierName(),
            'warehouse_name' => $this->warehouse->name,
            'arrival_date' => $this->arrival_date->toDateString(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'url' => route('tenant.goods-receipts.show', ['tenant' => tenant('code'), 'goodsReceipt' => $this->id]),
        ];
    }
}
