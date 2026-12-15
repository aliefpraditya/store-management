<?php

namespace Tests\Feature\Tenancy;

use App\Enums\ExpenseSource;
use App\Enums\ExpenseStatus;
use App\Enums\UserRole;
use App\Models\CashShift;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class ExpenseReportTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_expense_report';

    private Store $store;

    private User $admin;

    private User $cashier;

    private CashShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_expense_report', 'receipt_prefix' => 'TER', 'name' => 'Toko Uji']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
        $this->shift = $this->openShiftFor($this->cashier);
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(string $name = 'tenant.reports.expenses', array $query = []): string
    {
        return route($name, ['tenant' => $this->store->code, 'from' => today()->subDays(6)->toDateString(), 'to' => today()->toDateString(), ...$query]);
    }

    private function spend(string $category, int $amount, int $daysAgo = 0, ExpenseSource $source = ExpenseSource::Other, ExpenseStatus $status = ExpenseStatus::Recorded): void
    {
        $this->store->run(fn () => Expense::factory()->create([
            'expense_category_id' => ExpenseCategory::query()->firstOrCreate(['name' => $category], ['is_active' => true])->id,
            'business_date' => today()->subDays($daysAgo)->toDateString(),
            'amount' => $amount,
            'source' => $source,
            'status' => $status,
            'cash_shift_id' => $source === ExpenseSource::Drawer ? $this->shift->id : null,
        ]));
    }

    /**
     * Listrik 300.000 (other) and 50.000 (drawer) today, ATK 20.000 two days ago; and what must not count: a voided ATK expense
     * and one from a month ago.
     */
    private function buildExpenses(): void
    {
        $this->spend('Listrik', 300000);
        $this->spend('Listrik', 50000, source: ExpenseSource::Drawer);
        $this->spend('ATK', 20000, daysAgo: 2);
        $this->spend('ATK', 99999, status: ExpenseStatus::Voided);
        $this->spend('ATK', 70000, daysAgo: 30);
    }

    private function loaded(callable $assertions): void
    {
        $this->actingAs($this->admin)->get($this->url())->assertOk()
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $assertions($reload)));
    }

    /**
     * @return list<list<string|float|null>>
     */
    private function rowsOf(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'expense-export').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $reader = new XlsxReader;
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }

        $reader->close();
        unlink($path);

        return $rows;
    }

    public function test_only_someone_with_the_expense_report_permission_may_open_it(): void
    {
        $this->actingAs($this->cashier)->get($this->url())->assertForbidden();
        $this->actingAs($this->cashier)->get($this->url('tenant.reports.expenses.export'))->assertForbidden();

        $this->actingAs($this->admin)->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page->component('Tenant/Reports/Expenses'));
    }

    public function test_the_figures_count_recorded_expenses_of_the_period_and_tell_the_drawer_from_the_other_sources(): void
    {
        $this->buildExpenses();

        $this->loaded(fn (Assert $reload) => $reload
            ->where('summary.totals', [
                'expense_count' => 3, 'total' => '370000.00', 'drawer_total' => '50000.00', 'other_total' => '320000.00',
                'average' => '123333.33', 'voided_count' => 1, 'voided_total' => '99999.00',
            ]));
    }

    public function test_the_categories_come_biggest_first_with_their_split_and_share(): void
    {
        $this->buildExpenses();

        $this->loaded(fn (Assert $reload) => $reload
            ->has('summary.categories', 2)
            ->where('summary.categories.0.name', 'Listrik')
            ->where('summary.categories.0.expense_count', 2)
            ->where('summary.categories.0.amount', '350000.00')
            ->where('summary.categories.0.drawer_amount', '50000.00')
            ->where('summary.categories.0.other_amount', '300000.00')
            ->where('summary.categories.0.share_percent', '94.6')
            ->where('summary.categories.1.name', 'ATK')
            ->where('summary.categories.1.amount', '20000.00')
            ->where('summary.categories.1.share_percent', '5.4'));
    }

    public function test_the_days_list_only_days_with_an_expense_oldest_first(): void
    {
        $this->buildExpenses();

        $this->loaded(fn (Assert $reload) => $reload
            ->has('summary.days', 2)
            ->where('summary.days.0', ['date' => today()->subDays(2)->toDateString(), 'expense_count' => 1, 'amount' => '20000.00'])
            ->where('summary.days.1', ['date' => today()->toDateString(), 'expense_count' => 2, 'amount' => '350000.00']));
    }

    public function test_the_largest_expenses_come_biggest_first_and_leave_out_the_voided_ones(): void
    {
        $this->buildExpenses();

        $this->loaded(fn (Assert $reload) => $reload
            ->has('largest', 3)
            ->where('largest.0.amount', '300000.00')
            ->where('largest.0.category_name', 'Listrik')
            ->where('largest.1.amount', '50000.00')
            ->where('largest.1.source_label', 'Laci kasir')
            ->where('largest.2.amount', '20000.00'));
    }

    public function test_a_period_without_expenses_says_so_and_still_counts_what_was_voided(): void
    {
        $this->spend('ATK', 99999, status: ExpenseStatus::Voided);

        $this->loaded(fn (Assert $reload) => $reload
            ->where('summary.totals.expense_count', 0)
            ->where('summary.totals.total', '0.00')
            ->where('summary.totals.average', '0.00')
            ->where('summary.totals.voided_count', 1)
            ->has('summary.categories', 0));
    }

    public function test_the_export_holds_the_categories_the_days_and_every_expense(): void
    {
        $this->buildExpenses();

        $response = $this->actingAs($this->admin)->get($this->url('tenant.reports.expenses.export'))->assertOk();
        $rows = $this->rowsOf($response);
        $totalsRows = array_values(array_filter($rows, fn (array $row): bool => $row[0] === 'Jumlah'));

        $this->assertStringContainsString('Laporan Pengeluaran Toko Uji', $response->headers->get('content-disposition'));
        $this->assertContains(['Kategori', 'Jumlah catatan', 'Pengeluaran', 'Dari laci kasir', 'Dari sumber lain', 'Porsi (%)'], $rows);
        $this->assertCount(3, $totalsRows);
        $this->assertEquals(370000, $totalsRows[0][2]);
        $this->assertEquals(370000, $totalsRows[1][2]);
        $this->assertEquals(370000, $totalsRows[2][6]);

        $details = array_values(array_filter($rows, fn (array $row): bool => ($row[2] ?? null) === 'Listrik' && count($row) === 7));
        $this->assertCount(2, $details);
        $this->assertEqualsCanonicalizing([300000, 50000], [$details[0][6], $details[1][6]]);
    }
}
