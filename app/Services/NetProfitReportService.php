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
 * sales report works it out) less what the stock counts found missing (or plus what they found extra) and the expenses
 * recorded in the same period, by business day, in all and per category of expense. An expense that was voided is no cost.
 * Both the expenses taken from the cash drawer and those paid from elsewhere count, since either is money the store spent.
 * The cost of the goods is the estimate the sales report uses (the cost of the FIFO layers they came from), so the net profit
 * is an estimate too. Money is returned as decimal strings. Must run while the store's tenancy is initialized.
 *
 * The totals also lay out how the gross profit comes about, from the receipts to the profit: the sales before returns, the
 * returns, the cost of the goods that stayed sold (what their layers cost, less the cost of what came back) and the dead
 * stock loss. The cost is not stored on its own; it is what is left of the net sales once the profit and the dead stock loss
 * are taken off, so the steps always add up to the profit the sales report shows.
 *
 * @phpstan-type NetProfitTotals array{gross_sales: string, returns_total: string, net_sales: string, cost_of_goods: string, dead_stock_loss: string, gross_profit: string, gross_margin_percent: string, stock_variance_loss: string, expenses_total: string, net_profit: string, net_margin_percent: string, expense_count: int}
 * @phpstan-type NetProfitDay array{date: string, net_sales: string, gross_profit: string, stock_variance_loss: string, expenses_total: string, net_profit: string}
 * @phpstan-type ExpenseCategoryFigures array{id: int|null, name: string, expense_count: int, amount: string, share_percent: string}
 */
class NetProfitReportService
{
    private const NO_CATEGORY_NAME = 'Tanpa kategori';

    /** How many products each of the lists of what made the most profit and what lost the most holds. */
    private const PRODUCT_LIST_LIMIT = 5;

    public function __construct(private readonly SalesReportService $salesReport) {}

    /**
     * The totals, the days that had a sale, an expense or a stock variance, the expenses per category, the biggest first, and how many sold
     * products have no purchase price (their profit is their whole sales, which the page warns about).
     *
     * @return array{totals: NetProfitTotals, days: list<NetProfitDay>, categories: list<ExpenseCategoryFigures>, products_without_cost: int}
     */
    public function report(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $figures = $this->salesReport->dailyFigures($from, $to);

        $days = collect($figures)
            ->map(fn (array $day): array => [
                'date' => $day['date'],
                'net_sales' => $day['net_total'],
                'gross_profit' => $day['gross_profit'],
                'stock_variance_loss' => $day['stock_variance_loss'],
                'expenses_total' => $day['expenses_total'],
                'net_profit' => $day['net_profit'],
            ])
            ->filter(fn (array $day): bool => $day['net_sales'] !== '0.00' || $day['gross_profit'] !== '0.00' || $day['stock_variance_loss'] !== '0.00' || $day['expenses_total'] !== '0.00')
            ->values();

        $categories = $this->categories($from, $to);

        return [
            'totals' => $this->totals($figures, (int) collect($categories)->sum('expense_count')),
            'days' => $days->all(),
            'categories' => $categories,
            'products_without_cost' => $this->salesReport->productsWithoutCostCount($from, $to),
        ];
    }

    /**
     * How the net sales, the gross profit, the expenses and the net profit moved against the period before this one, in
     * percent of what they were (`null` when they were nothing, so there is nothing to move from). The period before is the one
     * the sales report sets the summary against, see {@see SalesReportService::comparison()}.
     *
     * @return array{from: string, to: string, change_percent: array{net_sales: string|null, gross_profit: string|null, expenses_total: string|null, net_profit: string|null}}
     */
    public function comparison(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $comparison = $this->salesReport->comparison($from, $to);

        return [
            'from' => $comparison['from'],
            'to' => $comparison['to'],
            'change_percent' => [
                'net_sales' => $comparison['change_percent']['net_total'],
                'gross_profit' => $comparison['change_percent']['gross_profit'],
                'expenses_total' => $comparison['change_percent']['expenses_total'],
                'net_profit' => $comparison['change_percent']['net_profit'],
            ],
        ];
    }

    /**
     * The products that made the most profit and the ones that lost the most, to see what the gross profit is made of.
     *
     * @return array{best: list<array<string, mixed>>, worst: list<array<string, mixed>>}
     */
    public function products(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->salesReport->profitExtremes($from, $to, self::PRODUCT_LIST_LIMIT);
    }

    /**
     * @param  list<array<string, mixed>>  $figures  Every day of the period, as the sales report works them out.
     * @return NetProfitTotals
     */
    private function totals(array $figures, int $expenseCount): array
    {
        $sum = fn (string $field): BigDecimal => collect($figures)->reduce(fn (BigDecimal $total, array $day): BigDecimal => $total->plus($day[$field]), BigDecimal::zero());

        $netSales = $sum('net_total');
        $deadStockLoss = $sum('dead_stock_loss');
        $grossProfit = $sum('gross_profit');
        $netProfit = $sum('net_profit');

        return [
            'gross_sales' => $this->money($sum('gross_total')),
            'returns_total' => $this->money($sum('returns_total')),
            'net_sales' => $this->money($netSales),
            'cost_of_goods' => $this->money($netSales->minus($deadStockLoss)->minus($grossProfit)),
            'dead_stock_loss' => $this->money($deadStockLoss),
            'gross_profit' => $this->money($grossProfit),
            'gross_margin_percent' => $this->percentOf($grossProfit, $netSales),
            'stock_variance_loss' => $this->money($sum('stock_variance_loss')),
            'expenses_total' => $this->money($sum('expenses_total')),
            'net_profit' => $this->money($netProfit),
            'net_margin_percent' => $this->percentOf($netProfit, $netSales),
            'expense_count' => $expenseCount,
        ];
    }

    private function percentOf(BigDecimal $part, BigDecimal $whole): string
    {
        return $whole->isPositive() ? (string) $part->multipliedBy(100)->dividedBy($whole, 1, RoundingMode::HalfUp) : '0.0';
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
