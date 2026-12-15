<?php

namespace App\Services;

use App\Enums\ExpenseSource;
use App\Enums\ExpenseStatus;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

/**
 * What the store spent on running costs in a period (by the business day written on the expense): in all, per category, per
 * day and the biggest single expenses. An expense that was voided is no cost, so it is left out of every figure and only counted
 * apart, to show what was cancelled. Both the expenses taken from the cash drawer and those paid from elsewhere count, and the
 * categories say how much of each came from where. Money is returned as decimal strings. Must run while the store's tenancy is
 * initialized.
 *
 * @phpstan-type ExpenseReportTotals array{expense_count: int, total: string, drawer_total: string, other_total: string, average: string, voided_count: int, voided_total: string}
 * @phpstan-type ExpenseReportCategory array{id: int|null, name: string, expense_count: int, amount: string, drawer_amount: string, other_amount: string, share_percent: string}
 * @phpstan-type ExpenseReportDay array{date: string, expense_count: int, amount: string}
 * @phpstan-type ExpenseReportLine array{id: int, number: string, business_date: string, category_name: string, source_label: string, paid_to: string|null, description: string, amount: string}
 */
class ExpenseReportService
{
    private const NO_CATEGORY_NAME = 'Tanpa kategori';

    /** How many single expenses the list of the biggest holds. */
    public const LARGEST_LIMIT = 10;

    /**
     * The totals, the categories (the biggest first) and the days that had an expense (the oldest first).
     *
     * @return array{totals: ExpenseReportTotals, categories: list<ExpenseReportCategory>, days: list<ExpenseReportDay>}
     */
    public function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $categories = $this->categories($from, $to);

        return [
            'totals' => $this->totals($from, $to, $categories),
            'categories' => $categories,
            'days' => $this->days($from, $to),
        ];
    }

    /**
     * The biggest single expenses of the period, the biggest first.
     *
     * @return list<ExpenseReportLine>
     */
    public function largest(CarbonImmutable $from, CarbonImmutable $to, int $limit = self::LARGEST_LIMIT): array
    {
        $categoryNames = $this->categoryNames();

        return $this->recorded($from, $to)
            ->orderByDesc('amount')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (Expense $expense): array => $this->line($expense, $categoryNames))
            ->all();
    }

    /**
     * Every recorded expense of the period, the oldest first, read one at a time so a year of them is never held at once (the
     * rows of the spreadsheet). A cursor does not eager load, so the category names come from one list read beforehand.
     *
     * @return LazyCollection<int, ExpenseReportLine>
     */
    public function lines(CarbonImmutable $from, CarbonImmutable $to): LazyCollection
    {
        $categoryNames = $this->categoryNames();

        return $this->recorded($from, $to)
            ->orderBy('business_date')
            ->orderBy('id')
            ->cursor()
            ->map(fn (Expense $expense): array => $this->line($expense, $categoryNames));
    }

    /**
     * @return Collection<int, string>
     */
    private function categoryNames(): Collection
    {
        return ExpenseCategory::query()->pluck('name', 'id');
    }

    /**
     * @param  Collection<int, string>  $categoryNames
     * @return ExpenseReportLine
     */
    private function line(Expense $expense, Collection $categoryNames): array
    {
        return [
            'id' => $expense->id,
            'number' => $expense->number,
            'business_date' => $expense->business_date->toDateString(),
            'category_name' => $categoryNames[$expense->expense_category_id] ?? self::NO_CATEGORY_NAME,
            'source_label' => $expense->source->label(),
            'paid_to' => $expense->paid_to,
            'description' => $expense->description,
            'amount' => $this->money($expense->amount),
        ];
    }

    /**
     * @param  list<ExpenseReportCategory>  $categories
     * @return ExpenseReportTotals
     */
    private function totals(CarbonImmutable $from, CarbonImmutable $to, array $categories): array
    {
        $sum = fn (string $field): BigDecimal => collect($categories)->reduce(fn (BigDecimal $total, array $category): BigDecimal => $total->plus($category[$field]), BigDecimal::zero());
        $total = $sum('amount');
        $count = (int) collect($categories)->sum('expense_count');
        $voided = $this->expenses($from, $to)->where('status', ExpenseStatus::Voided)->toBase()->selectRaw('count(*) as voided_count, coalesce(sum(amount), 0) as voided_total')->first();

        return [
            'expense_count' => $count,
            'total' => $this->money($total),
            'drawer_total' => $this->money($sum('drawer_amount')),
            'other_total' => $this->money($sum('other_amount')),
            'average' => $count === 0 ? $this->money(0) : $this->money($total->dividedBy($count, 2, RoundingMode::HalfUp)),
            'voided_count' => (int) $voided->voided_count,
            'voided_total' => $this->money($voided->voided_total),
        ];
    }

    /**
     * @return list<ExpenseReportCategory>
     */
    private function categories(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = $this->recorded($from, $to)->toBase()
            ->groupBy('expense_category_id')
            ->selectRaw('expense_category_id, count(*) as expense_count, sum(amount) as amount, sum(case when source = ? then amount else 0 end) as drawer_amount', [ExpenseSource::Drawer->value])
            ->orderByRaw('sum(amount) desc')
            ->get();

        $names = $this->categoryNames();
        $total = $rows->reduce(fn (BigDecimal $sum, object $row): BigDecimal => $sum->plus((string) $row->amount), BigDecimal::zero());

        return $rows->map(fn (object $row): array => [
            'id' => $row->expense_category_id === null ? null : (int) $row->expense_category_id,
            'name' => $names[$row->expense_category_id] ?? self::NO_CATEGORY_NAME,
            'expense_count' => (int) $row->expense_count,
            'amount' => $this->money($row->amount),
            'drawer_amount' => $this->money($row->drawer_amount),
            'other_amount' => $this->money(BigDecimal::of((string) $row->amount)->minus((string) $row->drawer_amount)),
            'share_percent' => $total->isPositive() ? (string) BigDecimal::of((string) $row->amount)->multipliedBy(100)->dividedBy($total, 1, RoundingMode::HalfUp) : '0.0',
        ])->all();
    }

    /**
     * @return list<ExpenseReportDay>
     */
    private function days(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->recorded($from, $to)->toBase()
            ->groupBy('business_date')
            ->selectRaw('business_date as day, count(*) as expense_count, sum(amount) as amount')
            ->orderBy('business_date')
            ->get()
            ->map(fn (object $row): array => ['date' => (string) $row->day, 'expense_count' => (int) $row->expense_count, 'amount' => $this->money($row->amount)])
            ->all();
    }

    /**
     * @return Builder<Expense>
     */
    private function recorded(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return $this->expenses($from, $to)->where('status', ExpenseStatus::Recorded);
    }

    /**
     * @return Builder<Expense>
     */
    private function expenses(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Expense::query()->whereBetween('business_date', [$from->toDateString(), $to->toDateString()]);
    }

    private function money(BigDecimal|string|int|float|null $amount): string
    {
        return (string) BigDecimal::of((string) ($amount ?? 0))->toScale(2, RoundingMode::HalfUp);
    }
}
