<?php

namespace Tests\Feature\Tenancy;

use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Stock;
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

class ProductExportTest extends TestCase
{
    use BuildsCashierFixtures, DownloadsReportExports, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_product_export';

    private Store $store;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_product_export', 'receipt_prefix' => 'TPE', 'name' => 'Toko Uji']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(array $query = []): string
    {
        return route('tenant.products.export', ['tenant' => $this->store->code, ...$query]);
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
     * @param  array<string, mixed>  $attributes
     */
    private function addUnit(Product $product, string $unitCode, array $attributes = []): ProductUnit
    {
        return $this->store->run(function () use ($product, $unitCode, $attributes): ProductUnit {
            Unit::query()->firstOrCreate(['code' => $unitCode], ['name' => $unitCode]);

            return ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => $unitCode, ...$attributes]);
        });
    }

    /**
     * Every row of the file by sheet, the heading row first.
     *
     * @return array<string, list<list<string|float|null>>>
     */
    private function sheetsOf(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'product-export').'.xlsx';
        file_put_contents($path, $this->exportedFileContent($response));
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
     * @param  list<list<string|float|null>>  $rows
     * @return list<string>
     */
    private function productNames(array $rows): array
    {
        return array_column(array_slice($rows, 1), 1);
    }

    /**
     * What a sheet says about one row (found by its name) under one heading.
     *
     * @param  list<list<string|float|null>>  $rows
     */
    private function figure(array $rows, string $name, string $heading, int $occurrence = 0): string|float|null
    {
        $matching = array_values(array_filter($rows, fn (array $row): bool => $row[1] === $name));

        return $matching[$occurrence][array_search($heading, $rows[0], true)];
    }

    public function test_only_users_who_may_manage_items_may_download_the_file(): void
    {
        $this->actingAs($this->cashier)->post($this->url())->assertForbidden();
    }

    public function test_the_item_list_gives_the_address_of_its_file(): void
    {
        $this->actingAs($this->admin)->get(route('tenant.products.index', ['tenant' => $this->store->code]))
            ->assertInertia(fn ($page) => $page->where('export_url', $this->url()));
    }

    public function test_the_file_has_a_sheet_of_items_with_their_stock_and_a_sheet_of_units_with_their_prices(): void
    {
        $brandId = $this->store->run(fn (): int => Brand::factory()->create(['name' => 'Kuas Pro'])->id);
        $brush = $this->product('Kuas', '6000', ['min_stock' => 5, 'barcode' => '0123456789012', 'brand_id' => $brandId]);
        $this->putInStock($brush, '10');
        $this->product('Cat', '2500', ['is_active' => false, 'is_damaged_goods' => true]);

        $response = $this->downloadExport($this->admin, $this->url(), $this->store);

        $response->assertOk()->assertDownload('Daftar Barang Toko Uji '.today()->toDateString().'.xlsx');

        $sheets = $this->sheetsOf($response);
        $items = $sheets['Barang'];

        $this->assertSame(['Barang', 'Satuan & Harga'], array_keys($sheets));
        $this->assertSame(['SKU', 'Barang', 'Kategori', 'Merek', 'Barcode', 'Satuan', 'Stok minimum', 'Stok jual', 'Dead stock', 'Retur menunggu', 'Harga beli', 'Satuan jual', 'Harga jual', 'Status', 'Kondisi'], $items[0]);
        $this->assertSame(['Kuas', 'Cat'], $this->productNames($items), 'The file follows the screen: active items first, the inactive one after them.');
        $this->assertSame('Kuas Pro', $this->figure($items, 'Kuas', 'Merek'));
        $this->assertSame('0123456789012', $this->figure($items, 'Kuas', 'Barcode'));
        $this->assertSame(5.0, $this->figure($items, 'Kuas', 'Stok minimum'));
        $this->assertSame(10.0, $this->figure($items, 'Kuas', 'Stok jual'));
        $this->assertSame(6000.0, $this->figure($items, 'Kuas', 'Harga beli'));
        $this->assertSame('Aktif', $this->figure($items, 'Kuas', 'Status'));
        $this->assertSame('Nonaktif', $this->figure($items, 'Cat', 'Status'));
        $this->assertSame('DG (barang rusak)', $this->figure($items, 'Cat', 'Kondisi'));
    }

    public function test_an_item_shows_the_unit_and_price_it_is_sold_in_by_default(): void
    {
        $brush = $this->product('Kuas');
        $this->addUnit($brush, 'PCS', ['selling_price' => 10000, 'is_default_sale' => true]);

        $items = $this->sheetsOf($this->downloadExport($this->admin, $this->url(), $this->store))['Barang'];

        $this->assertSame('PCS', $this->figure($items, 'Kuas', 'Satuan jual'));
        $this->assertSame(10000.0, $this->figure($items, 'Kuas', 'Harga jual'));
    }

    public function test_every_unit_of_an_item_is_a_row_of_its_own_with_its_conversion_and_prices(): void
    {
        $brush = $this->product('Kuas');
        $this->addUnit($brush, 'PCS', ['sort_order' => 0, 'conversion_factor' => 1, 'cost_price' => 6000, 'selling_price' => 10000]);
        $this->addUnit($brush, 'DUS', ['sort_order' => 1, 'is_base' => false, 'is_default_sale' => false, 'conversion_factor' => 12, 'cost_price' => 72000, 'selling_price' => 0, 'is_sellable' => false]);

        $units = $this->sheetsOf($this->downloadExport($this->admin, $this->url(), $this->store))['Satuan & Harga'];

        $this->assertSame(['SKU', 'Barang', 'Satuan', 'Isi (satuan dasar)', 'Harga beli', 'Harga jual', 'Dijual'], $units[0]);
        // A whole number is read back as an integer, so the rows are compared by value.
        $this->assertEquals([$brush->sku, 'Kuas', 'PCS', 1, 6000, 10000, 'Ya'], $units[1]);
        $this->assertEquals([$brush->sku, 'Kuas', 'DUS', 12, 72000, null, 'Tidak'], $units[2]);
        $this->assertCount(3, $units);
    }

    public function test_the_file_follows_the_search_the_filters_and_the_order_of_the_screen(): void
    {
        $paintCategory = $this->store->run(fn (): Category => Category::factory()->create(['name' => 'Cat Tembok']));
        $this->product('Kuas', '1000');
        $this->product('Kuas Besar', '3000');
        $this->product('Cat Putih', '2000', ['category_id' => $paintCategory->id]);
        $this->product('Cat Lama', '500', ['category_id' => $paintCategory->id, 'is_active' => false]);

        $searched = $this->sheetsOf($this->downloadExport($this->admin, $this->url(['search' => 'Kuas']), $this->store))['Barang'];
        $inCategory = $this->sheetsOf($this->downloadExport($this->admin, $this->url(['category' => $paintCategory->id, 'status' => 'active']), $this->store))['Barang'];
        $ordered = $this->sheetsOf($this->downloadExport($this->admin, $this->url(['sort' => 'cost_price', 'direction' => 'desc']), $this->store))['Barang'];

        $this->assertSame(['Kuas', 'Kuas Besar'], $this->productNames($searched));
        $this->assertSame(['Cat Putih'], $this->productNames($inCategory));
        $this->assertSame(['Kuas Besar', 'Cat Putih', 'Kuas', 'Cat Lama'], $this->productNames($ordered));
    }

    public function test_a_file_holds_every_page_however_many_items_there_are(): void
    {
        $this->store->run(function (): void {
            $categoryId = Category::factory()->create()->id;
            $unitCode = Unit::factory()->create()->code;

            foreach (range(1, 205) as $number) {
                Product::factory()->create(['name' => sprintf('Barang %03d', $number), 'category_id' => $categoryId, 'base_unit_code' => $unitCode]);
            }
        });

        $items = $this->sheetsOf($this->downloadExport($this->admin, $this->url(), $this->store))['Barang'];
        $names = $this->productNames($items);

        $this->assertCount(205, $names);
        $this->assertCount(205, array_unique($names));
        $this->assertSame('Barang 205', end($names));
    }
}
