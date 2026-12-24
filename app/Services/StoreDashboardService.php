<?php

namespace App\Services;

use App\Enums\ApprovalKind;
use App\Enums\CashShiftStatus;
use App\Enums\CodSettlementStatus;
use App\Enums\DailyClosingStatus;
use App\Enums\DeliveryNoteStatus;
use App\Enums\SaleReturnStatus;
use App\Enums\SaleStatus;
use App\Enums\ShiftDifferenceStatus;
use App\Models\CashShift;
use App\Models\CodSettlement;
use App\Models\DailyClosing;
use App\Models\DeliveryNote;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\ShipmentContainer;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Numbers for the store dashboard. Must run while the store's tenancy is initialized.
 * Money is returned as decimal strings so nothing is rounded on the way to the screen.
 *
 * @phpstan-type Summary array{
 *     sales: array{gross_total: string, returns_total: string, net_total: string, receipt_count: int},
 *     low_stock_count: int,
 *     unconfirmed_units: array{units_count: int, products_count: int},
 *     pending: array{returns: int, cash_differences: int, cod_approvals: int, delivery_notes: int, unclosed_days: int, returns_to_inspect: int, overdue_containers: int, total: int},
 *     approvals: list<array{kind: string, reference: string, amount: string, show_url?: string, cashier_name?: string, register_name?: string, counted_at?: string|null}>,
 *     unclosed_days: list<array{date: string, label: string, show_url: string}>,
 *     returns_waiting: list<array{warehouse_id: int, warehouse_name: string, products_count: int, products: list<array{name: string, sku: string, quantity: string, unit: string}>, opname_url: string|null, start_url: string}>,
 *     overdue_containers: list<array{reference: string, shipment_number: string, carrier_name: string, expected_arrival_date: string, days_late: int, create_url: string}>,
 *     unfinished_delivery_notes: list<array{reference: string, recipient_name: string, status_label: string, show_url: string}>,
 *     open_shifts: list<array{id: int, cashier_name: string, register_name: string, opened_at: string}>
 * }
 */
class StoreDashboardService
{
    private const APPROVAL_LIMIT = 5;

    public function __construct(
        private readonly ReturnsInspectionService $returnsInspection,
        private readonly GoodsReceiptService $goodsReceipts,
    ) {}

    /**
     * @param  bool  $isUserAllowedToClose  whether the viewer may close a day; the reminder is left out for those who could not act on it
     * @param  bool  $isUserAllowedToInspectReturns  whether the viewer may start an opname; the same goes for the returns waiting to be inspected
     * @param  bool  $isUserAllowedToReceiveGoods  whether the viewer may receive goods at the warehouse; the same goes for the overdue containers
     * @return Summary
     */
    public function summary(CarbonInterface $today, bool $isUserAllowedToClose = false, bool $isUserAllowedToInspectReturns = false, bool $isUserAllowedToReceiveGoods = false): array
    {
        $overdueContainers = $isUserAllowedToReceiveGoods ? $this->goodsReceipts->overdueContainers($today) : collect();
        $pendingReturns = SaleReturn::query()->where('status', SaleReturnStatus::Pending);
        $pendingDifferences = CashShift::query()->where('difference_status', ShiftDifferenceStatus::PendingApproval);
        $unfinishedDeliveryNotes = DeliveryNote::query()->whereIn('status', DeliveryNoteStatus::unfinished());
        $unclosedDays = $this->unclosedDaysBefore($today);

        $pending = [
            'returns' => $pendingReturns->count(),
            'cash_differences' => $pendingDifferences->count(),
            'cod_approvals' => CodSettlement::query()->where('status', CodSettlementStatus::AwaitingApproval)->count(),
            'delivery_notes' => $unfinishedDeliveryNotes->count(),
            'unclosed_days' => $isUserAllowedToClose ? $unclosedDays->count('business_date') : 0,
            'returns_to_inspect' => $isUserAllowedToInspectReturns ? $this->returnsInspection->waitingCount() : 0,
            'overdue_containers' => $overdueContainers->count(),
        ];

        return [
            'sales' => $this->salesOf($today),
            'low_stock_count' => Product::query()->belowMinimumStock()->count(),
            'unconfirmed_units' => $this->unconfirmedUnits(),
            'pending' => [...$pending, 'total' => array_sum($pending)],
            'approvals' => [
                ...$this->pendingReturnApprovals(),
                ...$this->pendingCashDifferenceApprovals(),
                ...$this->pendingCodSettlementApprovals(),
            ],
            'unclosed_days' => $isUserAllowedToClose ? $this->unclosedDays($unclosedDays) : [],
            'returns_waiting' => $isUserAllowedToInspectReturns ? $this->returnsInspection->waitingByWarehouse(self::APPROVAL_LIMIT) : [],
            'overdue_containers' => $this->overdueContainerRows($overdueContainers->take(self::APPROVAL_LIMIT), $today),
            'unfinished_delivery_notes' => $this->unfinishedDeliveryNotes(),
            'open_shifts' => $this->openShifts(),
        ];
    }

