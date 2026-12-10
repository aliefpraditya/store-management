<?php

namespace App\Services;

use App\Enums\ShiftDifferenceStatus;
use App\Models\CashShift;
use App\Services\Concerns\PaginatesReportRows;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * How the cash of the shifts came out: of the shifts counted in a period (by their business day), how many were off, how
 * much was missing and how much was over, per cashier and shift by shift. A difference is what the cashier counted minus
 * what the system said should be in the drawer, so a minus is cash missing and a plus cash found. A shift still open has no
 * count yet and is left out. Money is returned as decimal strings. Must run while the store's tenancy is initialized.
 *
 * @phpstan-import-type ReportPage from PaginatesReportRows
 *
 * @phpstan-type CashierDifferences array{cashier_id: int, cashier_name: string, shift_count: int, difference_count: int, shortage_total: string, surplus_total: string, net_difference: string}
 */
class CashDifferenceReportService
{
    use PaginatesReportRows;

    /** How many shifts with a difference one page of the list holds. */
    public const SHIFTS_PER_PAGE = 15;

    /**
     * The figures of the period: the shifts counted, how many of them were off, the cash missing and the cash found added
     * up apart (so a shortage on one shift is not hidden by a surplus on another), what they come to together, and how many
     * differences still wait for an admin to decide.
     *
     * @return array{shift_count: int, difference_count: int, shortage_total: string, surplus_total: string, net_difference: string, pending_count: int, cashiers: list<CashierDifferences>}
     */
    public function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $figures = $this->countedShifts($from, $to)->toBase()->selectRaw($this->differenceFiguresSql().', count(case when difference_status = ? then 1 end) as pending_count', [ShiftDifferenceStatus::PendingApproval->value])->first();

        return [
            'shift_count' => (int) $figures->shift_count,
            'difference_count' => (int) $figures->difference_count,
            'shortage_total' => $this->money($figures->shortage_total),
            'surplus_total' => $this->money($figures->surplus_total),
            'net_difference' => $this->money(BigDecimal::of((string) $figures->surplus_total)->minus((string) $figures->shortage_total)),
            'pending_count' => (int) $figures->pending_count,
            'cashiers' => $this->cashiers($from, $to),
        ];
    }

    /**
     * One page of the shifts that were off, the newest first, with the figures of the count and what was decided about the
     * difference. A page past the last one gives the last.
     *
     * @return array{data: list<array{id: int, label: string, business_date: string, cashier_name: string, register_name: string|null, expected_cash: string, counted_cash: string, cash_difference: string, difference_status: string, difference_status_label: string, closing_note: string|null}>}&ReportPage
     */
    public function shiftsPage(CarbonImmutable $from, CarbonImmutable $to, int $page): array
    {
        $shifts = $this->countedShifts($from, $to)
            ->where('cash_difference', '!=', 0)
            ->with('register:id,name')
            ->orderByDesc('business_date')
            ->orderByDesc('id');

        $paginator = $this->clampedPage($shifts, $page, self::SHIFTS_PER_PAGE);

        return [
            'data' => $paginator->getCollection()->map(fn (CashShift $shift): array => [
                'id' => $shift->id,
                'label' => $shift->label(),
                'business_date' => $shift->business_date->toDateString(),
                'cashier_name' => (string) $shift->cashier_name,
                'register_name' => $shift->register?->name,
                'expected_cash' => $this->money($shift->expected_cash),
                'counted_cash' => $this->money($shift->counted_cash),
                'cash_difference' => $this->money($shift->cash_difference),
                'difference_status' => $shift->difference_status->value,
                'difference_status_label' => $shift->difference_status->label(),
                'closing_note' => $shift->closing_note,
            ])->all(),
            ...$this->pageOf($paginator),
        ];
    }

    /**
     * The cashiers of the period, the one with the most cash missing first.
     *
     * @return list<CashierDifferences>
     */
    private function cashiers(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->countedShifts($from, $to)->toBase()
            ->groupBy('cashier_id')
            ->selectRaw('cashier_id, max(cashier_name) as cashier_name, '.$this->differenceFiguresSql())
            ->orderByRaw('shortage_total desc')
            ->orderByRaw('max(cashier_name)')
            ->get()
            ->map(fn (object $row): array => [
                'cashier_id' => (int) $row->cashier_id,
                'cashier_name' => (string) $row->cashier_name,
                'shift_count' => (int) $row->shift_count,
                'difference_count' => (int) $row->difference_count,
                'shortage_total' => $this->money($row->shortage_total),
                'surplus_total' => $this->money($row->surplus_total),
                'net_difference' => $this->money(BigDecimal::of((string) $row->surplus_total)->minus((string) $row->shortage_total)),
            ])
            ->all();
    }

    /**
     * The shifts of the period that have been counted: a shift that waits for review has been counted, one that is still
     * open has not.
     *
     * @return Builder<CashShift>
     */
    private function countedShifts(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return CashShift::query()
            ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])
            ->whereNotNull('counted_at');
    }

    private function differenceFiguresSql(): string
    {
        return <<<'SQL'
            count(*) as shift_count,
            count(case when cash_difference != 0 then 1 end) as difference_count,
            coalesce(sum(case when cash_difference < 0 then -cash_difference else 0 end), 0) as shortage_total,
            coalesce(sum(case when cash_difference > 0 then cash_difference else 0 end), 0) as surplus_total
        SQL;
    }

    private function money(BigDecimal|string|int|float|null $amount): string
    {
        return (string) BigDecimal::of((string) ($amount ?? 0))->toScale(2, RoundingMode::HalfUp);
    }
}
