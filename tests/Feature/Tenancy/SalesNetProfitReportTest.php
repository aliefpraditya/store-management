<?php

namespace Tests\Feature\Tenancy;

use App\Enums\ExpenseSource;
use App\Enums\ExpenseStatus;
use App\Enums\StockMovementType;
use App\Enums\StockOpnameReason;
use App\Enums\StockOpnameScope;
use App\Enums\StockOpnameStatus;
use App\Enums\UserRole;
use App\Models\CashShift;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockOpname;
use App\Models\Store;
use App\Models\User;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class SalesNetProfitReportTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_sales_net_profit';

    private Store $store;

    private User $admin;

    private User $cashier;

    private Product $brush;

    private CashShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_sales_net_profit', 'receipt_prefix' => 'TNP', 'name' => 'Toko Uji']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
        $this->brush = $this->sellableProduct('Kuas', '100');
        $this->shift = $this->openShiftFor($this->cashier);
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(array $query = []): string
    {
        return route('tenant.reports.sales.net-profit', ['tenant' => $this->store->code, 'from' => today()->subDays(6)->toDateString(), 'to' => today()->toDateString(), ...$query]);
    }

    /** Pieces at 10.000 that cost 6.000 each: a gross profit of 4.000 a piece. */
    private function sellPieces(int $pieces, int $daysAgo = 0): Sale
    {
        $sale = $this->store->run(fn (): Sale => app(SaleService::class)->create($this->shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $this->unitOf($this->brush, 'PCS')->id, 'quantity' => $pieces]],
            'payments' => [['method' => 'cash', 'amount' => $pieces * 10000]],
        ]));

        if ($daysAgo > 0) {
            $this->store->run(fn () => Sale::query()->whereKey($sale->id)->update(['business_date' => today()->subDays($daysAgo), 'sold_at' => now()->subDays($daysAgo)]));
        }

        return $sale;
    }

    /** Five pieces at 10.000 that cost 6.000 each: 50.000 of sales and a gross profit of 20.000. */
    private function sellFivePieces(): Sale
    {
        return $this->sellPieces(5);
    }

    /** Takes pieces of a sale back for a cash refund; they go to the returns warehouse with their cost. */
    private function returnPieces(Sale $sale, int $pieces): void
    {
        $this->store->run(fn () => app(SaleReturnService::class)->createApproved($sale, $this->shift, $this->admin, [
            'client_uuid' => (string) Str::uuid(),
            'refund_method' => 'cash',
            'items' => [['sale_item_id' => $sale->items[0]->id, 'quantity' => $pieces, 'disposition' => 'resellable']],
        ]));
    }

    /** A product sold at 4.000 a piece that cost 6.000, so every piece sold loses 2.000. */
    private function sellPiecesBelowCost(int $pieces): void
    {
        $product = $this->sellableProduct('Obral');
        $unit = $this->unitOf($product, 'PCS');
        $this->store->run(fn () => $unit->update(['selling_price' => 4000]));

        $this->store->run(fn (): Sale => app(SaleService::class)->create($this->shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $unit->id, 'quantity' => $pieces]],
            'payments' => [['method' => 'cash', 'amount' => $pieces * 4000]],
        ]));
    }

    private function spend(string $category, int $amount, int $daysAgo = 0, ExpenseStatus $status = ExpenseStatus::Recorded, ExpenseSource $source = ExpenseSource::Other): void
    {
        $this->store->run(fn () => Expense::factory()->create([
            'expense_category_id' => ExpenseCategory::query()->firstOrCreate(['name' => $category], ['is_active' => true])->id,
            'business_date' => today()->subDays($daysAgo)->toDateString(),
            'amount' => $amount,
            'status' => $status,
            'source' => $source,
            'cash_shift_id' => $source === ExpenseSource::Drawer ? $this->shift->id : null,
        ]));
    }

    /**
     * @param  callable(Assert): mixed  $assertions  Run once the deferred part has loaded.
     * @param  array<string, string|int>  $query
     */
    private function assertReport(callable $assertions, array $query = []): void
    {
        $this->actingAs($this->admin)->get($this->url($query))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Reports/SalesNetProfit')
            ->loadDeferredProps(fn (Assert $reload) => $assertions($reload)));
    }

    public function test_only_users_who_may_see_reports_may_open_the_net_profit_tab(): void
    {
        $this->actingAs($this->cashier)->get($this->url())->assertForbidden();
    }

    public function test_the_figures_load_apart_from_the_page(): void
    {
        $response = $this->actingAs($this->admin)->get($this->url())->assertOk();

        $this->assertEquals(['report' => ['report'], 'comparison' => ['comparison'], 'products' => ['products']], $response->viewData('page')['deferredProps']);
        $response->assertInertia(fn (Assert $page) => $page->where('is_period_cut_back', false)->missing('report')->missing('comparison')->missing('products'));
    }

    public function test_a_period_without_sales_or_expenses_is_all_zeroes(): void
    {
        $this->assertReport(fn (Assert $report) => $report
            ->where('report.totals', ['gross_sales' => '0.00', 'returns_total' => '0.00', 'net_sales' => '0.00', 'cost_of_goods' => '0.00', 'dead_stock_loss' => '0.00', 'gross_profit' => '0.00', 'gross_margin_percent' => '0.0', 'stock_variance_loss' => '0.00', 'expenses_total' => '0.00', 'net_profit' => '0.00', 'net_margin_percent' => '0.0', 'expense_count' => 0])
            ->where('report.days', [])
            ->where('report.categories', [])
            ->where('report.products_without_cost', 0)
            ->where('products', ['best' => [], 'worst' => []])
            ->where('comparison.change_percent', ['net_sales' => null, 'gross_profit' => null, 'expenses_total' => null, 'net_profit' => null]));
    }

    public function test_the_net_profit_is_the_gross_profit_less_the_expenses_that_stand(): void
    {
        $this->sellFivePieces();
        $this->spend('Listrik', 5000);
        $this->spend('Bensin', 3000, daysAgo: 1);
        $this->spend('Listrik', 99999, status: ExpenseStatus::Voided);
        $this->spend('Listrik', 777777, daysAgo: 30);

        $this->assertReport(fn (Assert $report) => $report
            ->where('report.totals', ['gross_sales' => '50000.00', 'returns_total' => '0.00', 'net_sales' => '50000.00', 'cost_of_goods' => '30000.00', 'dead_stock_loss' => '0.00', 'gross_profit' => '20000.00', 'gross_margin_percent' => '40.0', 'stock_variance_loss' => '0.00', 'expenses_total' => '8000.00', 'net_profit' => '12000.00', 'net_margin_percent' => '24.0', 'expense_count' => 2]));
    }

    public function test_a_return_lowers_the_sales_and_the_cost_so_only_its_profit_comes_off_the_gross_profit(): void
    {
        $sale = $this->sellFivePieces();
        $this->returnPieces($sale, 2);
        $this->spend('Listrik', 2000);

        // 50.000 less 20.000 refunded is 30.000 of sales; the cost 30.000 less the 12.000 of the two pieces that came back is 18.000.
        $this->assertReport(fn (Assert $report) => $report
            ->where('report.totals', ['gross_sales' => '50000.00', 'returns_total' => '20000.00', 'net_sales' => '30000.00', 'cost_of_goods' => '18000.00', 'dead_stock_loss' => '0.00', 'gross_profit' => '12000.00', 'gross_margin_percent' => '40.0', 'stock_variance_loss' => '0.00', 'expenses_total' => '2000.00', 'net_profit' => '10000.00', 'net_margin_percent' => '33.3', 'expense_count' => 1]));
    }

    public function test_a_stock_count_that_found_goods_missing_comes_off_the_net_profit_on_the_day_it_was_posted(): void
    {
        $this->sellFivePieces();
        $this->store->run(function (): void {
            $opname = StockOpname::factory()->create([
                'warehouse_id' => $this->mainWarehouse()->id,
                'reason_code' => StockOpnameReason::Routine,
                'scope' => StockOpnameScope::Selected,
                'status' => StockOpnameStatus::Posted,
                'snapshot_at' => now(),
                'posted_at' => now()->subDay(),
                'created_by' => $this->admin->id,
            ]);

            app(StockService::class)->record($this->brush->id, $opname->warehouse_id, StockMovementType::OpnameAdjustment, '-2', $opname);
        });
        $this->spend('Listrik', 5000);

        $this->assertReport(fn (Assert $report) => $report
            ->where('report.totals.stock_variance_loss', '12000.00')
            ->where('report.totals.gross_profit', '20000.00')
            ->where('report.totals.net_profit', '3000.00')
            ->where('report.days.0', ['date' => today()->subDay()->toDateString(), 'net_sales' => '0.00', 'gross_profit' => '0.00', 'stock_variance_loss' => '12000.00', 'expenses_total' => '0.00', 'net_profit' => '-12000.00']));
    }

    public function test_expenses_from_the_drawer_count_as_much_as_those_paid_from_elsewhere(): void
    {
        $this->sellFivePieces();
        $this->spend('Listrik', 4000, source: ExpenseSource::Drawer);
        $this->spend('Listrik', 1000);

        $this->assertReport(fn (Assert $report) => $report->where('report.totals.expenses_total', '5000.00')->where('report.totals.net_profit', '15000.00'));
    }

    public function test_a_day_with_only_an_expense_shows_a_loss_and_a_quiet_day_is_left_out(): void
    {
        $this->sellFivePieces();
        $this->spend('Bensin', 3000, daysAgo: 1);

        $this->assertReport(fn (Assert $report) => $report
            ->where('report.days', [
                ['date' => today()->subDay()->toDateString(), 'net_sales' => '0.00', 'gross_profit' => '0.00', 'stock_variance_loss' => '0.00', 'expenses_total' => '3000.00', 'net_profit' => '-3000.00'],
                ['date' => today()->toDateString(), 'net_sales' => '50000.00', 'gross_profit' => '20000.00', 'stock_variance_loss' => '0.00', 'expenses_total' => '0.00', 'net_profit' => '20000.00'],
            ]));
    }

    public function test_the_expenses_are_shared_out_per_category_with_the_biggest_first(): void
    {
        $this->spend('Bensin', 3000, daysAgo: 1);
        $this->spend('Listrik', 4000);
        $this->spend('Listrik', 1000, daysAgo: 2);

        $this->assertReport(fn (Assert $report) => $report
            ->where('report.categories', fn ($rows): bool => collect($rows)->map(fn (array $row): array => [$row['name'], $row['expense_count'], $row['amount'], $row['share_percent']])->all() === [
                ['Listrik', 2, '5000.00', '62.5'],
                ['Bensin', 1, '3000.00', '37.5'],
            ]));
    }

    public function test_the_figures_are_set_against_the_period_of_the_same_length_just_before(): void
    {
        $this->sellFivePieces();
        $this->spend('Listrik', 3000);
        $this->sellPieces(2, daysAgo: 8);
        $this->spend('Listrik', 1000, daysAgo: 8);

        // Before: sales 20.000, gross profit 8.000, expenses 1.000, net profit 7.000. Now: 50.000, 20.000, 3.000, 17.000.
        $this->assertReport(fn (Assert $report) => $report
            ->where('comparison.from', today()->subDays(13)->toDateString())
            ->where('comparison.to', today()->subDays(7)->toDateString())
            ->where('comparison.change_percent', ['net_sales' => '150.0', 'gross_profit' => '150.0', 'expenses_total' => '200.0', 'net_profit' => '142.9']));
    }

    public function test_the_products_that_made_the_most_and_the_ones_that_lost_money_are_listed_apart(): void
    {
        $this->sellFivePieces();
        $this->sellPiecesBelowCost(2);

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.best', fn ($rows): bool => collect($rows)->map(fn (array $row): array => [$row['name'], $row['revenue'], $row['cost'], $row['profit']])->all() === [['Kuas', '50000.00', '30000.00', '20000.00']])
            ->where('products.worst', fn ($rows): bool => collect($rows)->map(fn (array $row): array => [$row['name'], $row['revenue'], $row['cost'], $row['profit']])->all() === [['Obral', '8000.00', '12000.00', '-4000.00']]));
    }

    public function test_a_listed_product_carries_what_came_back_in_returns_beside_its_figures_after_them(): void
    {
        $sale = $this->sellFivePieces();
        $this->returnPieces($sale, 2);

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.best', fn ($rows): bool => collect($rows)->map(fn (array $row): array => [$row['name'], $row['quantity'], $row['returned_quantity'], $row['revenue'], $row['returned_revenue'], $row['cost'], $row['returned_cost']])->all() === [['Kuas', '3.000', '2.000', '30000.00', '20000.00', '18000.00', '12000.00']]));
    }
}
