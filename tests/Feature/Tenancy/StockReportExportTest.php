<?php

namespace Tests\Feature\Tenancy;

use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\DownloadsReportExports;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class StockReportExportTest extends TestCase
{
    use BuildsCashierFixtures, DownloadsReportExports, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_stock_export';

    private Store $store;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_stock_export', 'receipt_prefix' => 'TSE', 'name' => 'Toko Uji']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(string $tab, array $query = []): string
    {
        return route("tenant.reports.stock.{$tab}.export", ['tenant' => $this->store->code, ...$query]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function product(string $name, string $costPrice = '1000', array $attributes = []): Product
    {
        return $this->store->run(fn (): Product => Product::factory()->create(['name' => $name, 'cost_price' => $costPrice, ...$attributes]));
    }

    private function putInStock(Product $product, string $quantity): void
    {
        $this->store->run(fn () => Stock::query()->updateOrInsert(
            ['product_id' => $product->id, 'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->value('id')],
            ['quantity' => $quantity],
        ));
    }

    /**
     * Every row of the file, the heading row first.
     *
     * @return list<list<string|float|null>>
     */
    private function rowsOf(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'stock-export').'.xlsx';
        file_put_contents($path, $this->exportedFileContent($response));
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

    /**
     * What the file says about one product under one heading.
     *
     * @param  list<list<string|float|null>>  $rows
     */
    private function figure(array $rows, string $productName, string $heading): string|float|null
    {
        $productRow = collect($rows)->first(fn (array $row): bool => $row[1] === $productName);

        return $productRow[array_search($heading, $rows[0], true)];
    }

    /**
     * @param  list<list<string|float|null>>  $rows
     * @return list<string>
     */
    private function productNames(array $rows): array
    {
        return array_column(array_slice($rows, 1), 1);
    }

    public function test_only_users_who_may_see_reports_may_download_the_stock_files(): void
    {
        foreach (['positions', 'restock', 'idle', 'movements'] as $tab) {
            $this->actingAs($this->cashier)->post($this->url($tab))->assertForbidden();
        }
    }

    public function test_the_positions_file_lists_every_product_by_name_with_its_stock_and_value(): void
    {
        $this->putInStock($this->product('Kuas', '1000', ['min_stock' => 5]), '10');
        $this->putInStock($this->product('Cat', '2500'), '4');

        $response = $this->downloadExport($this->admin, $this->url('positions'), $this->store);

        $response->assertOk()->assertDownload('Laporan Posisi Stok Toko Uji '.today()->toDateString().'.xlsx');

        $rows = $this->rowsOf($response);

        $this->assertSame(['SKU', 'Barang', 'Kategori', 'Merek', 'Satuan', 'Stok minimum', 'Stok jual', 'Dead stock', 'Retur menunggu', 'Harga beli', 'Nilai stok jual'], $rows[0]);
        $this->assertSame(['Cat', 'Kuas'], $this->productNames($rows));
        $this->assertSame(4.0, $this->figure($rows, 'Cat', 'Stok jual'));
        $this->assertSame(10000.0, $this->figure($rows, 'Cat', 'Nilai stok jual'));
        $this->assertSame(5.0, $this->figure($rows, 'Kuas', 'Stok minimum'));
        $this->assertSame(10000.0, $this->figure($rows, 'Kuas', 'Nilai stok jual'));
    }

    public function test_the_positions_file_follows_the_filters_and_the_order_of_the_screen(): void
    {
        $this->putInStock($this->product('Kuas', '1000'), '10');
        $this->putInStock($this->product('Kuas Besar', '1000'), '30');
        $this->putInStock($this->product('Cat', '2500'), '4');

        $searched = $this->rowsOf($this->downloadExport($this->admin, $this->url('positions', ['search' => 'Kuas']), $this->store));
        $ordered = $this->rowsOf($this->downloadExport($this->admin, $this->url('positions', ['positions_sort' => 'sellable_stock', 'positions_direction' => 'desc']), $this->store));

        $this->assertSame(['Kuas', 'Kuas Besar'], $this->productNames($searched));
        $this->assertSame(['Kuas Besar', 'Kuas', 'Cat'], $this->productNames($ordered));
    }

    public function test_a_file_holds_every_page_however_many_products_there_are(): void
    {
        $this->store->run(function (): void {
            $categoryId = Category::factory()->create()->id;
            $unitCode = Unit::factory()->create()->code;

            foreach (range(1, 205) as $number) {
                Product::factory()->create(['name' => sprintf('Barang %03d', $number), 'category_id' => $categoryId, 'base_unit_code' => $unitCode]);
            }
        });

        $rows = $this->rowsOf($this->downloadExport($this->admin, $this->url('positions'), $this->store));
        $names = $this->productNames($rows);

        $this->assertCount(205, $names);
        $this->assertCount(205, array_unique($names));
        $this->assertSame('Barang 205', end($names));
    }

    public function test_the_idle_file_lists_unsold_stock_with_the_money_it_ties_up(): void
    {
        $brush = $this->product('Kuas', '1000', ['created_at' => now()->subDays(400)]);
        $this->putInStock($brush, '10');

        $paint = $this->product('Cat', '1000', ['created_at' => now()->subDays(400)]);
        $this->putInStock($paint, '10');
        $this->store->run(function () use ($paint): void {
            $sale = Sale::factory()->create(['business_date' => today()->subDays(10)]);
            SaleItem::factory()->create(['sale_id' => $sale->id, 'product_id' => $paint->id]);
        });

        $response = $this->downloadExport($this->admin, $this->url('idle', ['days' => 90]), $this->store);

        $response->assertOk()->assertDownload('Laporan Stok Tidak Terjual Toko Uji '.today()->toDateString().'.xlsx');

        $rows = $this->rowsOf($response);

        $this->assertSame(['Kuas'], $this->productNames($rows));
        $this->assertSame(10000.0, $this->figure($rows, 'Kuas', 'Modal tertahan'));
        $this->assertSame('Belum pernah', $this->figure($rows, 'Kuas', 'Terakhir terjual'));
    }

    public function test_the_restock_file_lists_what_to_buy_and_what_it_costs(): void
    {
        $this->putInStock($this->product('Palu', '2000', ['min_stock' => 20]), '8');
        $this->putInStock($this->product('Cat', '1000'), '100');

        $response = $this->downloadExport($this->admin, $this->url('restock', ['window' => 180, 'cover' => 14]), $this->store);

        $response->assertOk()->assertDownload('Laporan Perputaran Stok Toko Uji '.today()->toDateString().'.xlsx');

        $rows = $this->rowsOf($response);

        $this->assertSame(['Palu'], $this->productNames($rows));
        $this->assertSame(12.0, $this->figure($rows, 'Palu', 'Saran beli'));
        $this->assertSame(24000.0, $this->figure($rows, 'Palu', 'Biaya saran beli'));
    }

    public function test_the_movements_file_balances_from_the_opening_to_the_closing_quantity_of_the_period(): void
    {
        $brush = $this->product('Kuas');
        $this->store->run(function () use ($brush): void {
            $warehouseId = Warehouse::query()->where('code', 'MAIN')->value('id');
            $balance = 0.0;

            foreach ([[StockMovementType::OpeningBalance, 50, '2026-10-01'], [StockMovementType::Sale, -8, '2026-11-12'], [StockMovementType::OpnameAdjustment, 3, '2026-11-14']] as [$type, $quantity, $day]) {
                $balance += $quantity;
                StockMovement::factory()->create(['product_id' => $brush->id, 'warehouse_id' => $warehouseId, 'moved_at' => "{$day} 10:00:00", 'type' => $type, 'quantity' => $quantity, 'balance_after' => $balance]);
            }
        });

        $response = $this->downloadExport($this->admin, $this->url('movements', ['from' => '2026-11-10', 'to' => '2026-11-20']), $this->store);

        $response->assertOk()->assertDownload('Laporan Pergerakan Stok Toko Uji 2026-11-10 - 2026-11-20.xlsx');

        $rows = $this->rowsOf($response);

        $this->assertSame(50.0, $this->figure($rows, 'Kuas', 'Awal periode'));
        $this->assertSame(-8.0, $this->figure($rows, 'Kuas', 'Terjual'));
        $this->assertSame(3.0, $this->figure($rows, 'Kuas', 'Opname'));
        $this->assertSame(45.0, $this->figure($rows, 'Kuas', 'Akhir periode'));
    }
}