    /**
     * Past business days that had a shift but were never closed, or were reopened and not closed again. A day with no
     * shift has nothing to close, and today is still running, so neither counts.
     *
     * @return Builder<CashShift>
     */
    private function unclosedDaysBefore(CarbonInterface $today): Builder
    {
        return CashShift::query()
            ->where('business_date', '<', $today->toDateString())
            ->whereNotIn('business_date', DailyClosing::query()->where('status', DailyClosingStatus::Closed)->select('business_date'))
            ->distinct();
    }

    /**
     * The oldest days first, since the longest unclosed one is the one to close first.
     *
     * @param  Builder<CashShift>  $unclosedDaysQuery
     * @return list<array{date: string, label: string, show_url: string}>
     */
    private function unclosedDays(Builder $unclosedDaysQuery): array
    {
        return $unclosedDaysQuery
            ->orderBy('business_date')
            ->limit(self::APPROVAL_LIMIT)
            ->get('business_date')
            ->map(fn (CashShift $shift): array => [
                'date' => $shift->business_date->toDateString(),
                'label' => $shift->business_date->format('d/m/Y'),
                'show_url' => route('tenant.daily-closings.show', ['tenant' => tenant('code'), 'date' => $shift->business_date->toDateString()]),
            ])
            ->all();
    }

    /**
     * Units whose conversion nobody confirmed yet (brought over from the old system), and the items they belong to.
     * Those units cannot be sold or counted until they are confirmed.
     *
     * @return array{units_count: int, products_count: int}
     */
    private function unconfirmedUnits(): array
    {
        $unconfirmedUnits = ProductUnit::query()->unconfirmed()->whereHas('product');

        return [
            'units_count' => $unconfirmedUnits->count(),
            'products_count' => $unconfirmedUnits->distinct()->count('product_units.product_id'),
        ];
    }

    /**
     * Net sales are completed receipts of the business day minus the value of returns completed in the shifts of that
     * business day (the day closing and the sales report count them the same way).
     *
     * @return array{gross_total: string, returns_total: string, net_total: string, receipt_count: int}
     */
    private function salesOf(CarbonInterface $day): array
    {
        $completedSales = Sale::query()
            ->where('business_date', $day->toDateString())
            ->where('status', SaleStatus::Completed);

        $gross = BigDecimal::of((string) $completedSales->sum('total'))->toScale(2);
        $returns = BigDecimal::of((string) SaleReturn::query()
            ->where('status', SaleReturnStatus::Completed)
            ->whereIn('cash_shift_id', CashShift::query()->where('business_date', $day->toDateString())->select('id'))
            ->sum('credit_amount'))->toScale(2);

        return [
            'gross_total' => (string) $gross,
            'returns_total' => (string) $returns,
            'net_total' => (string) $gross->minus($returns),
            'receipt_count' => $completedSales->count(),
        ];
    }

    /**
     * @return list<array{kind: string, reference: string, amount: string}>
     */
    private function pendingReturnApprovals(): array
    {
        return SaleReturn::query()
            ->where('status', SaleReturnStatus::Pending)
            ->latest('id')
            ->limit(self::APPROVAL_LIMIT)
            ->get()
            ->map(fn (SaleReturn $return): array => [
                'kind' => ApprovalKind::SaleReturn->value,
                'reference' => $return->number,
                'amount' => $return->credit_amount,
            ])
            ->all();
    }

