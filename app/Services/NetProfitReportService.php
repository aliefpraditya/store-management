<?php

namespace App\Services;

use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the store kept after its running costs: the gross profit of the sales (after returns and the dead stock loss, as the
 * sales report works it out) less the expenses recorded in the same period, by business day, in all and per category of
 * expense. An expense that was voided is no cost. Both the expenses taken from the cash drawer and those paid from elsewhere
 * count, since either is money the store spent. The cost of the goods is the estimate the sales report uses (the last purchase
 * price), so the net profit is an estimate too. Money is returned as decimal strings. Must run while the store's tenancy is
 * initialized.
 *
 * @phpstan-type NetProfitTotals array{net_sales: string, gross_profit: string, expenses_total: string, net_profit: string, net_margin_percent: string, expense_count: int}
 * @phpstan-type NetProfitDay array{date: string, net_sales: string, gross_profit: string, expenses_total: string, net_profit: string}
 * @phpstan-type ExpenseCategoryFigures array{id: int|null, name: string, expense_count: int, amount: string, share_percent: string}
 */
class NetProfitReportService
{
    private const NO_CATEGORY_NAME = 'Tanpa kategori';

    public function __construct(private readonly SalesReportService $salesReport) {}

    /**
     * The totals, the days that had a sale or an expense, and the expenses per category, the biggest first.
     *
     * @return array{totals: NetProfitTotals, days: list<NetProfitDay>, categories: list<ExpenseCategoryFigures>}
     */
    public function report(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = collect($this->salesReport->dailyFigures($from, $to))
            ->map(fn (array $day): array => [
                'date' => $day['date'],
                'net_sales' => $day['net_total'],
                'gross_profit' => $day['gross_profit'],
                'expenses_total' => $day['expenses_total'],
                'net_profit' => $day['net_profit'],
            ])
            ->filter(fn (array $day): bool => $day['net_sales'] !== '0.00' || $day['gross_profit'] !== '0.00' || $day['expenses_total'] !== '0.00')
            ->values();

        $categories = $this->categories($from, $to);

        return [
            'totals' => $this->totals($days->all(), (int) collect($categories)->sum('expense_count')),
            'days' => $days->all(),
            'categories' => $categories,
        ];
    }

    /**
     * @param  list<NetProfitDay>  $days
     * @return NetProfitTotals
     */
    private function totals(array $days, int $expenseCount): array
    {
        $sum = fn (string $field): BigDecimal => collect($days)->reduce(fn (BigDecimal $total, array $day): BigDecimal => $total->plus($day[$field]), BigDecimal::zero());

        $netSales = $sum('net_sales');
        $netProfit = $sum('net_profit');

        return [
            'net_sales' => $this->money($netSales),
            'gross_profit' => $this->money($sum('gross_profit')),
            'expenses_total' => $this->money($sum('expenses_total')),
            'net_profit' => $this->money($netProfit),
            'net_margin_percent' => $netSales->isPositive() ? (string) $netProfit->multipliedBy(100)->dividedBy($netSales, 1, RoundingMode::HalfUp) : '0.0',
            'expense_count' => $expenseCount,
        ];
    }

    /**
     * @return list<ExpenseCategoryFigures>
     */
    private function categories(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->recordedExpenses($from, $to)->toBase()
            ->groupBy('expense_category_id')
            ->selectRaw('expense_category_id, count(*) as expense_count, sum(amount) as amount')
            ->orderByRaw('sum(amount) desc')
            ->get();

        $names = ExpenseCategory::query()->pluck('name', 'id');
        $total = $rows->reduce(fn (BigDecimal $sum, object $row): BigDecimal => $sum->plus((string) $row->amount), BigDecimal::zero());

        return $rows->map(fn (object $row): array => [
            'id' => $row->expense_category_id === null ? null : (int) $row->expense_category_id,
            'name' => $names[$row->expense_category_id] ?? self::NO_CATEGORY_NAME,
            'expense_count' => (int) $row->expense_count,
            'amount' => $this->money($row->amount),
            'share_percent' => $total->isPositive() ? (string) BigDecimal::of((string) $row->amount)->multipliedBy(100)->dividedBy($total, 1, RoundingMode::HalfUp) : '0.0',
        ])->all();
    }

    /**
     * @return Builder<Expense>
     */
    private function recordedExpenses(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Expense::query()
            ->where('status', ExpenseStatus::Recorded)
            ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()]);
    }

    private function money(BigDecimal|string|int|float|null $amount): string
    {
        return (string) BigDecimal::of((string) ($amount ?? 0))->toScale(2, RoundingMode::HalfUp);
    }
}
