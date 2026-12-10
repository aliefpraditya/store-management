<?php

namespace App\Services;

use App\Enums\SaleStatus;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Services\Concerns\PaginatesReportRows;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * How fast the stock turns over, and what to buy because of it. The report has two views of the same figures: what to buy,
 * and all the active products that hold sellable stock or sold in the window, each with how many times its stock was sold
 * through (`turnover` = sold ÷ stock now, `null` when there is none; the stock is today's, not an average over the window,
 * so a product that was out for most of it reads higher than it turned over) and what the stock is worth.
 *
 * What to buy: the active products whose sellable stock will not last, with how many days it lasts at the pace it has
 * been selling and how many to buy so it does. The pace is what completed receipts sold over the last `$window` days (a
 * voided receipt is no sale, and what came back by return is not taken off) divided by those days, or by the days since the
 * store's first sale when that is fewer, so a young store is not read as selling slower than it does. The stock wanted is
 * the larger of the product's minimum and the pace over `$cover` days, and the suggestion is what is missing from the
 * sellable stock (a negative balance counts as nothing there), rounded up to a whole base unit. A product is listed when
 * something is missing: it is under its minimum, or it would run out within `$cover` days. Damaged goods (DG) are left
 * out because they are not bought, and so are inactive products. A product that is out of stock and did not sell in the
 * window is not to buy either; when it has a minimum it is listed apart ({@see self::idleOutOfStockPage()}), and
 * the figures of the list do not count it.
 *
 * `days_left` is how many days the sellable stock lasts at that pace: 0 when it is out, `null` when the product did not
 * sell in the window (it is listed for its minimum then). The cost of the suggestion is at the last purchase price, an
 * estimate, and a product without a purchase price counts for nothing there, which is told. Money is returned as decimal
 * strings. Must run while the store's tenancy is initialized.
 *
 * @phpstan-import-type ReportPage from PaginatesReportRows
 */
class RestockReportService
{
    use PaginatesReportRows;

    /** How many days of sales set the pace, the first being the one it starts with: six months or more, so that slow movers have sold enough to read a pace from. */
    public const WINDOW_OPTIONS = [365, 180, 730];

    /** How many days the stock should last, the first being the one it starts with. */
    public const COVER_OPTIONS = [14, 7, 30];

    /**
     * What the table can be ordered by, named as the columns of its rows, and the ORDER BY it takes (`%s` is the
     * direction). The first is the order the table starts in. A product that does not sell has no days left, and it goes
     * after the ones that do whichever way the table runs.
     */
    private const SORT_SQL = [
        'days_left' => 'days_left is null, days_left %s',
        'name' => 'products.name %s',
        'sellable_stock' => 'sellable_stock %s',
        'sold_quantity' => 'sold_quantity %s',
        'suggested_quantity' => 'suggested_quantity %s',
        'suggested_cost' => 'suggested_quantity * cost_price %s',
        'turnover' => 'turnover is null, turnover %s',
        'stock_value' => 'stock_value %s',
    ];

    /** The order the table of all the products starts in, the one that sold the most first: what to buy is not what it is about. */
    public const ALL_PRODUCTS_FIRST_SORT = 'sold_quantity';

    /** How many rows a page of the products that are out and not selling has. */
    public const IDLE_OUT_OF_STOCK_PER_PAGE = 10;

    /** A product with nothing to sell (a negative balance counts as nothing) that did not sell in the window. */
    private const IS_IDLE_OUT_OF_STOCK_SQL = 'sellable_stock <= 0 and sold_quantity = 0';