    /**
     * Oldest first, and with who and where: the shift waits holding its register shut, so the longest waiting one is the
     * one to decide first.
     *
     * @return list<array{kind: string, reference: string, amount: string, cashier_name: string, register_name: string, counted_at: string|null}>
     */
    private function pendingCashDifferenceApprovals(): array
    {
        return CashShift::query()
            ->with('register')
            ->where('difference_status', ShiftDifferenceStatus::PendingApproval)
            ->orderBy('id')
            ->limit(self::APPROVAL_LIMIT)
            ->get()
            ->map(fn (CashShift $shift): array => [
                'kind' => ApprovalKind::CashDifference->value,
                'reference' => $shift->label(),
                'amount' => $shift->cash_difference,
                'cashier_name' => $shift->cashier_name,
                'register_name' => $shift->register->name,
                'counted_at' => $shift->counted_at?->toIso8601String(),
            ])
            ->all();
    }

    /**
     * COD money received with a difference nobody approved yet. Each links to its receipt, where it is approved.
     *
     * @return list<array{kind: string, reference: string, amount: string, show_url: string}>
     */
    private function pendingCodSettlementApprovals(): array
    {
        return CodSettlement::query()
            ->with('sale')
            ->where('status', CodSettlementStatus::AwaitingApproval)
            ->latest('id')
            ->limit(self::APPROVAL_LIMIT)
            ->get()
            ->map(fn (CodSettlement $settlement): array => [
                'kind' => ApprovalKind::CodSettlement->value,
                'reference' => $settlement->sale->number,
                'amount' => $settlement->amount,
                'show_url' => route('tenant.sales.show', ['tenant' => tenant('code'), 'sale' => $settlement->sale_id]),
            ])
            ->all();
    }

    /**
     * Each container links to its receiving form, so the clerk can start the check the moment it turns up.
     *
     * @param  Collection<int, ShipmentContainer>  $containers
     * @return list<array{reference: string, shipment_number: string, carrier_name: string, expected_arrival_date: string, days_late: int, create_url: string}>
     */
    private function overdueContainerRows(Collection $containers, CarbonInterface $today): array
    {
        return $containers
            ->map(fn (ShipmentContainer $container): array => [
                'reference' => $container->displayNumber(),
                'shipment_number' => $container->shipment->number,
                'carrier_name' => $container->shipment->carrierName(),
                'expected_arrival_date' => $container->shipment->expectedArrivalDate()->toDateString(),
                'days_late' => (int) $container->shipment->expectedArrivalDate()->diffInDays($today->copy()->startOfDay()),
                'create_url' => route('tenant.goods-receipts.create', ['tenant' => tenant('code'), 'container' => $container->id]),
            ])
            ->values()
            ->all();
    }

    /**
     * The delivery notes still on their way, oldest first since those have waited longest.
     *
     * @return list<array{reference: string, recipient_name: string, status_label: string, show_url: string}>
     */
    private function unfinishedDeliveryNotes(): array
    {
        return DeliveryNote::query()
            ->whereIn('status', DeliveryNoteStatus::unfinished())
            ->orderBy('id')
            ->limit(self::APPROVAL_LIMIT)
            ->get()
            ->map(fn (DeliveryNote $note): array => [
                'reference' => $note->number,
                'recipient_name' => $note->recipient_name,
                'status_label' => $note->status->label(),
                'show_url' => route('tenant.delivery-notes.show', ['tenant' => tenant('code'), 'delivery_note' => $note->id]),
            ])
            ->all();
    }

    /**
     * @return list<array{id: int, cashier_name: string, register_name: string, opened_at: string}>
     */
    private function openShifts(): array
    {
        return CashShift::query()
            ->with('register')
            ->where('status', CashShiftStatus::Open)
            ->orderBy('opened_at')
            ->get()
            ->map(fn (CashShift $shift): array => [
                'id' => $shift->id,
                'cashier_name' => $shift->cashier_name,
                'register_name' => $shift->register->name,
                'opened_at' => $shift->opened_at->toIso8601String(),
            ])
            ->all();
    }
}
