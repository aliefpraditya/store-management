<?php

namespace App\Services;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseStatus;
use App\Models\Purchase;
use App\Models\Supplier;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * What the store bought and what came of it, per supplier, for a period. Two reports read the same goods receipts from two
 * sides: {@see self::bySupplier()} follows the notas written in the period (what was ordered, what has arrived good, what is
 * still on its way, what never arrived good, and the freight charged on the notas that are in a shipment), and {@see self::receivingBySupplier()} follows the receipts approved in the
 * period (what the goods that came in were worth, and what the carrier charged for bringing them). Money is returned as
 * decimal strings. Must run while the store's tenancy is initialized.
 *
 * A draft is no purchase yet and a cancelled nota is none any more, so neither is counted. What arrived is worked out from the
 * approved receipts only, at the price of the nota line, so that what was ordered less what arrived is exactly what did not:
 * on a nota still open it is "belum datang", and on a completed one (every container received) it is what arrived damaged or
 * short, which the carrier or the supplier refunds. A receipt that was taken back is not counted.
 *
 * @phpstan-type SupplierPurchaseRow array{supplier_id: int, supplier_name: string, purchase_count: int, ordered_total: string, received_total: string, pending_total: string, shortfall_total: string, freight_total: string}
 * @phpstan-type SupplierReceivingRow array{supplier_id: int, supplier_name: string, receipt_count: int, goods_total: string, freight_total: string, cost_total: string, damaged_total: string, carrier_refund_total: string, supplier_refund_total: string}
 */
class PurchaseReportService
{
    private const MONEY_SCALE = 2;

    /** The purchases that count: ordered, on the way or completed. */
    private const COUNTED_STATUSES = [PurchaseStatus::Ordered, PurchaseStatus::Shipped, PurchaseStatus::Completed];

