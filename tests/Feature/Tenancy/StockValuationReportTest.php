<?php

namespace Tests\Feature\Tenancy;

use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Enums\WarehouseType;
use App\Models\Category;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockLayers\LayerCost;
use App\Services\StockLayers\StockLayerHint;
use App\Services\StockService;
use App\Services\StockValuationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class StockValuationReportTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_stock_valuation';

    private Store $store;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_stock_valuation', 'receipt_prefix' => 'TSV', 'name' => 'Toko Uji']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(array $query = []): string
    {
        return route('tenant.reports.stock.valuation', ['tenant' => $this->store->code, ...$query]);
    }

    private function layersUrl(Product $product, array $query = []): string
    {
        return route('tenant.reports.stock.valuation.layers', ['tenant' => $this->store->code, 'product' => $product->id, ...$query]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(string $name, array $attributes = []): Product
    {
        return $this->store->run(fn (): Product => Product::factory()->create(['name' => $name, ...$attributes]));
    }

    /** Goods come onto a shelf (the main one unless another is given) at a known cost per base unit. */
    private function receive(Product $product, string $quantity, string $purchaseCost, string $freightCost = '0', bool $isEstimated = false, ?Warehouse $warehouse = null): void
    {
        $this->store->run(fn () => app(StockService::class)->record(
            $product->id,
            ($warehouse ?? $this->mainWarehouse())->id,
            StockMovementType::OpeningBalance,
            $quantity,
            layerHint: StockLayerHint::cost(new LayerCost($purchaseCost, $freightCost, $isEstimated)),
        ));
    }

    private function sell(Product $product, string $quantity): void
    {
        $this->store->run(fn () => app(StockService::class)->record($product->id, $this->mainWarehouse()->id, StockMovementType::Sale, '-'.$quantity));
    }

    /** Stock that no layer holds: written straight to the shelf, as a layer that went missing would leave it. */
    private function putInStockWithoutLayer(Product $product, string $quantity): void
    {
        $this->store->run(fn () => Stock::query()->updateOrInsert(
            ['product_id' => $product->id, 'warehouse_id' => $this->mainWarehouse()->id],
            ['quantity' => $quantity],
        ));
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function exportUrl(array $query = []): string
    {
        return route('tenant.reports.stock.valuation.export', ['tenant' => $this->store->code, ...$query]);
    }

    /**
     * The rows of every sheet of the file, by the name of the sheet, the heading row first.
     *
     * @return array<string, list<list<string|float|null>>>
     */
    private function sheetsOf(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'valuation-export').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $reader = new XlsxReader;
        $reader->open($path);
        $sheets = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $sheets[$sheet->getName()][] = $row->toArray();
            }
        }

        $reader->close();
        unlink($path);

        return $sheets;
    }

    /**
     * @param  list<list<string|float|null>>  $summaryRows
     */
    private function summaryFigure(array $summaryRows, string $labelStart): float
    {
        return $summaryRows[array_search(true, array_map(fn (array $row): bool => str_starts_with((string) $row[0], $labelStart), $summaryRows), true)][1];
    }

    private function deadStockWarehouse(): Warehouse
    {
        return $this->store->run(fn (): Warehouse => Warehouse::query()->firstOrCreate(['code' => 'DEAD'], ['name' => 'Dead Stock', 'type' => WarehouseType::DeadStock, 'is_active' => true]));
    }

    /**
     * @param  callable(Assert): mixed  $assertions  Run once the deferred parts have loaded.
     * @param  array<string, string|int>  $query
     */
    private function assertReport(callable $assertions, array $query = []): void
    {
        $this->actingAs($this->admin)->get($this->url($query))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Reports/StockValuation')
            ->loadDeferredProps(fn (Assert $reload) => $assertions($reload)));
    }

    public function test_only_users_who_may_see_reports_may_open_the_valuation_the_layers_and_the_export(): void
    {
        $product = $this->product('Semen');

        $this->actingAs($this->cashier)->get($this->url())->assertForbidden();
        $this->actingAs($this->cashier)->get($this->layersUrl($product))->assertForbidden();
        $this->actingAs($this->cashier)->get($this->exportUrl())->assertForbidden();
    }

    public function test_the_summary_and_the_table_load_in_groups_of_their_own(): void
    {
        $response = $this->actingAs($this->admin)->get($this->url())->assertOk();

        $this->assertEquals(['summary' => ['summary'], 'products' => ['products']], $response->viewData('page')['deferredProps']);
    }

    public function test_a_store_without_stock_has_a_summary_of_zeroes_and_an_empty_table(): void
    {
        $this->assertReport(fn (Assert $report) => $report
            ->where('summary.total_value', '0.00')
            ->where('summary.products_count', 0)
            ->where('summary.layers_count', 0)
            ->where('summary.mismatched_products_count', 0)
            ->where('products.total', 0));
    }

    public function test_the_value_is_what_is_left_of_each_layer_at_its_cost_with_the_purchase_price_and_freight_apart(): void
    {
        $cement = $this->product('Semen');
        $this->receive($cement, '10', '1000', '100');
        $this->receive($cement, '5', '2000', '0', isEstimated: true);

        $this->assertReport(fn (Assert $report) => $report
            ->where('summary.total_value', '21000.00')
            ->where('summary.purchase_value', '20000.00')
            ->where('summary.freight_value', '1000.00')
            ->where('summary.estimated_value', '10000.00')
            ->where('summary.products_count', 1)
            ->where('summary.layers_count', 2)
            ->where('summary.mismatched_products_count', 0));
    }

    public function test_goods_sold_leave_the_oldest_layer_first_so_the_value_that_is_left_is_the_newer_cost(): void
    {
        $cement = $this->product('Semen');
        $this->receive($cement, '10', '1000');
        $this->receive($cement, '5', '2000');

        $this->sell($cement, '12');

        $this->assertReport(fn (Assert $report) => $report
            ->where('summary.total_value', '6000.00')
            ->where('summary.layers_count', 1)
            ->where('products.data.0.layer_quantity', '3.000')
            ->where('products.data.0.stock_quantity', '3.000')
            ->where('products.data.0.average_cost', '2000.00')
            ->where('products.data.0.layer_value', '6000.00')
            ->where('products.data.0.has_mismatch', false));
    }

    public function test_the_value_is_split_by_the_kind_of_warehouse(): void
    {
        $cement = $this->product('Semen');
        $this->receive($cement, '10', '1000');
        $this->receive($cement, '4', '500', warehouse: $this->deadStockWarehouse());

        $this->assertReport(fn (Assert $report) => $report
            ->where('summary.total_value', '12000.00')
            ->where('summary.sellable_value', '10000.00')
            ->where('summary.dead_stock_value', '2000.00')
            ->where('summary.returns_value', '0.00'));
    }

    public function test_a_product_whose_stock_no_layer_holds_is_flagged_and_counted(): void
    {
        $cement = $this->product('Semen');
        $this->receive($cement, '10', '1000');
        $nails = $this->product('Paku');
        $this->putInStockWithoutLayer($nails, '7');

        $this->assertReport(fn (Assert $report) => $report
            ->where('summary.mismatched_products_count', 1)
            ->where('summary.total_value', '10000.00')
            ->where('products.total', 2)
            ->where('products.data', fn ($rows) => collect($rows)->firstWhere('name', 'Paku')['has_mismatch'] === true
                && collect($rows)->firstWhere('name', 'Paku')['layer_quantity'] === '0.000'
                && collect($rows)->firstWhere('name', 'Paku')['stock_quantity'] === '7.000'
                && collect($rows)->firstWhere('name', 'Semen')['has_mismatch'] === false));
    }

    public function test_the_table_can_be_narrowed_to_the_estimated_and_the_mismatched(): void
    {
        $cement = $this->product('Semen');
        $this->receive($cement, '10', '1000');
        $rope = $this->product('Tali');
        $this->receive($rope, '3', '500', isEstimated: true);
        $nails = $this->product('Paku');
        $this->putInStockWithoutLayer($nails, '7');

        $this->assertReport(fn (Assert $report) => $report->where('products.total', 1)->where('products.data.0.name', 'Tali')->where('products.data.0.is_cost_estimated', true), ['filter' => 'estimated']);
        $this->assertReport(fn (Assert $report) => $report->where('products.total', 1)->where('products.data.0.name', 'Paku'), ['filter' => 'mismatched']);
        $this->assertReport(fn (Assert $report) => $report->where('products.total', 3), ['filter' => 'nonsense']);
    }

    public function test_the_table_can_be_searched_and_narrowed_to_a_category_and_ordered(): void
    {
        [$tools, $paint] = $this->store->run(fn (): array => [Category::factory()->create(['name' => 'Alat'])->id, Category::factory()->create(['name' => 'Cat'])->id]);
        $this->receive($this->product('Kuas', ['category_id' => $tools]), '10', '1000');
        $this->receive($this->product('Cat tembok', ['category_id' => $paint]), '2', '50000');
        $this->receive($this->product('Cat besi', ['category_id' => $paint]), '1', '30000');

        $this->assertReport(fn (Assert $report) => $report->where('products.total', 1)->where('products.data.0.name', 'Kuas'), ['search' => 'kuas']);
        $this->assertReport(fn (Assert $report) => $report->where('products.total', 2), ['category' => $paint]);
        $this->assertReport(fn (Assert $report) => $report
            ->where('products.sort', 'layer_value')
            ->where('products.direction', 'desc')
            ->where('products.data.0.name', 'Cat tembok')
            ->where('products.data.1.name', 'Cat besi')
            ->where('products.data.2.name', 'Kuas'), ['products_sort' => 'layer_value']);
        $this->assertReport(fn (Assert $report) => $report->where('products.sort', 'name')->where('products.data.0.name', 'Cat besi'), ['products_sort' => 'not_a_column']);
    }

    public function test_the_layers_of_a_product_are_listed_oldest_first_and_used_up_ones_only_when_asked_for(): void
    {
        $cement = $this->product('Semen');
        $this->receive($cement, '10', '1000', '100');
        $this->receive($cement, '5', '2000', '0', isEstimated: true);
        $this->sell($cement, '10');

        $this->actingAs($this->admin)->get($this->layersUrl($cement))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Reports/StockLayers')
            ->where('product.name', 'Semen')
            ->where('product.layer_quantity', '5.000')
            ->where('product.layer_value', '10000.00')
            ->where('product.estimated_value', '10000.00')
            ->where('product.average_cost', '2000.00')
            ->has('layers.data', 1)
            ->where('layers.data.0.remaining_quantity', '5.000')
            ->where('layers.data.0.original_quantity', '5.000')
            ->where('layers.data.0.unit_cost', '2000.0000')
            ->where('layers.data.0.remaining_value', '10000.00')
            ->where('layers.data.0.is_cost_estimated', true)
            ->where('layers.data.0.source', 'Stok awal')
            ->where('is_including_used_up', false));

        $this->actingAs($this->admin)->get($this->layersUrl($cement, ['include_used_up' => 1]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('layers.data', 2)
            ->where('layers.data.0.remaining_quantity', '0.000')
            ->where('layers.data.0.freight_cost', '100.0000')
            ->where('layers.data.1.remaining_quantity', '5.000')
            ->where('is_including_used_up', true));
    }

    public function test_the_layers_page_shows_in_which_warehouse_the_stock_and_the_layers_differ(): void
    {
        $cement = $this->product('Semen');
        $this->receive($cement, '10', '1000');
        $this->store->run(fn () => Stock::query()->where('product_id', $cement->id)->update(['quantity' => '8']));

        $this->actingAs($this->admin)->get($this->layersUrl($cement))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('product.warehouses', 1)
            ->where('product.warehouses.0.stock_quantity', '8.000')
            ->where('product.warehouses.0.layer_quantity', '10.000')
            ->where('product.warehouses.0.is_mismatch', true));
    }

    public function test_the_stock_report_tabs_link_to_the_valuation(): void
    {
        $this->actingAs($this->admin)->get($this->url())->assertInertia(fn (Assert $page) => $page
            ->where('store.stock_valuation_url', $this->url()));
    }

    public function test_the_export_has_a_summary_sheet_and_a_row_per_product_with_the_total_worth(): void
    {
        $cement = $this->product('Semen', ['sku' => 'SMN-1']);
        $this->receive($cement, '10', '1000', '100');
        $rope = $this->product('Tali');
        $this->receive($rope, '3', '500', isEstimated: true);

        $response = $this->actingAs($this->admin)->get($this->exportUrl());
        $response->assertOk()->assertDownload('Laporan Nilai Persediaan Toko Uji '.today()->toDateString().'.xlsx');
        $sheets = $this->sheetsOf($response);

        $this->assertSame(['Ringkasan', 'Per barang'], array_keys($sheets));
        $this->assertSame(['Keterangan', 'Nilai'], $sheets['Ringkasan'][0]);
        $this->assertSame(12500.0, $this->summaryFigure($sheets['Ringkasan'], 'Nilai persediaan'));
        $this->assertSame(1500.0, $this->summaryFigure($sheets['Ringkasan'], 'Modal estimasi'));
        $this->assertSame(2.0, $this->summaryFigure($sheets['Ringkasan'], 'Jumlah layer'));

        [$headings, $semen, $tali, $totals] = $sheets['Per barang'];
        $this->assertSame(['SKU', 'Barang', 'Kategori', 'Satuan', 'Isi layer', 'Stok', 'Modal rata-rata', 'Nilai', 'Layer tertua', 'Sebagian estimasi', 'Layer tidak cocok'], $headings);
        $this->assertSame(['SMN-1', 'Semen'], array_slice($semen, 0, 2));
        $this->assertEquals([10, 10, 1100, 11000, today()->toDateString(), '', ''], array_slice($semen, 4));
        $this->assertSame('Tali', $tali[1]);
        $this->assertSame('Ya', $tali[9]);
        $this->assertEquals(['Jumlah', 12500], [$totals[0], $totals[7]]);
    }

    public function test_the_export_takes_the_filters_and_the_order_of_the_screen_and_totals_only_what_it_lists(): void
    {
        $this->receive($this->product('Kuas'), '10', '1000');
        $this->receive($this->product('Cat tembok'), '2', '50000');
        $this->receive($this->product('Cat besi'), '1', '30000');
        $this->putInStockWithoutLayer($this->product('Paku'), '7');

        $searched = $this->sheetsOf($this->actingAs($this->admin)->get($this->exportUrl(['search' => 'cat', 'products_sort' => 'layer_value'])))['Per barang'];
        $this->assertSame(['Cat tembok', 'Cat besi'], array_column(array_slice($searched, 1, 2), 1));
        $this->assertCount(4, $searched);
        $this->assertEquals(130000, end($searched)[7]);

        $mismatched = $this->sheetsOf($this->actingAs($this->admin)->get($this->exportUrl(['filter' => 'mismatched'])))['Per barang'];
        $this->assertSame('Paku', $mismatched[1][1]);
        $this->assertSame('Ya', $mismatched[1][10]);
        $this->assertEquals([0, 7], array_slice($mismatched[1], 4, 2));
        $this->assertEquals(0, end($mismatched)[7]);

        $whole = $this->sheetsOf($this->actingAs($this->admin)->get($this->exportUrl()));
        $this->assertSame(1.0, $this->summaryFigure($whole['Ringkasan'], 'Barang dengan layer tidak cocok'));
        $this->assertSame(140000.0, $this->summaryFigure($whole['Ringkasan'], 'Nilai persediaan'));
    }

    public function test_the_export_holds_every_page_however_many_products_there_are(): void
    {
        $this->store->run(function (): void {
            $warehouseId = $this->mainWarehouse()->id;
            $categoryId = Category::factory()->create()->id;
            $unitCode = Unit::factory()->create()->code;
            $stocks = [];

            foreach (range(1, 205) as $number) {
                $product = Product::factory()->create(['name' => sprintf('Barang %03d', $number), 'category_id' => $categoryId, 'base_unit_code' => $unitCode]);
                $stocks[] = ['product_id' => $product->id, 'warehouse_id' => $warehouseId, 'quantity' => 1];
            }

            Stock::query()->insert($stocks);
        });

        $names = array_column(array_slice($this->sheetsOf($this->actingAs($this->admin)->get($this->exportUrl()))['Per barang'], 1, 205), 1);

        $this->assertCount(205, array_unique($names));
        $this->assertSame('Barang 205', end($names));
    }

    /**
     * Cement with a history on four past days: 10 at 1.000 come in five days ago, 5 at 2.000 four days ago, 12 are sold three days
     * ago (the oldest layer first) and that sale is voided two days ago, which puts the goods back where they came from.
     */
    private function cementWithHistory(): Product
    {
        $cement = $this->product('Semen');
        $warehouse = $this->mainWarehouse();
        $today = CarbonImmutable::today();
        $at = fn (int $daysAgo) => $this->travelTo($today->subDays($daysAgo)->setTime(10, 0));

        $at(5);
        $this->receive($cement, '10', '1000');
        $at(4);
        $this->receive($cement, '5', '2000');
        $at(3);
        $sale = $this->store->run(fn () => app(StockService::class)->record($cement->id, $warehouse->id, StockMovementType::Sale, '-12'));
        $at(2);
        $this->store->run(fn () => app(StockService::class)->record($cement->id, $warehouse->id, StockMovementType::SaleVoid, '12', layerHint: StockLayerHint::restoring($sale->id)));
        $this->travelBack();

        return $cement;
    }

    private function dayAgo(int $daysAgo): string
    {
        return CarbonImmutable::today()->subDays($daysAgo)->toDateString();
    }

    public function test_a_past_day_is_valued_from_what_the_layers_held_at_the_end_of_it(): void
    {
        $this->cementWithHistory();

        foreach ([5 => '10000.00', 4 => '20000.00', 3 => '6000.00', 2 => '20000.00'] as $daysAgo => $value) {
            $this->assertReport(fn (Assert $report) => $report
                ->where('summary.total_value', $value)
                ->where('summary.mismatched_products_count', 0)
                ->where('products.data.0.layer_value', $value), ['as_of' => $this->dayAgo($daysAgo)]);
        }

        $this->assertReport(fn (Assert $report) => $report->where('summary.total_value', '20000.00'));

        $this->actingAs($this->admin)->get($this->url(['as_of' => $this->dayAgo(3)]))->assertInertia(fn (Assert $page) => $page
            ->where('filters.as_of', $this->dayAgo(3)));
    }

    public function test_a_past_day_reads_the_stock_from_the_ledger_of_that_day(): void
    {
        $this->cementWithHistory();

        $this->assertReport(fn (Assert $report) => $report
            ->where('products.data.0.layer_quantity', '3.000')
            ->where('products.data.0.stock_quantity', '3.000')
            ->where('products.data.0.average_cost', '2000.00')
            ->where('products.data.0.has_mismatch', false), ['as_of' => $this->dayAgo(3)]);
    }

    public function test_a_day_before_the_first_layer_is_worth_nothing_and_says_where_the_layers_begin(): void
    {
        $this->cementWithHistory();

        $this->assertReport(fn (Assert $report) => $report
            ->where('summary.total_value', '0.00')
            ->where('products.total', 0), ['as_of' => $this->dayAgo(6)]);

        $this->actingAs($this->admin)->get($this->url(['as_of' => $this->dayAgo(6)]))->assertInertia(fn (Assert $page) => $page
            ->where('first_layer_on', $this->dayAgo(5)));
    }

    public function test_the_worth_of_a_day_still_to_come_is_the_worth_of_now(): void
    {
        $this->cementWithHistory();

        $worth = fn (?CarbonImmutable $day): array => $this->store->run(fn (): array => app(StockValuationService::class)->summary($day));

        $this->assertSame($worth(null), $worth(CarbonImmutable::tomorrow()));
    }

    public function test_today_and_a_day_that_is_not_a_day_mean_now(): void
    {
        foreach ([CarbonImmutable::today()->toDateString(), '2026-02-30', 'kemarin'] as $asOf) {
            $this->actingAs($this->admin)->get($this->url(['as_of' => $asOf]))->assertInertia(fn (Assert $page) => $page
                ->where('filters.as_of', null)
                ->where('first_layer_on', null));
        }
    }

    public function test_the_layers_of_a_product_can_be_seen_as_they_stood_on_a_past_day(): void
    {
        $cement = $this->cementWithHistory();

        $this->actingAs($this->admin)->get($this->layersUrl($cement, ['as_of' => $this->dayAgo(3)]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('as_of', $this->dayAgo(3))
            ->where('product.layer_value', '6000.00')
            ->where('product.layer_quantity', '3.000')
            ->has('layers.data', 1)
            ->where('layers.data.0.remaining_quantity', '3.000')
            ->where('urls.valuation', $this->url(['as_of' => $this->dayAgo(3)])));

        $this->actingAs($this->admin)->get($this->layersUrl($cement, ['as_of' => $this->dayAgo(3), 'include_used_up' => 1]))->assertInertia(fn (Assert $page) => $page
            ->has('layers.data', 2)
            ->where('layers.data.0.remaining_quantity', '0.000'));
    }

    public function test_the_export_of_a_past_day_is_named_and_marked_with_the_day(): void
    {
        $this->cementWithHistory();
        $day = $this->dayAgo(3);

        $response = $this->actingAs($this->admin)->get($this->exportUrl(['as_of' => $day]));

        $response->assertOk()->assertDownload('Laporan Nilai Persediaan Toko Uji '.$day.'.xlsx');
        $sheets = $this->sheetsOf($response);
        $this->assertSame($day, $sheets['Ringkasan'][1][1]);
        $this->assertSame(6000.0, $this->summaryFigure($sheets['Ringkasan'], 'Nilai persediaan'));
    }
}
