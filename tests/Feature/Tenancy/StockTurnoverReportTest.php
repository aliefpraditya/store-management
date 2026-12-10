<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SaleStatus;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Stock;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class StockTurnoverReportTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_stock_turnover';

    private Store $store;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_stock_turnover', 'receipt_prefix' => 'TTO', 'name' => 'Toko Uji']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(array $query = []): string
    {
        return route('tenant.reports.stock.turnover', ['tenant' => $this->store->code, ...$query]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(string $name, string $costPrice = '1000', array $attributes = []): Product
    {
        return $this->store->run(fn (): Product => Product::factory()->create(['name' => $name, 'cost_price' => $costPrice, ...$attributes]));
    }

    /**
     * @param  'MAIN'|'DEAD'|'RETUR'  $warehouseCode
     */
    private function putInStock(Product $product, string $quantity, string $warehouseCode = 'MAIN'): void
    {
        $this->store->run(fn () => Stock::query()->updateOrInsert(
            ['product_id' => $product->id, 'warehouse_id' => Warehouse::query()->where('code', $warehouseCode)->value('id')],
            ['quantity' => $quantity],
        ));
    }

    private function sell(Product $product, string $baseQuantity, string $costTotal, int $daysAgo, bool $isVoided = false): void
    {
        $this->store->run(function () use ($product, $baseQuantity, $costTotal, $daysAgo, $isVoided): void {
            $sale = Sale::factory()->create(['business_date' => today()->subDays($daysAgo), 'status' => $isVoided ? SaleStatus::Voided : SaleStatus::Completed]);
            SaleItem::factory()->create(['sale_id' => $sale->id, 'product_id' => $product->id, 'base_quantity' => $baseQuantity, 'cost_total' => $costTotal]);
        });
    }

    /**
     * Every product costs 1.000. Kuas has 10 and sold 50 ten days ago (5 times over, 73 days left), Cat has 100 and sold 10
     * but 400 days ago (outside a year), Habis is out and sold 20 five days ago, Palu has 4 and never sold, Void has 3 and
     * sold only on a voided receipt, Lama is inactive with stock and sales, Hanya Dead has dead stock only, and Kosong has
     * nothing and never sold.
     */
    private function stockTheShelves(): void
    {
        $brush = $this->product('Kuas');
        $this->putInStock($brush, '10');
        $this->sell($brush, '50', '25000', 10);

        $paint = $this->product('Cat');
        $this->putInStock($paint, '100');
        $this->sell($paint, '10', '5000', 400);

        $soldOut = $this->product('Habis');
        $this->putInStock($soldOut, '0');
        $this->sell($soldOut, '20', '10000', 5);

        $this->putInStock($this->product('Palu'), '4');

        $voided = $this->product('Void');
        $this->putInStock($voided, '3');
        $this->sell($voided, '100', '50000', 5, isVoided: true);

        $inactive = $this->product('Lama', attributes: ['is_active' => false]);
        $this->putInStock($inactive, '5');
        $this->sell($inactive, '5', '2500', 5);

        $this->putInStock($this->product('Hanya Dead'), '4', 'DEAD');
        $this->putInStock($this->product('Kosong'), '0');
    }

    /**
     * @param  callable(Assert): mixed  $assertions  Run once the deferred parts have loaded.
     * @param  array<string, string|int>  $query
     */
    private function assertReport(callable $assertions, array $query = []): void
    {
        $this->actingAs($this->admin)->get($this->url($query))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Reports/StockTurnover')
            ->loadDeferredProps(fn (Assert $reload) => $assertions($reload)));
    }

    /**
     * @param  list<string>  $names
     */
    private function namesAre(array $names): Closure
    {
        return fn (Collection $rows): bool => $rows->pluck('name')->all() === $names;
    }

    /**
     * Whether a figure sent as a decimal string is this number.
     */
    private function isNumber(float $expected): Closure
    {
        return fn (mixed $figure): bool => $figure !== null && (float) $figure === $expected;
    }

    public function test_only_users_who_may_see_reports_may_open_the_stock_turnover_report(): void
    {
        $this->actingAs($this->cashier)->get($this->url())->assertForbidden();
    }

    public function test_the_parts_of_the_report_are_loaded_apart_from_the_page(): void
    {
        $this->actingAs($this->admin)->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->missing('summary')
            ->missing('products')
            ->where('filters', ['period' => 365, 'category' => null])
            ->where('period_options', [365, 180, 730]));
    }

    public function test_the_table_lists_what_is_on_the_shelf_or_sold_with_what_sold_the_most_first(): void
    {
        $this->stockTheShelves();

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.total', 5)
            ->where('products.sort', 'sold_quantity')
            ->where('products.direction', 'desc')
            ->where('products.data', $this->namesAre(['Kuas', 'Habis', 'Cat', 'Palu', 'Void'])));
    }

    public function test_a_row_shows_what_sold_what_is_left_how_many_times_over_and_for_how_long_it_lasts(): void
    {
        $this->stockTheShelves();

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.data.0.sold_quantity', $this->isNumber(50))
            ->where('products.data.0.sellable_stock', $this->isNumber(10))
            ->where('products.data.0.turnover', $this->isNumber(5))
            ->where('products.data.0.days_left', $this->isNumber(73))
            ->where('products.data.0.stock_value', '10000.00'));
    }

    public function test_a_product_without_stock_has_no_turnover_and_no_days_left_to_speak_of(): void
    {
        $this->stockTheShelves();

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.data.1.name', 'Habis')
            ->where('products.data.1.turnover', null)
            ->where('products.data.1.days_left', $this->isNumber(0))
            ->where('products.data.1.stock_value', '0.00'));
    }

    public function test_a_product_that_did_not_sell_in_the_period_has_a_turnover_of_nothing_and_no_days_left(): void
    {
        $this->stockTheShelves();

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.data.3.name', 'Palu')
            ->where('products.data.3.turnover', $this->isNumber(0))
            ->where('products.data.3.days_left', null));
    }

    public function test_only_active_products_with_sellable_stock_or_sales_are_listed(): void
    {
        $this->stockTheShelves();

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.data', fn (Collection $rows): bool => $rows->pluck('name')->intersect(['Lama', 'Hanya Dead', 'Kosong'])->isEmpty()));
    }

    public function test_a_receipt_that_was_voided_is_not_a_sale(): void
    {
        $this->stockTheShelves();

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.data', fn (Collection $rows): bool => (float) $rows->firstWhere('name', 'Void')['sold_quantity'] === 0.0));
    }

    public function test_the_period_decides_which_sales_count(): void
    {
        $this->stockTheShelves();

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.data', fn (Collection $rows): bool => (float) $rows->firstWhere('name', 'Cat')['sold_quantity'] === 10.0
                && (float) $rows->firstWhere('name', 'Cat')['turnover'] === 0.1
                && (float) $rows->firstWhere('name', 'Cat')['days_left'] === 7300.0), ['period' => 730]);
    }

    public function test_the_summary_works_out_the_turnover_of_the_whole_stock(): void
    {
        $this->stockTheShelves();

        // The goods that sold in the year cost 35.000 (Kuas and Habis); the stock now is worth 117.000.
        $this->assertReport(fn (Assert $report) => $report->where('summary', [
            'products_count' => 5,
            'moving_count' => 2,
            'stock_value' => '117000.00',
            'sold_cost' => '35000.00',
            'turnover' => '0.3',
            'first_sale_on' => today()->subDays(400)->toDateString(),
            'history_days' => 401,
        ]));
    }

    public function test_a_store_without_stock_or_sales_has_a_report_of_zeroes(): void
    {
        $this->assertReport(fn (Assert $report) => $report
            ->where('summary', ['products_count' => 0, 'moving_count' => 0, 'stock_value' => '0.00', 'sold_cost' => '0.00', 'turnover' => null, 'first_sale_on' => null, 'history_days' => null])
            ->where('products.total', 0)
            ->where('products.data', []));
    }

    public function test_the_table_can_be_ordered_by_each_of_its_columns_in_either_direction(): void
    {
        $this->stockTheShelves();

        // A product without a turnover (no stock) or without days left (no sales) goes after the others whichever way the table runs.
        $expected = [
            ['sort' => 'name', 'direction' => 'asc', 'names' => ['Cat', 'Habis', 'Kuas', 'Palu', 'Void']],
            ['sort' => 'name', 'direction' => 'desc', 'names' => ['Void', 'Palu', 'Kuas', 'Habis', 'Cat']],
            ['sort' => 'turnover', 'direction' => 'desc', 'names' => ['Kuas', 'Cat', 'Palu', 'Void', 'Habis']],
            ['sort' => 'turnover', 'direction' => 'asc', 'names' => ['Cat', 'Palu', 'Void', 'Kuas', 'Habis']],
            ['sort' => 'days_left', 'direction' => 'asc', 'names' => ['Habis', 'Kuas', 'Cat', 'Palu', 'Void']],
            ['sort' => 'days_left', 'direction' => 'desc', 'names' => ['Kuas', 'Habis', 'Cat', 'Palu', 'Void']],
            ['sort' => 'sellable_stock', 'direction' => 'desc', 'names' => ['Cat', 'Kuas', 'Palu', 'Void', 'Habis']],
            ['sort' => 'stock_value', 'direction' => 'desc', 'names' => ['Cat', 'Kuas', 'Palu', 'Void', 'Habis']],
            ['sort' => 'sold_quantity', 'direction' => 'asc', 'names' => ['Cat', 'Palu', 'Void', 'Habis', 'Kuas']],
        ];

        foreach ($expected as $order) {
            $this->assertReport(fn (Assert $report) => $report
                ->where('products.sort', $order['sort'])
                ->where('products.direction', $order['direction'])
                ->where('products.data', $this->namesAre($order['names'])), ['sort' => $order['sort'], 'direction' => $order['direction']]);
        }
    }

    public function test_a_column_starts_with_names_a_to_z_and_figures_biggest_first(): void
    {
        $this->stockTheShelves();

        $this->assertReport(fn (Assert $report) => $report->where('products.direction', 'asc')->where('products.data.0.name', 'Cat'), ['sort' => 'name']);
        $this->assertReport(fn (Assert $report) => $report->where('products.direction', 'desc')->where('products.data.0.name', 'Cat'), ['sort' => 'sellable_stock']);
    }

    public function test_options_that_are_not_options_are_the_defaults(): void
    {
        $this->actingAs($this->admin)->get($this->url(['period' => 45, 'sort' => 'nonsense', 'direction' => 'sideways']))->assertInertia(fn (Assert $page) => $page
            ->where('filters.period', 365));

        $this->stockTheShelves();

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.sort', 'sold_quantity')
            ->where('products.direction', 'desc')
            ->where('products.data', $this->namesAre(['Kuas', 'Habis', 'Cat', 'Palu', 'Void'])), ['sort' => 'nonsense', 'direction' => 'sideways']);
    }

    public function test_the_table_can_be_narrowed_to_a_category(): void
    {
        $this->stockTheShelves();
        $toolsId = $this->store->run(fn (): int => Category::factory()->create(['name' => 'Alat'])->id);
        $this->store->run(fn () => Product::query()->where('name', 'Palu')->update(['category_id' => $toolsId]));

        $this->assertReport(fn (Assert $report) => $report->where('products.data', $this->namesAre(['Palu']))->where('summary.products_count', 5), ['category' => $toolsId]);
    }

    public function test_a_page_past_the_last_gives_the_last_one(): void
    {
        foreach (range(1, 16) as $number) {
            $this->putInStock($this->product("Barang {$number}"), '1');
        }

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.current_page', 2)
            ->where('products.from', 16)
            ->has('products.data', 1), ['page' => 9]);
    }
}
