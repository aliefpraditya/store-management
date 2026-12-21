<?php

namespace App\Services;

use App\Enums\DeliveryNoteStatus;
use App\Enums\ExpenseStatus;
use App\Enums\PaymentMethod;
use App\Enums\SaleReturnStatus;
use App\Enums\SalesGrouping;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Enums\StockOpnameReason;
use App\Enums\StockOpnameStatus;
use App\Enums\StockReferenceType;
use App\Enums\WarehouseType;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SaleItemComponent;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\SaleReturnItem;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StockOpnameItem;
use App\Services\Concerns\PaginatesReportRows;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The sales report of a period: what was sold, net of what came back as returns, how it was paid, who sold it, and the
 * estimated gross profit per product. Money is returned as decimal strings. Must run while the store's tenancy is
 * initialized.
 *
 * Every figure belongs to a business day, the same one the day closing books it on: a sale and a return to the business
 * day of the shift they were made in (a shift that runs past midnight keeps its opening day), and a void to the business
 * day of the shift of the one who voided it, or to the day it was done when that person has no shift. A voided receipt is
 * left out of the sales of the day it was made and shown in the voids of the day it was voided, never twice and never in
 * neither. The cost of an item is
 * what the FIFO layers it came from cost when it was sold, so profit is an estimate where a layer's cost is: an item
 * without any cost has none, which is told. Returned goods wait in the returns warehouse until they are inspected, so
 * a return takes back the whole profit of what came back. What is found unsellable afterwards and sent to dead stock is
 * a loss of its cost, taken off the profit on the day the opname is posted (`dead_stock_loss`, also added to the cost of
 * the product in the product rows). Goods sent to a DG product are not counted then: they are sold later under their own
 * product at its price, and a price under the cost shows as a lower profit when it is sold, so counting it here would
 * count it twice. What a stock count found missing or extra is not part of the gross profit but comes off the net profit
 * (`stock_variance_loss`, see {@see self::stockVarianceLossByDay()}), like an expense. What the receipt rounding added to a receipt (`sales.rounding_amount`) is profit of its day: it is part of the
 * gross sales, but of no product, so the per-product rows do not show it. Voided receipts are left out of the sales and the methods. A COD sale counts when it is made, whether or not the
 * goods have been delivered.
 *
 * The figures of the methods are of the sales, before returns: returns are not tied to the method the sale was paid by.
 * The report has no figures per cashier: what sells says more about the goods than about who rang them up.
 *
 * @phpstan-type ReportTotals array{gross_total: string, returns_total: string, net_total: string, receipt_count: int, dead_stock_loss: string, gross_profit: string, stock_variance_loss: string, expenses_total: string, net_profit: string, voids_count: int, voids_total: string, margin_percent: string, net_margin_percent: string}
 * @phpstan-type ReportDay array{date: string, gross_total: string, returns_total: string, net_total: string, receipt_count: int, dead_stock_loss: string, gross_profit: string, stock_variance_loss: string, expenses_total: string, net_profit: string, voids_count: int, voids_total: string}
 * @phpstan-type ReportProduct array{product_id: int, name: string, unit: string, quantity: string, returned_quantity: string, returned_revenue: string, returned_cost: string, revenue: string, cost: string, profit: string, margin_percent: string, abc_class: string, profit_share_percent: string}
 * @phpstan-type SalesReport array{from: string, to: string, totals: ReportTotals, days: list<ReportDay>, methods: list<array{method: string, label: string, amount: string}>, products: list<ReportProduct>, product_count: int, product_limit: int, products_without_cost: int}
 * @phpstan-type ReportPeriod array{from: CarbonImmutable, to: CarbonImmutable, is_cut_back: bool}
 */
class SalesReportService
{
    use PaginatesReportRows;

    /** The most days of one report, so a mistyped date cannot ask for years of rows. */
    public const MAX_DAYS = 366;

    private const PRODUCT_LIMIT = 30;

    /** How long the lists of returns are, since they are for what stands out. */
    private const RETURN_LIST_LIMIT = 5;

    /** How many rows a table of the screen may show per page, the first being the one it starts with. */
    public const PER_PAGE_OPTIONS = [7, 15, 30];

    /** How many products the summary tab ranks, and how many categories or brands it shows before folding the rest into one. */
    public const SUMMARY_TOP_PRODUCTS = 7;

    public const SUMMARY_TOP_GROUPS = 5;

    /** The page sizes of the table per category or brand, which is a shorter list. */
    public const GROUP_PER_PAGE_OPTIONS = [5, 10];

    /** What the table per category or brand can be ordered by, the first being the order it starts in. */
    public const GROUP_SORTS = ['revenue', 'profit', 'margin', 'name', 'products', 'share'];

    /**
     * Where the classes of the ABC analysis end, as the share of the period's profit the products reach when added up from the best:
     * the products that make the first 80% are A, the next 15% are B and the rest are C.
     */
    private const ABC_CLASS_A_PERCENT = 80;

    private const ABC_CLASS_B_PERCENT = 95;

    /** The classes of the ABC analysis, best first. */
    public const ABC_CLASSES = ['A', 'B', 'C'];

    /** What the table of products can be ordered by, the first being the order it starts in. */
    public const PRODUCT_SORTS = ['profit', 'name', 'quantity', 'revenue', 'cost', 'margin'];

    /** The column of a row an order name stands for, where it is not the name itself. */
    private const SORT_FIELDS = ['margin' => 'margin_percent', 'share' => 'share_percent', 'products' => 'product_count'];

    /**
     * What {@see self::days()} worked out, by period: the summary and the comparison of one request read the same days, and
     * so on for {@see self::productRows()}. A service lives for one request, so nothing here outlasts a change of the data.
     *
     * @var array<string, list<ReportDay>>
     */
    private array $daysByPeriod = [];

    /** @var array<string, Collection<int, ReportProduct>> */
    private array $productRowsByPeriod = [];

    /**
     * The period asked for, made one the report can give. A period needs both its days: with either missing the report
     * is of the whole of this month (its first to its last day, so the chart shows the month filling up). A start after
     * the end is swapped, and a period longer than {@see self::MAX_DAYS} (a year) is cut back from its start
     * (`is_cut_back` says so, for the page to tell).
     *
     * @return ReportPeriod
     */
    public function period(?CarbonImmutable $from, ?CarbonImmutable $to): array
    {
        if ($from === null || $to === null) {
            return ['from' => CarbonImmutable::today()->startOfMonth(), 'to' => CarbonImmutable::today()->endOfMonth()->startOfDay(), 'is_cut_back' => false];
        }

        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }

