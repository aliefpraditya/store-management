<?php

namespace Tests\Feature\Central;

use App\Enums\ExpenseSource;
use App\Enums\StoreStatus;
use App\Models\Expense;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class CrossStoreReportTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_cross_report_alfa';

    private const SECOND_STORE_DATABASE = 'store_test_cross_report_beta';

    private Store $alfa;

    private Store $beta;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alfa = $this->prepareStoreDatabase(['name' => 'Alfa', 'code' => 'cross_alfa']);
        $this->beta = $this->prepareStoreDatabase(['name' => 'Beta', 'code' => 'cross_beta'], self::SECOND_STORE_DATABASE);
        $this->superAdmin = User::factory()->create(['is_super_admin' => true]);
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(string $name = 'central.reports.index', array $query = []): string
    {
        return route($name, ['from' => today()->subDays(6)->toDateString(), 'to' => today()->toDateString(), ...$query]);
    }

    /** A completed receipt of `$total` whose goods cost `$cost`, and an expense of `$expense`, in one store. */
    private function trade(Store $store, int $total, int $cost, int $expense): void
    {
        $store->run(function () use ($total, $cost, $expense): void {
            $sale = Sale::factory()->create(['total' => $total, 'subtotal' => $total, 'paid_total' => $total]);
            SaleItem::factory()->create(['sale_id' => $sale->id, 'unit_price' => $total, 'subtotal' => $total, 'cost_total' => $cost]);
            Expense::factory()->create(['amount' => $expense, 'source' => ExpenseSource::Other]);
        });
    }

    private function loaded(callable $assertions): void
    {
        $this->actingAs($this->superAdmin)->get($this->url())->assertOk()
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $assertions($reload)));
    }

    /**
     * @return list<list<string|float|null>>
     */
    private function rowsOf(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'cross-export').'.xlsx';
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

    public function test_only_a_super_admin_may_open_the_report(): void
    {
        $this->get($this->url())->assertRedirect(route('login'));
        $this->actingAs(User::factory()->create())->get($this->url())->assertForbidden();
        $this->actingAs(User::factory()->create())->get($this->url('central.reports.export'))->assertForbidden();

        $this->actingAs($this->superAdmin)->get($this->url())->assertOk()->assertInertia(fn (Assert $page) => $page->component('Central/Reports/Index'));
    }

    public function test_every_store_has_its_own_figures_and_the_totals_add_them_up(): void
    {
        $this->trade($this->alfa, 100000, 60000, 10000);
        $this->trade($this->beta, 50000, 30000, 5000);

        $this->loaded(fn (Assert $reload) => $reload
            ->has('report.stores', 2)
            ->where('report.stores.0.name', 'Alfa')
            ->where('report.stores.0.figures.net_total', '100000.00')
            ->where('report.stores.0.figures.receipt_count', 1)
            ->where('report.stores.0.figures.gross_profit', '40000.00')
            ->where('report.stores.0.figures.expenses_total', '10000.00')
            ->where('report.stores.0.figures.net_profit', '30000.00')
            ->where('report.stores.1.name', 'Beta')
            ->where('report.stores.1.figures.net_total', '50000.00')
            ->where('report.stores.1.figures.net_profit', '15000.00')
            ->where('report.totals.net_total', '150000.00')
            ->where('report.totals.receipt_count', 2)
            ->where('report.totals.gross_profit', '60000.00')
            ->where('report.totals.expenses_total', '15000.00')
            ->where('report.totals.net_profit', '45000.00')
            ->where('report.margin_percent', '40.0')
            ->where('report.unreachable_count', 0));
    }

    public function test_a_store_does_not_get_the_days_of_the_store_before_it(): void
    {
        $this->trade($this->alfa, 100000, 60000, 0);

        $this->loaded(fn (Assert $reload) => $reload
            ->where('report.stores.0.figures.net_total', '100000.00')
            ->where('report.stores.1.figures.net_total', '0.00')
            ->where('report.stores.1.figures.receipt_count', 0));
    }

    public function test_each_store_links_to_its_own_sales_report_on_the_same_period(): void
    {
        $this->loaded(fn (Assert $reload) => $reload->where('report.stores.0.sales_report_url', route('tenant.reports.sales', [
            'tenant' => 'cross_alfa', 'from' => today()->subDays(6)->toDateString(), 'to' => today()->toDateString(),
        ])));
    }

    public function test_a_store_still_being_set_up_is_not_listed_and_an_unreachable_one_stays_out_of_the_totals(): void
    {
        $this->trade($this->alfa, 100000, 60000, 0);
        Store::factory()->create(['name' => 'Gamma', 'code' => 'cross_gamma', 'db_name' => 'store_cross_gamma', 'status' => StoreStatus::Provisioning]);
        Store::factory()->create(['name' => 'Delta', 'code' => 'cross_delta', 'db_name' => 'store_cross_delta_missing_database']);

        $this->loaded(fn (Assert $reload) => $reload
            ->has('report.stores', 3)
            ->where('report.stores.0.name', 'Alfa')
            ->where('report.stores.2.name', 'Delta')
            ->where('report.stores.2.figures', null)
            ->where('report.unreachable_count', 1)
            ->where('report.totals.net_total', '100000.00'));
    }

    public function test_the_export_has_a_row_per_store_and_the_totals(): void
    {
        $this->trade($this->alfa, 100000, 60000, 10000);
        $this->trade($this->beta, 50000, 30000, 5000);

        $response = $this->actingAs($this->superAdmin)->get($this->url('central.reports.export'))->assertOk();
        $rows = $this->rowsOf($response);

        $this->assertStringContainsString('Laporan Gabungan Semua Toko', $response->headers->get('content-disposition'));
        $this->assertEquals(['Toko', 'Penjualan kotor', 'Retur', 'Penjualan bersih', 'Nota', 'Laba kotor', 'Selisih stok', 'Pengeluaran', 'Laba bersih'], $rows[0]);
        $this->assertEquals(['Alfa', 100000, 0, 100000, 1, 40000, 0, 10000, 30000], $rows[1]);
        $this->assertEquals(['Jumlah', 150000, 0, 150000, 2, 60000, 0, 15000, 45000], $rows[3]);
    }
}