    /** The columns a table starts in ascending order for: the most urgent, and names from A to Z. */
    private const ASCENDING_FIRST_SORTS = ['days_left', 'name'];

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
     * The figures of the list: how many products to buy, what that is estimated to cost, how many are out of stock
     * though they sell, how many are under their minimum, and how many have no purchase price (so the cost is short by
     * them). Also how many times the stock of all the products was sold through (`turnover`: the cost of what sold in the
     * window over what the sellable stock is worth now, `null` while that is worth nothing), and how far back the store's
     * sales go: the business day of its first completed sale and the days from then to today (both `null` while nothing
     * was sold), for telling whether the window is covered by the history.
     *
     * @return array{products_count: int, purchase_cost: string, out_of_stock_selling_count: int, below_minimum_count: int, products_without_cost: int, turnover: ?string, first_sale_on: ?string, history_days: ?int}
     */
    public function summary(int $window, int $cover): array
    {
        $isToBuy = 'suggested_quantity > 0 and not ('.self::IS_IDLE_OUT_OF_STOCK_SQL.')';

        $figures = $this->allProducts($window, $cover)->toBase()->selectRaw(<<<SQL
            count(case when {$isToBuy} then 1 end) as products_count,
            coalesce(sum(case when {$isToBuy} then suggested_quantity * cost_price end), 0) as purchase_cost,
            count(case when {$isToBuy} and sellable_stock <= 0 and sold_quantity > 0 then 1 end) as out_of_stock_selling_count,
            count(case when {$isToBuy} and is_below_minimum = 1 then 1 end) as below_minimum_count,
            count(case when {$isToBuy} and cost_price = 0 then 1 end) as products_without_cost,
            coalesce(sum(stock_value), 0) as stock_value,
            coalesce(sum(sold_cost), 0) as sold_cost
        SQL)->first();

        $stockValue = BigDecimal::of((string) $figures->stock_value);
        $firstSaleOn = $this->firstSaleOn();

        return [
            'products_count' => (int) $figures->products_count,
            'purchase_cost' => (string) BigDecimal::of((string) $figures->purchase_cost)->toScale(2, RoundingMode::HalfUp),
            'out_of_stock_selling_count' => (int) $figures->out_of_stock_selling_count,
            'below_minimum_count' => (int) $figures->below_minimum_count,
            'products_without_cost' => (int) $figures->products_without_cost,
            'turnover' => $stockValue->isPositive() ? (string) BigDecimal::of((string) $figures->sold_cost)->dividedBy($stockValue, 1, RoundingMode::HalfUp) : null,
            'first_sale_on' => $firstSaleOn?->toDateString(),
            'history_days' => $this->historyDays(),
        ];
    }

    /**
     * The products that will run out soonest: of those that need buying and sell, the ones with the fewest days of stock
     * left, the soonest first. A product that is already out is left out (it has nothing left to run out of; the restock
     * table has it), and so is one that does not sell, which has no days left. `days_left` is a decimal string.
     *
     * @return list<array{id: int, name: string, days_left: string}>
     */
    public function runningOutSoonest(int $window, int $cover, int $limit): array
    {
        return $this->productsToBuy($window, $cover)
            ->where('sellable_stock', '>', 0)
            ->whereNotNull('days_left')
            ->orderBy('days_left')
            ->orderBy('products.name')
            ->orderBy('products.id')
            ->limit($limit)
            ->get(['products.id', 'products.name', 'days_left'])
            ->map(fn (Product $product): array => [
                'id' => $product->id,
                'name' => $product->name,
                'days_left' => (string) BigDecimal::of((string) $product->getAttribute('days_left'))->toScale(1, RoundingMode::HalfUp),
            ])
            ->all();
    }

    /**
     * One page of the products to buy, or of all the products when `$isListingAllProducts` (the active ones that hold
     * sellable stock or sold in the window, damaged goods included, which have no suggestion to buy), in the order asked
     * (`$sort` is one of {@see self::sorts()}, `$direction` `asc` or `desc`; products that tie keep a stable order by name, so
     * a page does not shuffle between requests), narrowed to a category when asked. A page past the last one gives the last.
     * Every product carries `sellable_stock`, `sold_quantity` (in the window), `turnover` (`null` when there is no stock),
     * `days_left`, `stock_value` and `suggested_quantity`, with its category, brand and units loaded.
     *
     * @return LengthAwarePaginator<int, Product>
     */
    public function page(int $window, int $cover, ?int $categoryId, string $sort, string $direction, int $page, int $perPage, bool $isListingAllProducts = false): LengthAwarePaginator
    {
        $products = ($isListingAllProducts ? $this->allProducts($window, $cover) : $this->productsToBuy($window, $cover))
            ->when($categoryId, fn (Builder $query, int $categoryId) => $query->where('products.category_id', $categoryId))
            ->with(['category', 'brand', 'productUnits'])
            ->orderByRaw(sprintf(self::SORT_SQL[$sort], $direction === 'desc' ? 'desc' : 'asc'))
            ->orderBy('products.name')
            ->orderBy('products.id');

        return $this->clampedPage($products, $page, $perPage);
    }

