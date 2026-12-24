<?php

namespace App\Http\Resources;

use App\Models\GoodsReceipt;
use App\Models\Shipment;
use App\Models\ShipmentAttachment;
use App\Models\ShipmentContainer;
use App\Models\ShipmentLine;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A shipment for its detail and edit screens. Expects `carrier`, `attachments`, `purchases.supplier`, `purchases.items.product` and
 * `containers.lines.purchaseItem.purchase.supplier`, `containers.lines.purchaseItem.product` and `containers.receipts` loaded.
 *
 * `allocations` and `container_freights` are what the edit form starts from. A container's `unallocated_freight_cost` is what its
 * bill holds beyond the freight of its lines: it is booked as an expense when the shipment departs.
 *
 * @mixin Shipment
 */
class ShipmentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $routeParameters = ['tenant' => tenant('code'), 'shipment' => $this->id];

        return [
            'id' => $this->id,
            'number' => $this->number,
            'carrier_id' => $this->carrier_id,
            'carrier_name' => $this->carrierName(),
            'carrier_type' => $this->loadType()->payload(),
            'vessel_name' => $this->vessel_name,
            'departure_date' => $this->departure_date?->toDateString(),
            'estimated_arrival_date' => $this->estimated_arrival_date?->toDateString(),
            'expected_arrival_date' => $this->expectedArrivalDate()?->toDateString(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'notes' => $this->notes,
            'created_by_name' => $this->created_by_name,
            'shipped_at' => $this->shipped_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'is_editable' => $this->status->isEditable(),
            'purchases' => ShipmentPurchaseResource::collection($this->purchases)->resolve(),
            'shortages' => $this->shortages(),
            'containers' => $this->containers->map(fn (ShipmentContainer $container): array => [
                'id' => $container->id,
                'number' => $container->displayNumber(),
                'total_freight_cost' => $this->sumOfFreight($container->lines->all()),
                'unallocated_freight_cost' => $this->unallocatedFreightOf($container),
                'receipt' => $this->receiptOf($container),
                'lines' => $container->lines->map(fn (ShipmentLine $line): array => [
                    'purchase_item_id' => $line->purchase_item_id,
                    'purchase_number' => $line->purchaseItem->purchase->number,
                    'supplier_name' => $line->purchaseItem->purchase->supplier->name,
                    'sku' => $line->purchaseItem->product->sku,
                    'product_name' => $line->purchaseItem->product->name,
                    'unit_code' => $line->purchaseItem->unit_code,
                    'quantity' => $line->quantity,
                    'freight_cost' => $line->freight_cost,
                ])->values(),
            ])->values(),
            'allocations' => $this->containers->flatMap(fn (ShipmentContainer $container) => $container->lines->map(fn (ShipmentLine $line): array => [
                'purchase_item_id' => $line->purchase_item_id,
                'container_number' => $container->number,
                'quantity' => $line->quantity,
                'freight_cost' => $line->freight_cost,
            ]))->values(),
            'container_freights' => $this->containers
                ->filter(fn (ShipmentContainer $container): bool => $container->freight_total !== null)
                ->map(fn (ShipmentContainer $container): array => ['number' => $container->number, 'freight_total' => $container->freight_total])
                ->values(),
            'attachments' => $this->attachments->map(fn (ShipmentAttachment $attachment): array => [
                'id' => $attachment->id,
                'name' => $attachment->original_name,
                'size' => $attachment->size,
                'url' => route('tenant.shipments.attachments.show', [...$routeParameters, 'attachment' => $attachment->id]),
                'delete_url' => route('tenant.shipments.attachments.destroy', [...$routeParameters, 'attachment' => $attachment->id]),
            ])->values(),
            'total_freight_cost' => $this->billedFreight(),
            'urls' => [
                'index' => route('tenant.shipments.index', ['tenant' => tenant('code')]),
                'edit' => route('tenant.shipments.edit', $routeParameters),
                'update' => route('tenant.shipments.update', $routeParameters),
                'cancel' => route('tenant.shipments.cancel', $routeParameters),
                'attachments' => route('tenant.shipments.attachments.store', $routeParameters),
            ],
        ];
    }

    /**
     * Where the warehouse stands with a container: its receipt that was not cancelled, or null while nobody has started.
     *
     * @return array{number: string, status: string, status_label: string, url: string}|null
     */
    private function receiptOf(ShipmentContainer $container): ?array
    {
        $receipt = $container->receipts->first(fn (GoodsReceipt $candidate): bool => $candidate->status->holdsContainer());

        if ($receipt === null) {
            return null;
        }

        return [
            'number' => $receipt->number,
            'status' => $receipt->status->value,
            'status_label' => $receipt->status->label(),
            'url' => route('tenant.goods-receipts.show', ['tenant' => tenant('code'), 'goodsReceipt' => $receipt->id]),
        ];
    }

    /**
     * What a nota says but the packing list does not hold, per purchase line. Goods that never reached the carrier are a
     * shortage on the supplier's side and are refunded; the list is empty when everything on the notas is in a container.
     *
     * @return list<array<string, mixed>>
     */
    private function shortages(): array
    {
        $shippedByItem = [];

        foreach ($this->containers as $container) {
            foreach ($container->lines as $line) {
                $shippedByItem[$line->purchase_item_id] = ($shippedByItem[$line->purchase_item_id] ?? BigDecimal::zero())->plus((string) $line->quantity);
            }
        }

        $shortages = [];

        foreach ($this->purchases as $purchase) {
            foreach ($purchase->items as $item) {
                $shippedQuantity = $shippedByItem[$item->id] ?? BigDecimal::zero();
                $shortageQuantity = BigDecimal::of((string) $item->quantity)->minus($shippedQuantity);

                if ($shortageQuantity->isPositive()) {
                    $shortages[] = [
                        'purchase_number' => $purchase->number,
                        'supplier_name' => $purchase->supplier->name,
                        'sku' => $item->product->sku,
                        'product_name' => $item->product->name,
                        'unit_code' => $item->unit_code,
                        'ordered_quantity' => (string) $item->quantity,
                        'shipped_quantity' => (string) $shippedQuantity->toScale(3),
                        'shortage_quantity' => (string) $shortageQuantity->toScale(3),
                    ];
                }
            }
        }

        return $shortages;
    }

    /**
     * What the carrier billed in all: the bill of each container, or its lines' freight for a shipment made before containers had
     * a bill.
     */
    private function billedFreight(): string
    {
        $billed = $this->containers->reduce(
            fn (BigDecimal $sum, ShipmentContainer $container): BigDecimal => $sum->plus($container->freight_total !== null ? (string) $container->freight_total : $this->sumOfFreight($container->lines->all())),
            BigDecimal::zero(),
        );

        return (string) $billed->toScale(2);
    }

    /**
     * What the container's bill holds beyond its lines' freight; zero when it has no bill.
     */
    private function unallocatedFreightOf(ShipmentContainer $container): string
    {
        if ($container->freight_total === null) {
            return '0.00';
        }

        $unallocatedFreight = BigDecimal::of((string) $container->freight_total)->minus($this->sumOfFreight($container->lines->all()));

        return (string) ($unallocatedFreight->isPositive() ? $unallocatedFreight : BigDecimal::zero())->toScale(2);
    }

    /**
     * @param  list<ShipmentLine>  $lines
     */
    private function sumOfFreight(array $lines): string
    {
        $total = array_reduce($lines, fn (BigDecimal $sum, ShipmentLine $line): BigDecimal => $sum->plus((string) $line->freight_cost), BigDecimal::zero());

        return (string) $total->toScale(2);
    }
}