    /**
     * The notas of the period (by the day written on them), per supplier, the biggest first, and what they add up to.
     *
     * @return array{totals: array{purchase_count: int, ordered_total: string, received_total: string, pending_total: string, shortfall_total: string, freight_total: string}, suppliers: list<SupplierPurchaseRow>}
     */
    public function bySupplier(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ordered = $this->countedPurchases($from, $to)
            ->groupBy('purchases.supplier_id')
            ->selectRaw('purchases.supplier_id, count(*) as purchase_count, sum(purchases.total_amount) as ordered_total, sum(case when purchases.status = ? then purchases.total_amount else 0 end) as completed_total', [PurchaseStatus::Completed->value])
            ->get()
            ->keyBy('supplier_id');

        $received = $this->receivedGoods($this->countedPurchases($from, $to))
            ->groupBy('purchases.supplier_id')
            ->selectRaw('purchases.supplier_id, sum(case when purchases.status = ? then '.$this->goodsValueSql().' else 0 end) as received_on_completed, sum(case when purchases.status != ? then '.$this->goodsValueSql().' else 0 end) as received_on_open', [PurchaseStatus::Completed->value, PurchaseStatus::Completed->value])
            ->get()
            ->keyBy('supplier_id');

        $freight = $this->countedPurchases($from, $to)
            ->join('purchase_items', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->join('shipment_lines', 'shipment_lines.purchase_item_id', '=', 'purchase_items.id')
            ->groupBy('purchases.supplier_id')
            ->selectRaw('purchases.supplier_id, sum(shipment_lines.freight_cost) as freight_total')
            ->get()
            ->keyBy('supplier_id');

        $names = $this->supplierNames();

        $rows = $ordered->map(function (object $row, int $supplierId) use ($received, $freight, $names): array {
            $receivedOnCompleted = BigDecimal::of((string) ($received[$supplierId]->received_on_completed ?? 0));
            $receivedOnOpen = BigDecimal::of((string) ($received[$supplierId]->received_on_open ?? 0));
            $orderedTotal = BigDecimal::of((string) $row->ordered_total);
            $completedTotal = BigDecimal::of((string) $row->completed_total);

            return [
                'supplier_id' => $supplierId,
                'supplier_name' => $names[$supplierId] ?? '-',
                'purchase_count' => (int) $row->purchase_count,
                'ordered_total' => $this->money($orderedTotal),
                'received_total' => $this->money($receivedOnCompleted->plus($receivedOnOpen)),
                'pending_total' => $this->money($orderedTotal->minus($completedTotal)->minus($receivedOnOpen)),
                'shortfall_total' => $this->money($completedTotal->minus($receivedOnCompleted)),
                'freight_total' => $this->money($freight[$supplierId]->freight_total ?? 0),
            ];
        })->sortByDesc(fn (array $row): string => $row['ordered_total'], SORT_NUMERIC)->values();

        return [
            'totals' => [
                'purchase_count' => (int) $rows->sum('purchase_count'),
                'ordered_total' => $this->sumOf($rows->all(), 'ordered_total'),
                'received_total' => $this->sumOf($rows->all(), 'received_total'),
                'pending_total' => $this->sumOf($rows->all(), 'pending_total'),
                'shortfall_total' => $this->sumOf($rows->all(), 'shortfall_total'),
                'freight_total' => $this->sumOf($rows->all(), 'freight_total'),
            ],
            'suppliers' => $rows->all(),
        ];
    }

    /**
     * The receipts approved in the period (by the day the goods arrived), per supplier of the goods, the biggest first: the
     * goods that came in good and the carrier's charge for them (together what they cost the store), what arrived damaged, and
     * what the carrier and the supplier refund for what did not arrive good. A receipt (one container) may carry the goods of
     * several suppliers, and counts once for each.
     *
     * @return array{totals: array{receipt_count: int, goods_total: string, freight_total: string, cost_total: string, damaged_total: string, carrier_refund_total: string, supplier_refund_total: string}, suppliers: list<SupplierReceivingRow>}
     */
    public function receivingBySupplier(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->receivedGoods($this->countedPurchases(null, null))
            ->whereBetween('goods_receipts.arrival_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('purchases.supplier_id')
            ->selectRaw(
                'purchases.supplier_id, count(distinct goods_receipts.id) as receipt_count, sum('.$this->goodsValueSql().') as goods_total, '
                .'sum(goods_receipt_lines.freight_cost * goods_receipt_lines.received_quantity * purchase_items.conversion_factor) as freight_total, '
                .'sum(goods_receipt_lines.damaged_quantity * purchase_items.unit_cost) as damaged_total, '
                .'sum(coalesce(goods_receipt_lines.carrier_refund_amount, 0)) as carrier_refund_total, '
                .'sum(coalesce(goods_receipt_lines.supplier_refund_amount, 0)) as supplier_refund_total'
            )
            ->get();

        $names = $this->supplierNames();

        $suppliers = $rows->map(fn (object $row): array => [
            'supplier_id' => (int) $row->supplier_id,
            'supplier_name' => $names[$row->supplier_id] ?? '-',
            'receipt_count' => (int) $row->receipt_count,
            'goods_total' => $this->money($row->goods_total),
            'freight_total' => $this->money($row->freight_total),
            'cost_total' => $this->money(BigDecimal::of((string) $row->goods_total)->plus((string) $row->freight_total)),
            'damaged_total' => $this->money($row->damaged_total),
            'carrier_refund_total' => $this->money($row->carrier_refund_total),
            'supplier_refund_total' => $this->money($row->supplier_refund_total),
        ])->sortByDesc(fn (array $row): string => $row['cost_total'], SORT_NUMERIC)->values();

        return [
            'totals' => [
                'receipt_count' => $this->distinctReceiptCount($from, $to),
                'goods_total' => $this->sumOf($suppliers->all(), 'goods_total'),
                'freight_total' => $this->sumOf($suppliers->all(), 'freight_total'),
                'cost_total' => $this->sumOf($suppliers->all(), 'cost_total'),
                'damaged_total' => $this->sumOf($suppliers->all(), 'damaged_total'),
                'carrier_refund_total' => $this->sumOf($suppliers->all(), 'carrier_refund_total'),
                'supplier_refund_total' => $this->sumOf($suppliers->all(), 'supplier_refund_total'),
            ],
            'suppliers' => $suppliers->all(),
        ];
    }

    /**
     * Receipts count once in the total even when their container carries several suppliers' goods, so the total is not the sum
     * of the rows.
     */
    private function distinctReceiptCount(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return (int) $this->receivedGoods($this->countedPurchases(null, null))
            ->whereBetween('goods_receipts.arrival_date', [$from->toDateString(), $to->toDateString()])
            ->distinct()
            ->count('goods_receipts.id');
    }

    /**
     * The notas that count, those written in the period when it is given.
     */
    private function countedPurchases(?CarbonImmutable $from, ?CarbonImmutable $to): Builder
    {
        $query = Purchase::query()->toBase()
            ->whereIn('purchases.status', array_map(fn (PurchaseStatus $status): string => $status->value, self::COUNTED_STATUSES));

        return $from === null || $to === null ? $query : $query->whereBetween('purchases.purchase_date', [$from->toDateString(), $to->toDateString()]);
    }

    /**
     * Narrows a query of notas to what the approved receipts brought in on them, line by line.
     */
    private function receivedGoods(Builder $purchases): Builder
    {
        return $purchases
            ->join('purchase_items', 'purchase_items.purchase_id', '=', 'purchases.id')
            ->join('shipment_lines', 'shipment_lines.purchase_item_id', '=', 'purchase_items.id')
            ->join('goods_receipt_lines', 'goods_receipt_lines.shipment_line_id', '=', 'shipment_lines.id')
            ->join('goods_receipts', 'goods_receipts.id', '=', 'goods_receipt_lines.goods_receipt_id')
            ->where('goods_receipts.status', GoodsReceiptStatus::Received->value);
    }

    /** What the good goods of a receipt line are worth at the price of the nota line. */
    private function goodsValueSql(): string
    {
        return 'goods_receipt_lines.received_quantity * purchase_items.unit_cost';
    }

    /**
     * @return Collection<int, string>
     */
    private function supplierNames(): Collection
    {
        return Supplier::query()->pluck('name', 'id');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function sumOf(array $rows, string $field): string
    {
        return $this->money(collect($rows)->reduce(fn (BigDecimal $total, array $row): BigDecimal => $total->plus($row[$field]), BigDecimal::zero()));
    }

    private function money(BigDecimal|string|int|float|null $amount): string
    {
        return (string) BigDecimal::of((string) ($amount ?? 0))->toScale(self::MONEY_SCALE, RoundingMode::HalfUp);
    }
}
