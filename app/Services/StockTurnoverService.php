<?php

namespace App\Services;

use App\Enums\SaleStatus;
use App\Models\Product;
use App\Models\Sale;
use App\Services\Concerns\PaginatesReportRows;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * How fast the stock turns over: for the active products that hold sellable stock or sold something in the last `$period`
 * days, how much sold, how much is on the shelf now, how many times the shelf was sold through (`turnover` = sold ÷ stock now,
 * `null` when there is no stock) and for how many days the stock lasts at that pace (`days_left`, `null` when nothing sold,
 * 0 when there is no stock). The figures of the whole are the cost of what sold over what the stock is worth now, so a
 * store reads its turnover in one number. Only completed receipts count: a voided receipt is no sale, a stock opname is no
 * sale, and what came back by return is not taken off. A negative balance counts as no stock. Money is returned as decimal
 * strings. Must run while the store's tenancy is initialized.
 *
 * The stock is the one of today, not an average over the period, so a product that was out for most of it reads higher than
 * it turned over; the page says so in a tooltip.
 *
 * @phpstan-import-type ReportPage from PaginatesReportRows
 */
class StockTurnoverService
{
    use PaginatesReportRows;

    /** How many days of sales the turnover is read from, the first being the one it starts with: a year, since slow movers sell a few times a year. */
    public const PERIOD_OPTIONS = [365, 180, 730];

    /**
     * What the table can be ordered by, named as the columns of its rows, and the ORDER BY it takes (`%s` is the
     * direction). The first is the order the table starts in. A product without a turnover (no stock) or without days left
     * (nothing sold) goes after the others whichever way the table runs.
     */
    private const SORT_SQL = [
        'sold_quantity' => 'sold_quantity %s',
        'name' => 'products.name %s',
        'sellable_stock' => 'sellable_stock %s',
        'turnover' => 'turnover is null, turnover %s',
        'days_left' => 'days_left is null, days_left %s',
        'stock_value' => 'stock_value %s',
    ];

    /** The columns a table starts in ascending order for: names from A to Z, and the soonest to run out. */
    private const ASCENDING_FIRST_SORTS = ['name', 'days_left'];

    /**
     * What the table can be ordered by.
     *
     * @return list<string>
     */
    public static function sorts(): array
    {
        return array_keys(self::SORT_SQL);
    }

    /**
     * Whether a column starts in ascending order, the others starting with the biggest figure.
     */
    public static function startsAscending(string $sort): bool
    {
        return in_array($sort, self::ASCENDING_FIRST_SORTS, true);
    }

    /**
     * The figures of the whole: how many products there are, how many of them sold, what the stock is worth, what the goods
     * that sold cost, how many times the stock was sold through (`turnover`, `null` while the stock is worth nothing), and
     * how far back the store's sales go: the business day of its first completed sale and the days from then to today (both
     * `null` while nothing was sold), for telling whether the period is covered by the history.
     *
     * @return array{products_count: int, moving_count: int, stock_value: string, sold_cost: string, turnover: ?string, first_sale_on: ?string, history_days: ?int}
     */
    public function summary(int $period): array
    {
        $figures = $this->turnoverProducts($period)->toBase()->selectRaw(<<<'SQL'
            count(*) as products_count,
            count(case when sold_quantity > 0 then 1 end) as moving_count,
            coalesce(sum(stock_value), 0) as stock_value,
            coalesce(sum(sold_cost), 0) as sold_cost
        SQL)->first();

        $stockValue = BigDecimal::of((string) $figures->stock_value);
        $soldCost = BigDecimal::of((string) $figures->sold_cost);
        $firstSaleOn = Sale::query()->where('status', SaleStatus::Completed)->min('business_date');

        return [
            'products_count' => (int) $figures->products_count,
            'moving_count' => (int) $figures->moving_count,
            'stock_value' => (string) $stockValue->toScale(2, RoundingMode::HalfUp),
            'sold_cost' => (string) $soldCost->toScale(2, RoundingMode::HalfUp),
            'turnover' => $stockValue->isPositive() ? (string) $soldCost->dividedBy($stockValue, 1, RoundingMode::HalfUp) : null,
            'first_sale_on' => $firstSaleOn === null ? null : CarbonImmutable::parse($firstSaleOn)->toDateString(),
            'history_days' => $firstSaleOn === null ? null : CarbonImmutable::parse($firstSaleOn)->startOfDay()->diffInDays(CarbonImmutable::today()) + 1,
        ];
    }

    /**
     * One page of the products, in the order asked (`$sort` is one of {@see self::sorts()}, `$direction` `asc` or `desc`;
     * products that tie keep a stable order by name, so a page does not shuffle between requests), narrowed to a category when
     * asked. A page past the last one gives the last. Every product carries `sellable_stock`, `sold_quantity` (in the period),
     * `turnover`, `days_left` and `stock_value`, with its category, brand and units loaded.
     *
     * @return LengthAwarePaginator<int, Product>
     */
    public function page(int $period, ?int $categoryId, string $sort, string $direction, int $page, int $perPage): LengthAwarePaginator
    {
        $products = $this->turnoverProducts($period)
            ->when($categoryId, fn (Builder $query, int $categoryId) => $query->where('products.category_id', $categoryId))
            ->with(['category', 'brand', 'productUnits'])
            ->orderByRaw(sprintf(self::SORT_SQL[$sort], $direction === 'desc' ? 'desc' : 'asc'))
            ->orderBy('products.name')
            ->orderBy('products.id');

        return $this->clampedPage($products, $page, $perPage);
    }

    /**
     * The active products that hold sellable stock or sold in the period, as a table named `products` so the filters and
     * totals can read `sellable_stock`, `sold_quantity`, `sold_cost`, `turnover`, `days_left` and `stock_value` like any other
     * column. Built in layers because a figure cannot be read in the query that works it out.
     *
     * @return Builder<Product>
     */
    private function turnoverProducts(int $period): Builder
    {
        $periodStart = CarbonImmutable::today()->subDays($period - 1)->toDateString();
        $soldIn = fn (string $aggregate): string => "(select coalesce(sum(sale_items.{$aggregate}), 0) from sale_items join sales on sales.id = sale_items.sale_id where sale_items.product_id = products.id and sales.status = ? and sales.business_date >= ?)";

        $withSold = Product::query()
            ->withStockTotals()
            ->selectRaw($soldIn('base_quantity').' as sold_quantity', [SaleStatus::Completed->value, $periodStart])
            ->selectRaw($soldIn('cost_total').' as sold_cost', [SaleStatus::Completed->value, $periodStart])
            ->where('products.is_active', true);

        $withFigures = Product::query()
            ->fromSub($withSold, 'products')
            ->select('products.*')
            ->selectRaw(<<<'SQL'
                case when sellable_stock > 0 then round(sold_quantity / sellable_stock, 1) end as turnover,
                case when sellable_stock <= 0 then 0 when sold_quantity > 0 then round(sellable_stock * ? / sold_quantity, 1) end as days_left,
                greatest(sellable_stock, 0) * cost_price as stock_value
            SQL, [$period]);

        return Product::query()->fromSub($withFigures, 'products')
            ->where(fn (Builder $products) => $products->where('sellable_stock', '>', 0)->orWhere('sold_quantity', '>', 0));
    }
}