    /**
     * One page of the products that are out of stock and did not sell in the window, which only a minimum asks to buy
     * (`suggested_quantity` is that minimum), by name. They are kept apart from {@see self::page()} so that the cost and the
     * counts of what to buy are not swollen by products that may no longer be wanted: the store can look at them and decide
     * whether the minimum still holds. Carries the same columns as {@see self::page()}.
     *
     * @return LengthAwarePaginator<int, Product>
     */
    public function idleOutOfStockPage(int $window, int $cover, ?int $categoryId, int $page, int $perPage): LengthAwarePaginator
    {
        $products = $this->productsWithSuggestion($window, $cover)
            ->whereRaw(self::IS_IDLE_OUT_OF_STOCK_SQL)
            ->when($categoryId, fn (Builder $query, int $categoryId) => $query->where('products.category_id', $categoryId))
            ->with(['category', 'brand', 'productUnits'])
            ->orderBy('products.name')
            ->orderBy('products.id');

        return $this->clampedPage($products, $page, $perPage);
    }

    /**
     * The products to buy: the ones that sell or still have stock. A product that is out and did not sell is left to
     * {@see self::idleOutOfStockPage()}.
     *
     * @return Builder<Product>
     */
    private function productsToBuy(int $window, int $cover): Builder
    {
        return $this->productsWithSuggestion($window, $cover)->whereRaw('not ('.self::IS_IDLE_OUT_OF_STOCK_SQL.')');
    }

    /**
     * The products that need buying, selling or not.
     *
     * @return Builder<Product>
     */
    private function productsWithSuggestion(int $window, int $cover): Builder
    {
        return $this->activeProducts($window, $cover)->where('suggested_quantity', '>', 0);
    }

    /**
     * The products that hold sellable stock or sold in the window, buying them or not.
     *
     * @return Builder<Product>
     */
    private function allProducts(int $window, int $cover): Builder
    {
        return $this->activeProducts($window, $cover)->where(fn (Builder $products) => $products->where('sellable_stock', '>', 0)->orWhere('sold_quantity', '>', 0));
    }

    /** The business day of the store's first completed sale, `null` while there is none. */
    private function firstSaleOn(): ?CarbonImmutable
    {
        $firstSaleOn = Sale::query()->where('status', SaleStatus::Completed)->min('business_date');

        return $firstSaleOn === null ? null : CarbonImmutable::parse($firstSaleOn)->startOfDay();
    }

    /** How many days the store's sales go back, today and the first sale's day included, `null` while nothing was sold. */
    private function historyDays(): ?int
    {
        $firstSaleOn = $this->firstSaleOn();

        return $firstSaleOn === null ? null : (int) $firstSaleOn->diffInDays(CarbonImmutable::today()) + 1;
    }

    /**
     * Every active product, as a table named `products` so the filters and totals can read the stock columns,
     * `sold_quantity`, `sold_cost` (what the goods that sold cost), `days_left`, `turnover`, `stock_value` and
     * `suggested_quantity` like any other column. Built in layers because a figure cannot be read in the query that works it
     * out. Damaged goods (DG) have no suggestion: they are not bought.
     *
     * @return Builder<Product>
     */
    private function activeProducts(int $window, int $cover): Builder
    {
        $paceDays = min($window, $this->historyDays() ?? $window);
        $sold = SaleItem::query()->toBase()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->where('sales.status', SaleStatus::Completed->value)
            ->where('sales.business_date', '>=', CarbonImmutable::today()->subDays($window - 1)->toDateString())
            ->groupBy('sale_items.product_id')
            ->selectRaw('sale_items.product_id, sum(sale_items.base_quantity) as sold_quantity, sum(sale_items.cost_total) as sold_cost');

        $withSold = Product::query()
            ->withStockTotalsInOnePass()
            ->leftJoinSub($sold, 'sold', 'sold.product_id', '=', 'products.id')
            ->selectRaw('coalesce(sold.sold_quantity, 0) as sold_quantity, coalesce(sold.sold_cost, 0) as sold_cost')
            ->where('products.is_active', true);

        $withFigures = Product::query()
            ->fromSub($withSold, 'products')
            ->select('products.*')
            ->selectRaw(<<<'SQL'
                case when is_damaged_goods = 1 then 0 else greatest(ceil(greatest(min_stock, sold_quantity * ? / ?) - greatest(sellable_stock, 0)), 0) end as suggested_quantity,
                case when sellable_stock <= 0 then 0 when sold_quantity > 0 then round(sellable_stock * ? / sold_quantity, 1) end as days_left,
                case when sellable_stock > 0 then round(sold_quantity / sellable_stock, 1) end as turnover,
                greatest(sellable_stock, 0) * cost_price as stock_value
            SQL, [$cover, $paceDays, $paceDays]);

        return Product::query()->fromSub($withFigures, 'products');
    }
}