        $earliest = $to->subDays(self::MAX_DAYS - 1);

        return ['from' => $from->lessThan($earliest) ? $earliest : $from, 'to' => $to, 'is_cut_back' => $from->lessThan($earliest)];
    }

    /**
     * The whole report in one piece, for the print sheet: the top {@see self::PRODUCT_LIMIT} products only, so a sheet
     * stays a few pages. The screen asks for the same figures in parts ({@see self::summary()},
     * {@see self::comparison()}, {@see self::payments()}, {@see self::productsPage()}, {@see self::groupsPage()}) so
     * each can load on its own.
     *
     * @return SalesReport
     */
    public function report(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $productRows = $this->productRows($from, $to);

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            ...$this->summary($from, $to),
            ...$this->payments($from, $to),
            'products' => $productRows->take(self::PRODUCT_LIMIT)->values()->all(),
            'product_count' => $productRows->count(),
            'product_limit' => self::PRODUCT_LIMIT,
        ];
    }

    /**
     * The totals, the figures per day, what a typical receipt is (see {@see self::receiptMedians()}), and how many
     * sold products have no purchase price (their profit equals their sales, which the page warns about next to the
     * profit).
     *
     * @return array{totals: ReportTotals, days: list<ReportDay>, receipts: array{median_total: string, median_lines: string, average_total: string}, products_without_cost: int}
     */
    public function summary(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $days = $this->days($from, $to);
        $totals = $this->totals($days);

        return [
            'totals' => $totals,
            'days' => $days,
            'receipts' => [...$this->receiptMedians($from, $to), 'average_total' => $this->averageReceiptTotal($totals)],
            'products_without_cost' => $this->productsWithoutCostCount($from, $to),
        ];
    }

    /**
     * The mean receipt, shown beside the median: the sales divided by the receipts, so the gap between the two says how
     * much a few big receipts weigh in the sales.
     *
     * @param  ReportTotals  $totals
     */
    private function averageReceiptTotal(array $totals): string
    {
        if ($totals['receipt_count'] === 0) {
            return $this->money(0);
        }

        return $this->money(BigDecimal::of($totals['gross_total'])->dividedBy($totals['receipt_count'], 2, RoundingMode::HalfUp));
    }

    /**
     * What a typical receipt of the period is: the median of its total and of how many different products it carries.
     * The median and not the mean, because a few big receipts (a contractor buying by the dozen) would pull a mean far
     * from what most customers buy. With an even number of receipts it is the mean of the two in the middle.
     *
     * @return array{median_total: string, median_lines: string}
     */
    private function receiptMedians(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $totals = $this->salesQuery($from, $to)->toBase()->selectRaw('total as median_input');
        $lines = $this->soldItemsQuery($from, $to)->toBase()->groupBy('sale_items.sale_id')->selectRaw('count(*) as median_input');

        return [
            'median_total' => $this->money($this->median($totals)),
            'median_lines' => (string) BigDecimal::of((string) ($this->median($lines) ?? 0))->toScale(1, RoundingMode::HalfUp),
        ];
    }

    /**
     * The median of the `median_input` column of a query, worked out by the database: MySQL has no median, so the rows
     * are ranked and the one in the middle (the two, when the count is even) is averaged.
     *
     * @param  QueryBuilder  $values  Selects one column, aliased `median_input`, a row per value.
     */
    private function median(QueryBuilder $values): ?string
    {
        $connection = $values->getConnection();

        $ranked = $connection->query()
            ->fromSub($values, 'median_values')
            ->selectRaw('median_input, row_number() over (order by median_input) as row_rank, count(*) over () as row_count');

        $median = $connection->query()
            ->fromSub($ranked, 'median_ranked')
            ->whereRaw('row_rank in (floor((row_count + 1) / 2), floor((row_count + 2) / 2))')
            ->avg('median_input');

        return $median === null ? null : (string) $median;
    }

    /**
     * @return array{methods: list<array{method: string, label: string, amount: string}>}
     */
    public function payments(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return ['methods' => $this->methods($from, $to)];
    }

    /**
     * The period before this one, as long as the days of this one that have come (a month that is half over is set
     * against the half-month before it, not a whole one), and how the net sales, the receipts and the profit moved
     * against it, in percent of what they were (`null` when they were nothing, so there is nothing to move from).
     *
     * @return array{from: string, to: string, totals: ReportTotals, change_percent: array{net_total: string|null, receipt_count: string|null, gross_profit: string|null, expenses_total: string|null, net_profit: string|null}}
     */
    public function comparison(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $previousFrom = $from->subDays($this->elapsedDays($from, $to));
        $previousTo = $from->subDay();
        $current = $this->totals($this->days($from, $to));
        $previous = $this->totals($this->days($previousFrom, $previousTo));

        return [
            'from' => $previousFrom->toDateString(),
            'to' => $previousTo->toDateString(),
            'totals' => $previous,
            'change_percent' => [
                'net_total' => $this->changePercent($current['net_total'], $previous['net_total']),
                'receipt_count' => $this->changePercent($current['receipt_count'], $previous['receipt_count']),
                'gross_profit' => $this->changePercent($current['gross_profit'], $previous['gross_profit']),
                'expenses_total' => $this->changePercent($current['expenses_total'], $previous['expenses_total']),
                'net_profit' => $this->changePercent($current['net_profit'], $previous['net_profit']),
            ],
        ];
    }

    /**
     * One page of the profit per product, in the order asked for (see {@see self::PRODUCT_SORTS}: the profit, biggest first,
     * to begin with). A page past the last one gives the last. `$sort` is one of {@see self::PRODUCT_SORTS}, `$direction`
     * `asc` or `desc`.
     *
     * With `$abcClass` only the products of that class of the ABC analysis (see {@see self::withAbcClass()}) are listed; the
     * classes are worked out from all the products first, so a product keeps its class whichever list it is in. `abc` says
     * what each class comes to: how many products and which share of the profit.
     *
     * @return array{data: list<ReportProduct>, current_page: int, last_page: int, per_page: int, from: int|null, to: int|null, total: int, sort: string, direction: string, abc_class: string|null, abc: list<array{class: string, products_count: int, profit_share_percent: string}>}
     */
    public function productsPage(CarbonImmutable $from, CarbonImmutable $to, string $sort, string $direction, int $page, int $perPage, ?string $abcClass = null): array
    {
        $productRows = $this->productRows($from, $to);
        $listed = $abcClass === null ? $productRows : $productRows->where('abc_class', $abcClass);

        return [...$this->paginateCollection($this->inOrder($listed, $sort, $direction), $page, $perPage), 'sort' => $sort, 'direction' => $direction, 'abc_class' => $abcClass, 'abc' => $this->abcFigures($productRows)];
    }

    /**
     * What each ABC class comes to: its products and its share of the period's profit (of the products that made a profit;
     * the products that lost money are in C and take their loss off its share).
     *
     * @param  Collection<int, ReportProduct>  $productRows
     * @return list<array{class: string, products_count: int, profit_share_percent: string}>
     */
    private function abcFigures(Collection $productRows): array
    {
        $profitBase = $this->profitBase($productRows);

        return array_map(function (string $class) use ($productRows, $profitBase): array {
            $rows = $productRows->where('abc_class', $class);
            $profit = $rows->reduce(fn (BigDecimal $total, array $row): BigDecimal => $total->plus($row['profit']), BigDecimal::zero());

            return [
                'class' => $class,
                'products_count' => $rows->count(),
                'profit_share_percent' => $profitBase->isPositive() ? (string) $profit->multipliedBy(100)->dividedBy($profitBase, 1, RoundingMode::HalfUp) : '0.0',
            ];
        }, self::ABC_CLASSES);
    }

    /**
     * The profit of the products that made one, which the shares of the ABC analysis are shares of.
     *
     * @param  Collection<int, ReportProduct>  $productRows
     */
    private function profitBase(Collection $productRows): BigDecimal
    {
        return $productRows->reduce(fn (BigDecimal $total, array $row): BigDecimal => (float) $row['profit'] > 0 ? $total->plus($row['profit']) : $total, BigDecimal::zero());
    }

    /**
     * The products that made the most profit and the ones that lost the most, after returns, for the net profit tab to show
     * what pulls the profit up and down. A product that made no profit is not "best" and one that made no loss is not
     * "worst", so either list may be shorter than `$limit` or empty. The worst come first with the biggest loss.
     *
     * @return array{best: list<array{product_id: int, name: string, unit: string, quantity: string, returned_quantity: string, returned_revenue: string, returned_cost: string, revenue: string, cost: string, profit: string, margin_percent: string}>, worst: list<array{product_id: int, name: string, unit: string, quantity: string, returned_quantity: string, returned_revenue: string, returned_cost: string, revenue: string, cost: string, profit: string, margin_percent: string}>}
     */
    public function profitExtremes(CarbonImmutable $from, CarbonImmutable $to, int $limit): array
    {
        $productRows = $this->productRows($from, $to);
        $shown = fn (Collection $rows): array => $rows->take($limit)->map(fn (array $row): array => Arr::only($row, ['product_id', 'name', 'unit', 'quantity', 'returned_quantity', 'returned_revenue', 'returned_cost', 'revenue', 'cost', 'profit', 'margin_percent']))->values()->all();

        return [
            'best' => $shown($productRows->filter(fn (array $row): bool => (float) $row['profit'] > 0)),
            'worst' => $shown($productRows->filter(fn (array $row): bool => (float) $row['profit'] < 0)->reverse()),
        ];
    }

    /**
     * Rows ordered by one of their columns, either way. The figures are compared as numbers and the names without regard to
     * case; rows that tie keep a stable order by name, so a page does not shuffle between requests.
     *
     * @template TRow of array<string, mixed>
     *
     * @param  Collection<int|string, TRow>  $rows
     * @return Collection<int, TRow>
     */
    private function inOrder(Collection $rows, string $sort, string $direction): Collection
    {
        $field = self::SORT_FIELDS[$sort] ?? $sort;
        $sortValue = fn (array $row): float|string => $field === 'name' ? mb_strtolower($row['name']) : (float) $row[$field];

        return $rows->sort(function (array $first, array $second) use ($sortValue, $direction): int {
            $order = $sortValue($first) <=> $sortValue($second);

            return ($direction === 'desc' ? -$order : $order) ?: mb_strtolower($first['name']) <=> mb_strtolower($second['name']);
        })->values();
    }

    /**
     * One page of the sales per category or per brand, from the same figures as the products (after returns, with the
     * dead stock loss), so the groups add up to the products. Products without a category or brand are one group of
     * their own. `$sort` is one of {@see self::GROUP_SORTS}, `$direction` `asc` or `desc`. `revenue_total` is the
     * revenue of every group, not only of the page, for a chart that folds the groups off the page into one.
     *
     * @return array{data: list<array{id: int|null, name: string, product_count: int, revenue: string, cost: string, profit: string, margin_percent: string, share_percent: string}>, current_page: int, last_page: int, per_page: int, from: int|null, to: int|null, total: int, grouping: string, sort: string, direction: string, revenue_total: string}
     */
    public function groupsPage(CarbonImmutable $from, CarbonImmutable $to, SalesGrouping $grouping, string $sort, string $direction, int $page, int $perPage): array
    {
        $productRows = $this->productRows($from, $to);
        $groupOfProduct = Product::query()->withTrashed()->whereIn('id', $productRows->pluck('product_id'))->pluck($grouping->productColumn(), 'id');
        $names = match ($grouping) {
            SalesGrouping::Category => Category::query()->pluck('name', 'id'),
            SalesGrouping::Brand => Brand::query()->pluck('name', 'id'),
        };
        $totalRevenue = $productRows->reduce(fn (BigDecimal $total, array $row): BigDecimal => $total->plus($row['revenue']), BigDecimal::zero());

        $groups = $productRows
            ->groupBy(fn (array $row): int|string => $groupOfProduct[$row['product_id']] ?? '')
            ->map(function (Collection $rows, int|string $groupId) use ($names, $grouping, $totalRevenue): array {
                $revenue = $rows->reduce(fn (BigDecimal $total, array $row): BigDecimal => $total->plus($row['revenue']), BigDecimal::zero());
                $cost = $rows->reduce(fn (BigDecimal $total, array $row): BigDecimal => $total->plus($row['cost']), BigDecimal::zero());
                $profit = $revenue->minus($cost);

                return [
                    'id' => $groupId === '' ? null : (int) $groupId,
                    'name' => $groupId === '' ? $grouping->emptyLabel() : ($names[$groupId] ?? $grouping->emptyLabel()),
                    'product_count' => $rows->count(),
                    'revenue' => $this->money($revenue),
                    'cost' => $this->money($cost),
                    'profit' => $this->money($profit),
                    'margin_percent' => $revenue->isPositive() ? (string) $profit->multipliedBy(100)->dividedBy($revenue, 1, RoundingMode::HalfUp) : '0.0',
                    'share_percent' => $totalRevenue->isPositive() ? (string) $revenue->multipliedBy(100)->dividedBy($totalRevenue, 1, RoundingMode::HalfUp) : '0.0',
                ];
            });

        return [...$this->paginateCollection($this->inOrder($groups, $sort, $direction), $page, $perPage), 'grouping' => $grouping->value, 'sort' => $sort, 'direction' => $direction, 'revenue_total' => $this->money($totalRevenue)];
    }

    /**
     * The profit per colour of tinted paint, best first. A colour is its code, so "1234" typed twice is one row; the cost is
     * split into the base and the colorants mixed in, since a colour with an expensive colorant is where the margin goes
     * thin. A tinted paint is never returned or voided, so these figures need no correction for returns. Colours without a
     * sale in the period are not listed.
     *
     * @return list<array{color_code: string, name: string, can_count: int, revenue: string, base_cost: string, colorant_cost: string, cost: string, profit: string, margin_percent: string}>
     */
    public function colorRows(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $sold = $this->soldItemsQuery($from, $to)
            ->whereNotNull('sale_items.color_code')
            ->groupBy('sale_items.color_code')
            ->selectRaw('sale_items.color_code as color_code, max(sale_items.color_name) as color_name, sum(sale_items.quantity) as can_count, sum(sale_items.subtotal) as revenue, sum(sale_items.cost_total) as cost')
            ->get();

        $colorantCosts = SaleItemComponent::query()
            ->join('sale_items', 'sale_items.id', '=', 'sale_item_components.sale_item_id')
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', SaleStatus::Completed)
            ->whereBetween('sales.business_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('sale_items.color_code')
            ->selectRaw('sale_items.color_code as color_code, sum(sale_item_components.cost_total) as cost')
            ->pluck('cost', 'color_code');

        return $sold->map(function ($row) use ($colorantCosts): array {
            $revenue = BigDecimal::of((string) $row->revenue);
            $cost = BigDecimal::of((string) $row->cost);
            $colorantCost = BigDecimal::of((string) ($colorantCosts[$row->color_code] ?? 0));
            $profit = $revenue->minus($cost);

            return [
                'color_code' => $row->color_code,
                'name' => $row->color_name,
                'can_count' => (int) $row->can_count,
                'revenue' => $this->money($revenue),
                'base_cost' => $this->money($cost->minus($colorantCost)),
                'colorant_cost' => $this->money($colorantCost),
                'cost' => $this->money($cost),
                'profit' => $this->money($profit),
                'margin_percent' => $revenue->isZero() ? '0.0' : (string) $profit->multipliedBy(100)->dividedBy($revenue, 1, RoundingMode::HalfUp),
            ];
        })->sortByDesc(fn (array $row): float => (float) $row['profit'])->values()->all();
    }

    /**
     * What comes back in returns, for the page to show what stands out: what became of the goods ({@see
     * self::returnOutcomes()}) and the products returned most often. It stops at the goods and leaves out who handled the
     * returns, and the reasons given, which are typed freely and too wide to say anything: what comes back says more
     * about what was sold than about who sold it. On the same business days as the rest of the report, the products
     * list being the top few, since it is there to catch the eye.
     *
     * @return array{returned: array{products_count: int, cost_total: string}, outcomes: list<array{outcome: string, label: string, products_count: int, cost_total: string, share_percent: string}>, waiting: array{products_count: int, cost_total: string}, products: list<array{product_id: int, name: string, unit: string, returns_count: int, quantity: string, total: string, rate_percent: string|null}>}
     */
    public function returnDetails(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return [
            ...$this->returnOutcomes($from, $to),
            'products' => $this->mostReturnedProducts($from, $to),
        ];
    }

    /**
     * What became of the goods that came back. `returned` is what came back in the period. `outcomes` is what the
     * inspections of the returns warehouse posted in the period decided for every unit they counted (put back on the
     * shelf at full price, sent on as damaged goods to be sold cheaper, or written off as dead stock), so it can be goods
     * that came back before the period: an inspection is not tied to the returns it checks. `waiting` is what is in the
     * returns warehouse now, not yet inspected, whatever the period. Everything is valued at cost, since the units of
     * different products cannot be added up; the share is of the cost of what was decided.
     *
     * @return array{returned: array{products_count: int, cost_total: string}, outcomes: list<array{outcome: string, label: string, products_count: int, cost_total: string, share_percent: string}>, waiting: array{products_count: int, cost_total: string}}
     */
    private function returnOutcomes(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $returned = $this->returnedItemsQuery($from, $to)
            ->selectRaw('count(distinct sale_return_items.product_id) as products, coalesce(sum(sale_return_items.cost_total), 0) as cost')
            ->first();

        $decided = StockOpnameItem::query()
            ->join('stock_opnames', 'stock_opnames.id', '=', 'stock_opname_items.stock_opname_id')
            ->where('stock_opnames.status', StockOpnameStatus::Posted)
            ->where('stock_opnames.reason_code', StockOpnameReason::ReturnsCheck)
            ->whereBetween('stock_opnames.posted_at', [$from->startOfDay(), $to->endOfDay()])
            ->selectRaw(collect(['full_price' => 'full_price_quantity', 'damaged_goods' => 'damaged_goods_quantity', 'dead_stock' => 'dead_stock_quantity'])
                ->map(fn (string $column, string $key): string => "count(distinct case when stock_opname_items.{$column} > 0 then stock_opname_items.product_id end) as {$key}_products, coalesce(sum(stock_opname_items.{$column} * stock_opname_items.cost_price_at_posting), 0) as {$key}_cost")
                ->implode(', '))
            ->first();

        $outcomes = collect([
            ['outcome' => 'resellable', 'label' => 'Bisa dijual lagi', 'key' => 'full_price'],
            ['outcome' => 'damaged_goods', 'label' => 'Barang rusak (DG)', 'key' => 'damaged_goods'],
            ['outcome' => 'dead_stock', 'label' => 'Dead stock', 'key' => 'dead_stock'],
        ]);
        $decidedCost = $outcomes->reduce(fn (BigDecimal $total, array $outcome): BigDecimal => $total->plus((string) $decided->{"{$outcome['key']}_cost"}), BigDecimal::zero());

        $waiting = Stock::query()
            ->join('warehouses', 'warehouses.id', '=', 'stocks.warehouse_id')
            ->join('products', 'products.id', '=', 'stocks.product_id')
            ->where('warehouses.type', WarehouseType::Returns)
            ->where('stocks.quantity', '>', 0)
            ->selectRaw('count(distinct stocks.product_id) as products, coalesce(sum(stocks.quantity * products.cost_price), 0) as cost')
            ->first();

        return [
            'returned' => ['products_count' => (int) $returned->products, 'cost_total' => $this->money($returned->cost)],
            'outcomes' => $outcomes->map(function (array $outcome) use ($decided, $decidedCost): array {
                $cost = BigDecimal::of((string) $decided->{"{$outcome['key']}_cost"});

                return [
                    'outcome' => $outcome['outcome'],
                    'label' => $outcome['label'],
                    'products_count' => (int) $decided->{"{$outcome['key']}_products"},
                    'cost_total' => $this->money($cost),
                    'share_percent' => $decidedCost->isPositive() ? (string) $cost->multipliedBy(100)->dividedBy($decidedCost, 1, RoundingMode::HalfUp) : '0.0',
                ];
            })->all(),
            'waiting' => ['products_count' => (int) $waiting->products, 'cost_total' => $this->money($waiting->cost)],
        ];
    }

    /**
     * The products that came back in most returns, with what share of what was sold of them in the period that is
     * (`null` when none of it was sold in the period: it came back from an earlier sale).
     *
     * @return list<array{product_id: int, name: string, unit: string, returns_count: int, quantity: string, total: string, rate_percent: string|null}>
     */
    private function mostReturnedProducts(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $returned = $this->returnedItemsQuery($from, $to)
            ->groupBy('sale_return_items.product_id')
            ->selectRaw('sale_return_items.product_id as product_id, count(distinct sale_return_items.sale_return_id) as returns, sum(sale_return_items.base_quantity) as quantity, sum(sale_return_items.refund_subtotal) as total')
            ->orderByDesc('returns')
            ->orderByDesc('quantity')
            ->orderBy('product_id')
            ->limit(self::RETURN_LIST_LIMIT)
            ->get();

        $productIds = $returned->pluck('product_id');
        $sold = $this->soldItemsQuery($from, $to)
            ->whereIn('sale_items.product_id', $productIds)
            ->groupBy('sale_items.product_id')
            ->selectRaw('sale_items.product_id as product_id, sum(sale_items.base_quantity) as quantity')
            ->pluck('quantity', 'product_id');
        $products = Product::query()->withTrashed()->whereIn('id', $productIds)->get(['id', 'name', 'base_unit_code'])->keyBy('id');

        return $returned->map(function ($row) use ($sold, $products): array {
            $soldQuantity = BigDecimal::of((string) ($sold[$row->product_id] ?? 0));

            return [
                'product_id' => (int) $row->product_id,
                'name' => $products[$row->product_id]->name ?? '(barang dihapus)',
                'unit' => $products[$row->product_id]->base_unit_code ?? '',
                'returns_count' => (int) $row->returns,
                'quantity' => (string) BigDecimal::of((string) $row->quantity)->toScale(3),
                'total' => $this->money($row->total),
                'rate_percent' => $soldQuantity->isPositive() ? (string) BigDecimal::of((string) $row->quantity)->multipliedBy(100)->dividedBy($soldQuantity, 1, RoundingMode::HalfUp) : null,
            ];
        })->all();
    }

    /**
     * How many days of the period have come: all of them, or up to today for a period that runs past it.
     */
    private function elapsedDays(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $today = CarbonImmutable::today();
        $lastDay = $to->greaterThan($today) && $from->lessThanOrEqualTo($today) ? $today : $to;

        return (int) round($from->diffInDays($lastDay)) + 1;
    }

    private function changePercent(string|int $current, string|int $previous): ?string
    {
        $previousAmount = BigDecimal::of((string) $previous);

        if ($previousAmount->isZero()) {
            return null;
        }

        return (string) BigDecimal::of((string) $current)->minus($previousAmount)->multipliedBy(100)->dividedBy($previousAmount->abs(), 1, RoundingMode::HalfUp);
    }

    /**
     * Products sold in the period whose items all carry no cost, so their profit is their whole sales.
     */
    public function productsWithoutCostCount(CarbonImmutable $from, CarbonImmutable $to): int
    {
        $withoutCost = $this->soldItemsQuery($from, $to)->toBase()
            ->groupBy('sale_items.product_id')
            ->havingRaw('sum(sale_items.cost_total) = 0 and sum(sale_items.subtotal) > 0')
            ->selectRaw('sale_items.product_id');

        return $withoutCost->getConnection()->query()->fromSub($withoutCost, 'products_without_cost')->count();
    }

    /**
     * The sales, returns and voids of each day of the period that has any, keyed by day, for the day headings of the receipt
     * list. Profit is left out: the list is about receipts, and the days are worked out the same way as in the summary, so a
     * heading never disagrees with the chart.
     *
     * @return array<string, array{receipt_count: int, gross_total: string, returns_total: string, net_total: string, voids_count: int, voids_total: string}>
     */
    public function dayFigures(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return collect($this->days($from, $to))
            ->filter(fn (array $day): bool => $day['receipt_count'] > 0 || $day['voids_count'] > 0)
            ->mapWithKeys(fn (array $day): array => [$day['date'] => collect($day)->only(['receipt_count', 'gross_total', 'returns_total', 'net_total', 'voids_count', 'voids_total'])->all()])
            ->all();
    }

    /**
     * The totals of the period alone, without the receipt medians or the products that {@see self::summary()} adds: for a
     * report that needs only these figures (the report across the stores).
     *
     * @return ReportTotals
     */
    public function periodTotals(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->totals($this->days($from, $to));
    }

    /**
     * One row per day of the period, days without any sale included: what the summary and the comparison are added up from.
     *
     * @return list<ReportDay>
     */
    public function dailyFigures(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->days($from, $to);
    }

    /**
     * One row per day of the period, days without any sale included.
     *
     * @return list<ReportDay>
     */
    private function days(CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->daysByPeriod[$this->periodKey($from, $to)] ??= $this->workOutDays($from, $to);
    }

    private function periodKey(CarbonImmutable $from, CarbonImmutable $to): string
    {
        return $from->toDateString().'/'.$to->toDateString();
    }

    /**
     * @return list<ReportDay>
     */
    private function workOutDays(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $receiptsByDay = $this->salesQuery($from, $to)
            ->groupBy('business_date')
            ->selectRaw('business_date as day, count(*) as receipts, sum(total) as total, sum(rounding_amount) as rounding')
            ->get()
            ->keyBy(fn ($row): string => (string) $row->day);

        $soldItemsByDay = $this->soldItemsQuery($from, $to)
            ->groupBy('sales.business_date')
            ->selectRaw('sales.business_date as day, sum(sale_items.subtotal) as revenue, sum(sale_items.cost_total) as cost')
            ->get()
            ->keyBy(fn ($row): string => (string) $row->day);

        $returnedItemsByDay = $this->returnedItemsQuery($from, $to)
            ->groupBy('cash_shifts.business_date')
            ->selectRaw('cash_shifts.business_date as day, sum(sale_return_items.refund_subtotal) as revenue, sum(sale_return_items.cost_total) as cost')
            ->get()
            ->keyBy(fn ($row): string => (string) $row->day);

        $creditsByDay = $this->completedReturnsQuery($from, $to)
            ->groupBy('cash_shifts.business_date')
            ->selectRaw('cash_shifts.business_date as day, sum(credit_amount) as credit')
            ->pluck('credit', 'day');

        $voidsByDay = $this->voidedSalesQuery($from, $to)
            ->groupBy('void_business_date')
            ->selectRaw('void_business_date as day, count(*) as voids, sum(total) as total')
            ->get()
            ->keyBy(fn ($row): string => (string) $row->day);

        $deadStockLossByDay = $this->deadStockLossQuery($from, $to)
            ->groupByRaw('date(stock_opnames.posted_at)')
            ->selectRaw('date(stock_opnames.posted_at) as day, sum(stock_opname_items.dead_stock_quantity * stock_opname_items.cost_price_at_posting) as loss')
            ->pluck('loss', 'day');

        $stockVarianceLossByDay = $this->stockVarianceLossByDay($from, $to);

        $expensesByDay = Expense::query()->toBase()
            ->where('status', ExpenseStatus::Recorded->value)
            ->whereBetween('business_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('business_date')
            ->selectRaw('business_date as day, sum(amount) as total')
            ->pluck('total', 'day');

        $days = [];

        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $key = $day->toDateString();
            $receipts = $receiptsByDay->get($key);
            $sold = $soldItemsByDay->get($key);
            $returned = $returnedItemsByDay->get($key);
            $voided = $voidsByDay->get($key);

            $gross = BigDecimal::of((string) ($receipts->total ?? 0));
            $returns = BigDecimal::of((string) ($creditsByDay[$key] ?? 0));
            $deadStockLoss = BigDecimal::of((string) ($deadStockLossByDay[$key] ?? 0));
            $stockVarianceLoss = BigDecimal::of((string) ($stockVarianceLossByDay[$key] ?? 0));
            $expenses = BigDecimal::of((string) ($expensesByDay[$key] ?? 0));
            $profit = BigDecimal::of((string) ($sold->revenue ?? 0))->minus((string) ($sold->cost ?? 0))
                ->plus((string) ($receipts->rounding ?? 0))
                ->minus(BigDecimal::of((string) ($returned->revenue ?? 0))->minus((string) ($returned->cost ?? 0)))
                ->minus($deadStockLoss);

            $days[] = [
                'date' => $key,
                'gross_total' => $this->money($gross),
                'returns_total' => $this->money($returns),
                'net_total' => $this->money($gross->minus($returns)),
                'receipt_count' => (int) ($receipts->receipts ?? 0),
                'dead_stock_loss' => $this->money($deadStockLoss),
                'gross_profit' => $this->money($profit),
                'stock_variance_loss' => $this->money($stockVarianceLoss),
                'expenses_total' => $this->money($expenses),
                'net_profit' => $this->money($profit->minus($stockVarianceLoss)->minus($expenses)),
                'voids_count' => (int) ($voided->voids ?? 0),
                'voids_total' => $this->money($voided->total ?? 0),
            ];
        }

        return $days;
    }

    /**
     * What the stock counts of the period found missing (a loss) or found extra (a gain, so a negative loss), worth what the
     * goods cost by the FIFO layers, by the day the count was posted. Only the counts that look at what is on the shelf count
     * ({@see StockOpnameReason::isStockCheck()}): opening stock and arrivals are the stock being recorded, and what a returns
     * inspection sends to dead stock is already in the profit. A shortage that was decided as damaged goods is left out too,
     * since its dead stock part is the dead stock loss and its DG part is sold later under its own product.
     *
     * @return Collection<string, string> the loss by day
     */
    private function stockVarianceLossByDay(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $stockCheckReasons = array_map(fn (StockOpnameReason $reason): string => $reason->value, StockOpnameReason::stockChecks());

        return StockMovement::query()->toBase()
            ->join('stock_opnames', fn ($join) => $join
                ->on('stock_opnames.id', '=', 'stock_movements.reference_id')
                ->where('stock_movements.reference_type', StockReferenceType::StockOpname->value))
            ->join('products', 'products.id', '=', 'stock_movements.product_id')
            ->where('stock_movements.type', StockMovementType::OpnameAdjustment->value)
            ->whereColumn('stock_movements.warehouse_id', 'stock_opnames.warehouse_id')
            ->where('stock_opnames.status', StockOpnameStatus::Posted->value)
            ->whereIn('stock_opnames.reason_code', $stockCheckReasons)
            ->whereBetween('stock_opnames.posted_at', [$from->startOfDay(), $to->endOfDay()])
            ->whereNotExists(fn ($decided) => $decided->selectRaw('1')->from('stock_opname_items')
                ->whereColumn('stock_opname_items.stock_opname_id', 'stock_opnames.id')
                ->whereColumn('stock_opname_items.product_id', 'stock_movements.product_id')
                ->whereNotNull('stock_opname_items.dead_stock_quantity'))
            ->groupByRaw('date(stock_opnames.posted_at)')
            ->selectRaw('date(stock_opnames.posted_at) as day, -sum(sign(stock_movements.quantity) * coalesce(stock_movements.cost_total, abs(stock_movements.quantity) * products.cost_price)) as loss')
            ->pluck('loss', 'day');
    }

    /**
     * @param  list<ReportDay>  $days
     * @return ReportTotals
     */
    private function totals(array $days): array
    {
        $sum = fn (string $field): BigDecimal => collect($days)->reduce(fn (BigDecimal $total, array $day): BigDecimal => $total->plus($day[$field]), BigDecimal::zero());

        $gross = $sum('gross_total');
        $net = $sum('net_total');
        $profit = $sum('gross_profit');
        $netProfit = $sum('net_profit');
        $receiptCount = (int) collect($days)->sum('receipt_count');

        return [
            'gross_total' => $this->money($gross),
            'returns_total' => $this->money($sum('returns_total')),
            'net_total' => $this->money($net),
            'receipt_count' => $receiptCount,
            'dead_stock_loss' => $this->money($sum('dead_stock_loss')),
            'gross_profit' => $this->money($profit),
            'stock_variance_loss' => $this->money($sum('stock_variance_loss')),
            'expenses_total' => $this->money($sum('expenses_total')),
            'net_profit' => $this->money($netProfit),
            'voids_count' => (int) collect($days)->sum('voids_count'),
            'voids_total' => $this->money($sum('voids_total')),
            'margin_percent' => $net->isPositive() ? (string) $profit->multipliedBy(100)->dividedBy($net, 1, RoundingMode::HalfUp) : '0.0',
            'net_margin_percent' => $net->isPositive() ? (string) $netProfit->multipliedBy(100)->dividedBy($net, 1, RoundingMode::HalfUp) : '0.0',
        ];
    }

    /**
     * How the receipts of the period were paid, before returns: what came in per method (cash after the change given
     * back), COD apart as what is still to be paid on delivery (split by whether the goods have been delivered, on any
     * note that carries them: the same meaning as the shift summary, see {@see CodSaleService}), and,
     * when there are any, what was settled by an order deposit taken before or by the credit of a returned receipt.
     * Together they add up to the sales of the period.
     *
     * @return list<array{method: string, label: string, amount: string}>
     */
    private function methods(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $receivedByMethod = SalePayment::query()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.status', SaleStatus::Completed)
            ->whereBetween('sales.business_date', [$from->toDateString(), $to->toDateString()])
            ->groupBy('sale_payments.method')
            ->selectRaw('sale_payments.method as method, sum(sale_payments.amount) as amount')
            ->pluck('amount', 'method');

        $changeGiven = BigDecimal::of((string) $this->salesQuery($from, $to)->sum('change_amount'));
        $receivedBy = fn (PaymentMethod $method): BigDecimal => BigDecimal::of((string) ($receivedByMethod[$method->value] ?? 0));

        $rows = collect(PaymentMethod::forCashier())->map(fn (PaymentMethod $method): array => [
            'method' => $method->value,
            'label' => $method->label(),
            'amount' => $this->money($method === PaymentMethod::Cash ? $receivedBy($method)->minus($changeGiven) : $receivedBy($method)),
        ]);

        $deliveredCod = BigDecimal::of((string) $this->codPaymentsQuery($from, $to)
            ->whereIn('sales.id', Sale::query()
                ->whereHas('deliveryNotes', fn (Builder $notes) => $notes->whereIn('delivery_notes.status', DeliveryNoteStatus::withDeliveredGoods()))
                ->select('sales.id'))
            ->sum('sale_payments.amount'));

        $rows->push(['method' => 'cod_delivered', 'label' => 'COD (sudah diantar)', 'amount' => $this->money($deliveredCod)]);
        $rows->push(['method' => 'cod_undelivered', 'label' => 'COD (belum diantar)', 'amount' => $this->money($receivedBy(PaymentMethod::Cod)->minus($deliveredCod))]);

        foreach ([PaymentMethod::OrderDeposit, PaymentMethod::ReturnCredit] as $settledBefore) {
            if ($receivedBy($settledBefore)->isPositive()) {
                $rows->push(['method' => $settledBefore->value, 'label' => $settledBefore->label(), 'amount' => $this->money($receivedBy($settledBefore))]);
            }
        }

        return $rows->all();
    }

    /**
     * The estimated profit per product, best first: what it sold for minus its cost, after what came back. The quantity, revenue,
     * cost and profit are all after returns; `returned_quantity`, `returned_revenue` and `returned_cost` are what came back, so that a list can show
     * what was sold and what it cost before the returns as the two added together.
     *
     * @return Collection<int, ReportProduct>
     */
    private function productRows(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->productRowsByPeriod[$this->periodKey($from, $to)] ??= $this->workOutProductRows($from, $to);
    }

    /**
     * @return Collection<int, ReportProduct>
     */
    private function workOutProductRows(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        $sold = $this->soldItemsQuery($from, $to)
            ->groupBy('sale_items.product_id')
            ->selectRaw('sale_items.product_id as product_id, max(sale_items.product_name) as sold_as, sum(sale_items.subtotal) as revenue, sum(sale_items.cost_total) as cost, sum(sale_items.base_quantity) as quantity')
            ->get()
            ->keyBy('product_id');

        $returned = $this->returnedItemsQuery($from, $to)
            ->groupBy('sale_return_items.product_id')
            ->selectRaw('sale_return_items.product_id as product_id, sum(sale_return_items.refund_subtotal) as revenue, sum(sale_return_items.cost_total) as cost, sum(sale_return_items.base_quantity) as quantity')
            ->get()
            ->keyBy('product_id');

        $deadStockLosses = $this->deadStockLossQuery($from, $to)
            ->groupBy('stock_opname_items.product_id')
            ->selectRaw('stock_opname_items.product_id as product_id, sum(stock_opname_items.dead_stock_quantity * stock_opname_items.cost_price_at_posting) as loss')
            ->pluck('loss', 'product_id');

        $productIds = $sold->keys()->merge($returned->keys())->merge($deadStockLosses->keys())->unique();
        $products = Product::query()->withTrashed()->whereIn('id', $productIds)->get(['id', 'name', 'base_unit_code'])->keyBy('id');

        return $productIds->map(function (int $productId) use ($sold, $returned, $deadStockLosses, $products): array {
            $revenue = BigDecimal::of((string) ($sold[$productId]->revenue ?? 0))->minus((string) ($returned[$productId]->revenue ?? 0));
            $cost = BigDecimal::of((string) ($sold[$productId]->cost ?? 0))->minus((string) ($returned[$productId]->cost ?? 0))->plus((string) ($deadStockLosses[$productId] ?? 0));
            $returnedQuantity = BigDecimal::of((string) ($returned[$productId]->quantity ?? 0));
            $quantity = BigDecimal::of((string) ($sold[$productId]->quantity ?? 0))->minus($returnedQuantity);
            $profit = $revenue->minus($cost);

            return [
                'product_id' => $productId,
                'name' => $products[$productId]->name ?? $sold[$productId]->sold_as ?? '(barang dihapus)',
                'unit' => $products[$productId]->base_unit_code ?? '',
                'quantity' => (string) $quantity->toScale(3),
                'returned_quantity' => (string) $returnedQuantity->toScale(3),
                'returned_revenue' => $this->money($returned[$productId]->revenue ?? 0),
                'returned_cost' => $this->money($returned[$productId]->cost ?? 0),
                'revenue' => $this->money($revenue),
                'cost' => $this->money($cost),
                'profit' => $this->money($profit),
                'margin_percent' => $revenue->isZero() ? '0.0' : (string) $profit->multipliedBy(100)->dividedBy($revenue, 1, RoundingMode::HalfUp),
            ];
        })->sortByDesc(fn (array $row): float => (float) $row['profit'])->values()->pipe(fn (Collection $rows): Collection => $this->withAbcClass($rows));
    }

    /**
     * Adds `abc_class` and `profit_share_percent` to each product, best profit first (`$rows` must be in that order): the
     * ABC analysis, in which a few products (A) make most of the profit and a long tail (C) hardly any. The class follows the
     * running total of the profit: the product that takes it past a limit stays in the class it started in, so the best product
     * alone is always A, and a product that made no profit is C. `profit_share_percent` is the product's own share of the profit
     * of the products that made one (negative for a product that lost money), not the running total.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function withAbcClass(Collection $rows): Collection
    {
        $profitBase = $this->profitBase($rows);
        $runningProfit = BigDecimal::zero();

        return $rows->map(function (array $row) use ($profitBase, &$runningProfit): array {
            if (! $profitBase->isPositive()) {
                return [...$row, 'abc_class' => 'C', 'profit_share_percent' => '0.0'];
            }

            $shareOfProfit = (string) BigDecimal::of($row['profit'])->multipliedBy(100)->dividedBy($profitBase, 1, RoundingMode::HalfUp);

            if ((float) $row['profit'] <= 0) {
                return [...$row, 'abc_class' => 'C', 'profit_share_percent' => $shareOfProfit];
            }

            $shareBefore = $runningProfit->multipliedBy(100)->dividedBy($profitBase, 4, RoundingMode::HalfUp);
            $runningProfit = $runningProfit->plus($row['profit']);

            return [
                ...$row,
                'abc_class' => match (true) {
                    $shareBefore->isLessThan(self::ABC_CLASS_A_PERCENT) => 'A',
                    $shareBefore->isLessThan(self::ABC_CLASS_B_PERCENT) => 'B',
                    default => 'C',
                },
                'profit_share_percent' => $shareOfProfit,
            ];
        });
    }

    /**
     * @return Builder<Sale>
     */
    private function salesQuery(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Sale::query()->where('status', SaleStatus::Completed)->whereBetween('business_date', [$from->toDateString(), $to->toDateString()]);
    }

    /**
     * Receipts voided in the period, by the business day of the void.
     *
     * @return Builder<Sale>
     */
    private function voidedSalesQuery(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Sale::query()->where('status', SaleStatus::Voided)->whereBetween('void_business_date', [$from->toDateString(), $to->toDateString()]);
    }

    /**
     * The COD part of the completed receipts of the period, with `sales` joined so a caller can narrow by receipt.
     *
     * @return Builder<SalePayment>
     */
    private function codPaymentsQuery(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return SalePayment::query()
            ->join('sales', 'sales.id', '=', 'sale_payments.sale_id')
            ->where('sales.status', SaleStatus::Completed)
            ->whereBetween('sales.business_date', [$from->toDateString(), $to->toDateString()])
            ->where('sale_payments.method', PaymentMethod::Cod);
    }

    /**
     * @return Builder<SaleItem>
     */
    private function soldItemsQuery(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', SaleStatus::Completed)
            ->whereBetween('sales.business_date', [$from->toDateString(), $to->toDateString()]);
    }

    /**
     * The completed returns of the period, with `cash_shifts` joined: a return belongs to the business day of the shift
     * it was made in, as the day closing counts it.
     *
     * @return Builder<SaleReturn>
     */
    private function completedReturnsQuery(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return SaleReturn::query()
            ->join('cash_shifts', 'cash_shifts.id', '=', 'sale_returns.cash_shift_id')
            ->where('sale_returns.status', SaleReturnStatus::Completed)
            ->whereBetween('cash_shifts.business_date', [$from->toDateString(), $to->toDateString()]);
    }

    /**
     * The units an inspection or a count sent to dead stock, from the opnames posted in the period, with `stock_opnames`
     * joined. A routine count only sends units there with a damaged-goods decision on a variance, which is why such an
     * item must have one; an inspection of returns decides for every unit it counted.
     *
     * @return Builder<StockOpnameItem>
     */
    private function deadStockLossQuery(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return StockOpnameItem::query()
            ->join('stock_opnames', 'stock_opnames.id', '=', 'stock_opname_items.stock_opname_id')
            ->where('stock_opnames.status', StockOpnameStatus::Posted)
            ->where('stock_opname_items.dead_stock_quantity', '>', 0)
            ->where(fn (Builder $items) => $items
                ->where('stock_opnames.reason_code', StockOpnameReason::ReturnsCheck)
                ->orWhere('stock_opname_items.variance', '!=', 0))
            ->whereBetween('stock_opnames.posted_at', [$from->startOfDay(), $to->endOfDay()]);
    }

    /**
     * @return Builder<SaleReturnItem>
     */
    private function returnedItemsQuery(CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return SaleReturnItem::query()
            ->join('sale_returns', 'sale_returns.id', '=', 'sale_return_items.sale_return_id')
            ->join('cash_shifts', 'cash_shifts.id', '=', 'sale_returns.cash_shift_id')
            ->where('sale_returns.status', SaleReturnStatus::Completed)
            ->whereBetween('cash_shifts.business_date', [$from->toDateString(), $to->toDateString()]);
    }

    private function money(BigDecimal|string|int|float|null $amount): string
    {
        return (string) BigDecimal::of((string) ($amount ?? 0))->toScale(2);
    }
}
