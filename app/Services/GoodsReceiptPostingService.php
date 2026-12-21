<?php

namespace App\Services;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StockMovementType;
use App\Exceptions\GoodsReceiptException;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\Purchase;
use App\Models\Shipment;
use App\Models\ShipmentLine;
use App\Models\StockLayer;
use App\Models\User;
use App\Services\StockLayers\LayerCost;
use App\Services\StockLayers\StockLayerHint;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What approving a goods receipt does, and what taking it back undoes. Approving puts what arrived good on the shelf of the
 * receipt's warehouse, one FIFO layer per line costed at the purchase price plus the line's freight, moves the product's
 * purchase price to that cost, writes down what is refunded for what did not arrive good, and completes every purchase whose
 * containers are all received (and marks the shipment received when all of its containers are). Reversing an approved receipt takes the goods out of the very layers it made, which is only
 * possible while none of them was sold or moved; the purchase price is left where the receipt put it (it is a price that can be
 * set again), with the history showing it.
 */
class GoodsReceiptPostingService
{
    public function __construct(
        private readonly StockService $stock,
        private readonly GoodsReceiptCostCalculator $costs,
        private readonly ProductPurchasePriceService $purchasePrices,
    ) {}

    /**
     * @throws GoodsReceiptException
     */
    public function receive(GoodsReceipt $receipt, User $approver): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $approver): GoodsReceipt {
            $lockedReceipt = GoodsReceipt::query()->lockForUpdate()->findOrFail($receipt->id);

            if ($lockedReceipt->status !== GoodsReceiptStatus::Submitted) {
                throw GoodsReceiptException::notReceivable();
            }

            $lines = $this->linesInLockOrder($lockedReceipt);

            foreach ($lines as $line) {
                $this->postLine($lockedReceipt, $line, $approver);
            }

            $lockedReceipt->forceFill([
                'status' => GoodsReceiptStatus::Received,
                'approved_by' => $approver->id,
                'approved_by_name' => $approver->name,
                'received_at' => now(),
            ])->save();

            $this->syncPurchaseStatuses($lines);
            $this->syncShipmentStatus($lockedReceipt);

            return $lockedReceipt;
        }, StockService::DEADLOCK_ATTEMPTS);
    }

    /**
     * What approving the receipt would put on the shelf, in the base unit by product id, for telling the approver which
     * customer orders the goods would be set aside for.
     *
     * @return array<int, string>
     */
    public function expectedIncrease(GoodsReceipt $receipt): array
    {
        $increase = [];

        foreach ($this->linesInLockOrder($receipt) as $line) {
            $productId = $line->shipmentLine->purchaseItem->product_id;
            $received = $this->costs->figuresOf($line)['received_base_quantity'];

            $increase[$productId] = (string) BigDecimal::of($increase[$productId] ?? '0')->plus($received);
        }

        return $increase;
    }

    /**
     * Takes an approved receipt back with the reason: its goods leave the shelf again and its container can be received anew.
     *
     * @throws GoodsReceiptException when some of the goods were already sold or moved
     */
    public function reverse(GoodsReceipt $receipt, User $reverser, string $reason): GoodsReceipt
    {
        return DB::transaction(function () use ($receipt, $reverser, $reason): GoodsReceipt {
            $lockedReceipt = GoodsReceipt::query()->lockForUpdate()->findOrFail($receipt->id);

            if ($lockedReceipt->status !== GoodsReceiptStatus::Received) {
                throw GoodsReceiptException::notCancellable();
            }

            $lines = $this->linesInLockOrder($lockedReceipt);

            foreach ($lines as $line) {
                $this->assertGoodsStillWhole($line);
            }

            foreach ($lines as $line) {
                $this->takeBackLine($lockedReceipt, $line, $reverser);
            }

            $lockedReceipt->forceFill(['status' => GoodsReceiptStatus::Cancelled, 'cancel_reason' => trim($reason), 'cancelled_at' => now()])->save();

            $this->syncPurchaseStatuses($lines);
            $this->syncShipmentStatus($lockedReceipt);

            return $lockedReceipt;
        }, StockService::DEADLOCK_ATTEMPTS);
    }

    /**
     * The receipt's lines ordered by product, the order every writer of stock rows locks them in, so two receipts of the same
     * goods do not deadlock.
     *
     * @return Collection<int, GoodsReceiptLine>
     */
    private function linesInLockOrder(GoodsReceipt $receipt): Collection
    {
        return $receipt->lines()
            ->with(['shipmentLine.container', 'shipmentLine.purchaseItem.product.productUnits'])
            ->get()
            ->sortBy(fn (GoodsReceiptLine $line): int => $line->shipmentLine->purchaseItem->product_id)
            ->values();
    }

    private function postLine(GoodsReceipt $receipt, GoodsReceiptLine $line, User $approver): void
    {
        $figures = $this->costs->figuresOf($line);
        $item = $line->shipmentLine->purchaseItem;
        $supplierShortage = $this->supplierShortageIfLast($receipt, $line);

        $movement = null;

        if ($figures['received_base_quantity']->isPositive()) {
            $movement = $this->stock->record(
                $item->product_id,
                $receipt->warehouse_id,
                StockMovementType::GoodsReceipt,
                (string) $figures['received_base_quantity'],
                reference: $receipt,
                userId: $approver->id,
                note: "Penerimaan kontainer {$line->shipmentLine->container->displayNumber()}",
                packChange: $this->wholePacksIn($line),
                layerHint: StockLayerHint::cost(new LayerCost($figures['purchase_cost'], $figures['freight_cost'])),
            );

            $this->purchasePrices->setFromReceipt($item->product, $figures['unit_cost'], $receipt, $approver);
        }

        $line->forceFill([
            'purchase_cost' => (string) $figures['purchase_cost'],
            'freight_cost' => (string) $figures['freight_cost'],
            'carrier_refund_amount' => (string) $figures['carrier_refund_amount'],
            'supplier_shortage_quantity' => $supplierShortage === null ? null : (string) $supplierShortage['quantity'],
            'supplier_refund_amount' => $supplierShortage === null ? null : (string) $supplierShortage['refund_amount'],
            'stock_movement_id' => $movement?->id,
        ])->save();
    }

    /**
     * A product that is kept in whole sealed packs (a roll of wire) counts the packs that came in whole, when the line was
     * bought in that pack. Anything else leaves the count to the next opname.
     */
    private function wholePacksIn(GoodsReceiptLine $line): int
    {
        $item = $line->shipmentLine->purchaseItem;
        $sealedPackUnit = $item->product->sealedPackUnit();

        if ($sealedPackUnit === null || ! BigDecimal::of((string) $sealedPackUnit->conversion_factor)->isEqualTo((string) $item->conversion_factor)) {
            return 0;
        }

        $receivedQuantity = BigDecimal::of((string) $line->received_quantity);

        $isWhole = $receivedQuantity->isEqualTo($receivedQuantity->toScale(0, RoundingMode::Down));

        return $isWhole ? $receivedQuantity->toInt() : 0;
    }

    /**
     * What the nota holds beyond everything its containers carry, written on the receipt that closes the purchase line (the
     * last container of it to be received), since only then is the shortage settled. Null on any other receipt.
     *
     * @return array{quantity: BigDecimal, refund_amount: BigDecimal}|null
     */
    private function supplierShortageIfLast(GoodsReceipt $receipt, GoodsReceiptLine $line): ?array
    {
        $item = $line->shipmentLine->purchaseItem;
        $itemLines = ShipmentLine::query()->where('purchase_item_id', $item->id)->get(['id', 'shipment_container_id', 'quantity']);

        $receivedContainerIds = GoodsReceipt::query()
            ->whereIn('shipment_container_id', $itemLines->pluck('shipment_container_id'))
            ->where('status', GoodsReceiptStatus::Received)
            ->pluck('shipment_container_id');

        $isLastContainer = $itemLines->every(fn (ShipmentLine $itemLine): bool => $itemLine->shipment_container_id === $receipt->shipment_container_id || $receivedContainerIds->contains($itemLine->shipment_container_id));

        if (! $isLastContainer) {
            return null;
        }

        $shippedQuantity = $itemLines->reduce(fn (BigDecimal $sum, ShipmentLine $itemLine): BigDecimal => $sum->plus((string) $itemLine->quantity), BigDecimal::zero());
        $shortageQuantity = $this->costs->supplierShortageQuantity($item, $shippedQuantity);

        if (! $shortageQuantity->isPositive()) {
            return null;
        }

        return ['quantity' => $shortageQuantity, 'refund_amount' => $this->costs->supplierRefundAmount($item, $shortageQuantity)];
    }

    /**
     * @throws GoodsReceiptException
     */
    private function assertGoodsStillWhole(GoodsReceiptLine $line): void
    {
        if ($line->stock_movement_id === null) {
            return;
        }

        $layer = StockLayer::query()->where('source_movement_id', $line->stock_movement_id)->lockForUpdate()->first();

        if ($layer === null || ! BigDecimal::of((string) $layer->remaining_quantity)->isEqualTo((string) $layer->original_quantity)) {
            throw GoodsReceiptException::stockAlreadyUsed($line->shipmentLine->purchaseItem->product->name);
        }
    }

    private function takeBackLine(GoodsReceipt $receipt, GoodsReceiptLine $line, User $reverser): void
    {
        if ($line->stock_movement_id === null) {
            return;
        }

        $original = $line->stockMovement;

        $this->stock->record(
            $original->product_id,
            $original->warehouse_id,
            StockMovementType::GoodsReceiptCancel,
            (string) BigDecimal::of((string) $original->quantity)->negated(),
            reference: $receipt,
            userId: $reverser->id,
            note: "Batal penerimaan {$receipt->number}",
            packChange: -$original->pack_change,
            layerHint: StockLayerHint::reversing($original->id),
        );
    }

    /**
     * A shipment is received once every one of its containers has an approved receipt, and goes back to shipped when one of
     * those receipts is taken back. A shipment in any other state (a draft or a cancelled one has no receipts) is left alone.
     */
    private function syncShipmentStatus(GoodsReceipt $receipt): void
    {
        $shipment = Shipment::query()->lockForUpdate()->findOrFail($receipt->container->shipment_id);

        if (! in_array($shipment->status, [ShipmentStatus::Shipped, ShipmentStatus::Received], true)) {
            return;
        }

        $containerIds = $shipment->containers()->pluck('id');
        $receivedContainerCount = GoodsReceipt::query()->whereIn('shipment_container_id', $containerIds)->where('status', GoodsReceiptStatus::Received)->distinct()->count('shipment_container_id');

        $status = $containerIds->isNotEmpty() && $receivedContainerCount === $containerIds->count() ? ShipmentStatus::Received : ShipmentStatus::Shipped;

        if ($shipment->status !== $status) {
            $shipment->forceFill(['status' => $status])->save();
        }
    }

    /**
     * A purchase is completed once every container that holds goods of it has an approved receipt, and goes back to shipped
     * when one of those receipts is taken back.
     *
     * @param  Collection<int, GoodsReceiptLine>  $lines
     */
    private function syncPurchaseStatuses(Collection $lines): void
    {
        $purchaseIds = $lines->map(fn (GoodsReceiptLine $line): int => $line->shipmentLine->purchaseItem->purchase_id)->unique();

        foreach (Purchase::query()->with('items')->whereIn('id', $purchaseIds)->orderBy('id')->lockForUpdate()->get() as $purchase) {
            $containerIds = ShipmentLine::query()->whereIn('purchase_item_id', $purchase->items->pluck('id'))->distinct()->pluck('shipment_container_id');
            $receivedContainerCount = GoodsReceipt::query()->whereIn('shipment_container_id', $containerIds)->where('status', GoodsReceiptStatus::Received)->distinct()->count('shipment_container_id');

            $status = $receivedContainerCount === $containerIds->count() ? PurchaseStatus::Completed : PurchaseStatus::Shipped;

            if ($purchase->status !== $status) {
                $purchase->forceFill(['status' => $status])->save();
            }
        }
    }
}
