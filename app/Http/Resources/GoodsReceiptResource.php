<?php

namespace App\Http\Resources;

use App\Enums\GoodsReceiptStatus;
use App\Enums\Permission;
use App\Enums\PriceHistoryType;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\PriceHistory;
use App\Services\GoodsReceiptCostCalculator;
use App\Services\SellingPriceMarginCheck;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * A goods receipt for its detail and edit screens. Expects `warehouse`, `container.shipment.carrier`,
 * `container.lines.purchaseItem.purchase.supplier`, `container.lines.purchaseItem.product` and `lines.shipmentLine.purchaseItem.purchase.supplier`
 * plus `lines.shipmentLine.purchaseItem.product.productUnits` loaded. Costs and refunds of an approved receipt are the ones written when it was approved; before that they are worked out
 * as a preview with {@see GoodsReceiptCostCalculator}, the same way the approval will.
 *
 * @mixin GoodsReceipt
 */
class GoodsReceiptResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $routeParameters = ['tenant' => tenant('code'), 'goodsReceipt' => $this->id];
        $costMoves = $this->status === GoodsReceiptStatus::Received ? $this->costMovesWrittenByReceipt() : [];
        $canManageProducts = EnsureUserCanAccessStore::grants($request, Permission::ProductsManage);
        $lines = $this->lines->map(fn (GoodsReceiptLine $line): array => $this->lineOf($line, $costMoves, $canManageProducts));

        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'arrival_date' => $this->arrival_date->toDateString(),
            'warehouse_id' => $this->warehouse_id,
            'warehouse_name' => $this->warehouse->name,
            'notes' => $this->notes,
            'created_by_name' => $this->created_by_name,
            'submitted_by_name' => $this->submitted_by_name,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'approved_by_name' => $this->approved_by_name,
            'received_at' => $this->received_at?->toIso8601String(),
            'cancel_reason' => $this->cancel_reason,
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            'container' => ReceivingContainerResource::make($this->container)->resolve(),
            'lines' => $lines->values(),
            'totals' => $this->totalsOf($lines->all()),
            'is_editable' => $this->status->isEditable(),
            'can_submit' => $this->status === GoodsReceiptStatus::Draft,
            'can_cancel' => in_array($this->status, [GoodsReceiptStatus::Draft, GoodsReceiptStatus::Submitted], true),
            'can_approve' => $this->status === GoodsReceiptStatus::Submitted && EnsureUserCanAccessStore::grants($request, Permission::GoodsReceiptsApprove),
            'can_reopen' => $this->status === GoodsReceiptStatus::Submitted && EnsureUserCanAccessStore::grants($request, Permission::GoodsReceiptsApprove),
            'can_reverse' => $this->status === GoodsReceiptStatus::Received && EnsureUserCanAccessStore::grants($request, Permission::GoodsReceiptsApprove),
            'urls' => [
                'index' => route('tenant.goods-receipts.index', ['tenant' => tenant('code')]),
                'edit' => route('tenant.goods-receipts.edit', $routeParameters),
                'update' => route('tenant.goods-receipts.update', $routeParameters),
                'submit' => route('tenant.goods-receipts.submit', $routeParameters),
                'cancel' => route('tenant.goods-receipts.cancel', $routeParameters),
                'approve' => route('tenant.goods-receipts.approve', $routeParameters),
                'reopen' => route('tenant.goods-receipts.reopen', $routeParameters),
                'reverse' => route('tenant.goods-receipts.reverse', $routeParameters),
            ],
        ];
    }

    /**
     * The purchase price each product had before and after this approved receipt, as the price history wrote it. A product on
     * several lines has one move from the first old price to the last new one.
     *
     * @return array<int, array{old: BigDecimal, new: BigDecimal}>
     */
    private function costMovesWrittenByReceipt(): array
    {
        return PriceHistory::query()
            ->where('type', PriceHistoryType::Purchase)
            ->where('reference_type', 'goods_receipt')
            ->where('reference_id', $this->id)
            ->orderBy('id')
            ->get()
            ->groupBy('product_id')
            ->map(fn (Collection $rows): array => ['old' => BigDecimal::of((string) $rows->first()->old_value), 'new' => BigDecimal::of((string) $rows->last()->new_value)])
            ->all();
    }

    /**
     * What the line does to the selling price of its product. An approved receipt answers with the move its history wrote; one
     * that is not approved yet, with the move it would make from the current purchase price to its own cost.
     *
     * @param  array<int, array{old: BigDecimal, new: BigDecimal}>  $costMoves
     * @return array{unit_code: string, selling_price: string, unit_cost: string, margin_before: string|null, margin_after: string, is_below_cost: bool}|null
     */
    private function sellingPriceAlertOf(GoodsReceiptLine $line, BigDecimal $unitCost, bool $isCostBrought, array $costMoves): ?array
    {
        $product = $line->shipmentLine->purchaseItem->product;
        $isReceived = $this->status === GoodsReceiptStatus::Received;

        $move = match (true) {
            $isReceived => $costMoves[$product->id] ?? null,
            $isCostBrought => ['old' => BigDecimal::of((string) $product->cost_price), 'new' => $unitCost],
            default => null,
        };

        return $move === null ? null : app(SellingPriceMarginCheck::class)->thinnestMarginAfterRise($product, $move['old'], $move['new']);
    }

    /**
     * @param  array<int, array{old: BigDecimal, new: BigDecimal}>  $costMoves
     * @return array<string, mixed>
     */
    private function lineOf(GoodsReceiptLine $line, array $costMoves, bool $canManageProducts): array
    {
        $calculator = app(GoodsReceiptCostCalculator::class);
        $figures = $calculator->figuresOf($line);
        $item = $line->shipmentLine->purchaseItem;
        $isCostWritten = $line->purchase_cost !== null;

        $purchaseCost = $isCostWritten ? BigDecimal::of((string) $line->purchase_cost) : $figures['purchase_cost'];
        $freightCost = $isCostWritten ? BigDecimal::of((string) $line->freight_cost) : $figures['freight_cost'];
        $unitCost = $purchaseCost->plus($freightCost);
        $goodValue = $unitCost->multipliedBy($figures['received_base_quantity'])->toScale(2, RoundingMode::HalfUp);
        $currentCostPrice = BigDecimal::of((string) $item->product->cost_price);

        return [
            'shipment_line_id' => $line->shipment_line_id,
            'purchase_number' => $item->purchase->number,
            'supplier_name' => $item->purchase->supplier->name,
            'sku' => $item->product->sku,
            'product_name' => $item->product->name,
            'unit_code' => $item->unit_code,
            'base_unit_code' => $item->product->base_unit_code,
            'shipped_quantity' => (string) $line->shipmentLine->quantity,
            'received_quantity' => (string) $line->received_quantity,
            'damaged_quantity' => (string) $line->damaged_quantity,
            'carrier_shortage_quantity' => (string) $figures['carrier_shortage_quantity'],
            'received_base_quantity' => (string) $figures['received_base_quantity'],
            'purchase_cost' => (string) $purchaseCost,
            'freight_cost' => (string) $freightCost,
            'unit_cost' => (string) $unitCost,
            'good_value' => (string) $goodValue,
            'carrier_refund_amount' => $isCostWritten ? (string) $line->carrier_refund_amount : (string) $figures['carrier_refund_amount'],
            'supplier_shortage_quantity' => $line->supplier_shortage_quantity === null ? null : (string) $line->supplier_shortage_quantity,
            'supplier_refund_amount' => $line->supplier_refund_amount === null ? null : (string) $line->supplier_refund_amount,
            'current_cost_price' => (string) $currentCostPrice,
            'is_cost_changed' => $figures['received_base_quantity']->isPositive() && ! $unitCost->toScale(2, RoundingMode::HalfUp)->isEqualTo($currentCostPrice->toScale(2)),
            'selling_price_alert' => $this->sellingPriceAlertOf($line, $unitCost, $figures['received_base_quantity']->isPositive(), $costMoves),
            'product_url' => $canManageProducts ? route('tenant.products.edit', ['tenant' => tenant('code'), 'product' => $item->product_id]) : null,
        ];
    }

    /**
     * What the whole receipt brings in and what is refunded for it. The supplier's share is only known once the receipt that
     * closes a purchase line is approved, so before that it is not part of the sum.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{good_value: string, carrier_refund_amount: string, supplier_refund_amount: string, total_refund_amount: string, cost_changes_count: int, margin_drops_count: int, below_cost_count: int}
     */
    private function totalsOf(array $lines): array
    {
        $sum = fn (string $key): BigDecimal => array_reduce($lines, fn (BigDecimal $total, array $line): BigDecimal => $total->plus((string) ($line[$key] ?? '0')), BigDecimal::zero())->toScale(2, RoundingMode::HalfUp);

        $carrierRefund = $sum('carrier_refund_amount');
        $supplierRefund = $sum('supplier_refund_amount');

        return [
            'good_value' => (string) $sum('good_value'),
            'carrier_refund_amount' => (string) $carrierRefund,
            'supplier_refund_amount' => (string) $supplierRefund,
            'total_refund_amount' => (string) $carrierRefund->plus($supplierRefund),
            'cost_changes_count' => count(array_filter($lines, fn (array $line): bool => $line['is_cost_changed'])),
            'margin_drops_count' => count(array_filter($lines, fn (array $line): bool => $line['selling_price_alert'] !== null)),
            'below_cost_count' => count(array_filter($lines, fn (array $line): bool => $line['selling_price_alert']['is_below_cost'] ?? false)),
        ];
    }
}
