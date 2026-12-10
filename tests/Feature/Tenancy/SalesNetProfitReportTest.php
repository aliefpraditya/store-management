<?php

namespace Tests\Feature\Tenancy;

use App\Enums\ExpenseSource;
use App\Enums\ExpenseStatus;
use App\Enums\UserRole;
use App\Models\CashShift;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Product;
use App\Models\Sale;
use App\Models\Store;
use App\Models\User;
use App\Services\SaleService;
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

    /** Five pieces at 10.000 that cost 6.000 each: 50.000 of sales and a gross profit of 20.000. */
    private function sellFivePieces(): void
    {
        $this->store->run(fn (): Sale => app(SaleService::class)->create($this->shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $this->unitOf($this->brush, 'PCS')->id, 'quantity' => 5]],
            'payments' => [['method' => 'cash', 'amount' => 50000]],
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

        $this->assertEquals(['report' => ['report']], $response->viewData('page')['deferredProps']);
        $response->assertInertia(fn (Assert $page) => $page->where('is_period_cut_back', false)->missing('report'));
    }

    public function test_a_period_without_sales_or_expenses_is_all_zeroes(): void
    {
        $this->assertReport(fn (Assert $report) => $report
            ->where('report.totals', ['net_sales' => '0.00', 'gross_profit' => '0.00', 'expenses_total' => '0.00', 'net_profit' => '0.00', 'net_margin_percent' => '0.0', 'expense_count' => 0])
            ->where('report.days', [])
            ->where('report.categories', []));
    }

    public function test_the_net_profit_is_the_gross_profit_less_the_expenses_that_stand(): void
    {
        $this->sellFivePieces();
        $this->spend('Listrik', 5000);
        $this->spend('Bensin', 3000, daysAgo: 1);
        $this->spend('Listrik', 99999, status: ExpenseStatus::Voided);
        $this->spend('Listrik', 777777, daysAgo: 30);

        $this->assertReport(fn (Assert $report) => $report
            ->where('report.totals', ['net_sales' => '50000.00', 'gross_profit' => '20000.00', 'expenses_total' => '8000.00', 'net_profit' => '12000.00', 'net_margin_percent' => '24.0', 'expense_count' => 2]));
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
                ['date' => today()->subDay()->toDateString(), 'net_sales' => '0.00', 'gross_profit' => '0.00', 'expenses_total' => '3000.00', 'net_profit' => '-3000.00'],
                ['date' => today()->toDateString(), 'net_sales' => '50000.00', 'gross_profit' => '20000.00', 'expenses_total' => '0.00', 'net_profit' => '20000.00'],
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
}
