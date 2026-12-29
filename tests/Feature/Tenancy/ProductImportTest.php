<?php

namespace Tests\Feature\Tenancy;

use App\Enums\ProductImportColumn;
use App\Enums\UserRole;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ProductImportReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class ProductImportTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_product_import';

    private Store $store;

    private User $admin;

    /** @var list<string> */
    private array $createdFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_product_import', 'receipt_prefix' => 'TPI']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);

        $this->store->run(function (): void {
            Unit::query()->create(['code' => 'PCS', 'name' => 'Pieces']);
            Unit::query()->create(['code' => 'DUS', 'name' => 'Dus']);
        });
    }

    protected function tearDown(): void
    {
        gc_collect_cycles();

        foreach ($this->createdFiles as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function url(string $route): string
    {
        return route("tenant.products.import.{$route}", ['tenant' => $this->store->code]);
    }

    /**
     * A one-unit item as the template wants it, unless the test changes a cell.
     *
     * @param  array<string, string|int|float>  $cells  by column key
     * @return array<string, string|int|float>
     */
    private function row(array $cells = []): array
    {
        return [
            'sku' => 'MU0001', 'name' => 'Kuas Cat 2 Inci', 'category' => 'Alat Cat', 'unit' => 'PCS',
            'cost_price' => '6000', 'selling_price' => '10000',
            ...$cells,
        ];
    }

    /**
     * Writes rows (cells by column key) under the template's headings, the way Excel would save them.
     *
     * @param  list<array<string, string|int|float>>  $rows
     * @param  list<string>|null  $headings  the first row as it is, when a test needs it different
     */
    private function sheet(array $rows, ?array $headings = null): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'import').'.xlsx';
        $this->createdFiles[] = $path;

        $columns = ProductImportColumn::cases();
        $writer = new Writer;
        $writer->openToFile($path);
        $writer->addRow(Row::fromValues($headings ?? array_map(fn (ProductImportColumn $column): string => $column->heading(), $columns)));

        foreach ($rows as $cells) {
            $writer->addRow(Row::fromValues(array_map(fn (ProductImportColumn $column): string|int|float => $cells[$column->value] ?? '', $columns)));
        }

        $writer->close();

        return new UploadedFile($path, 'barang.xlsx', null, null, true);
    }

    private function preview(UploadedFile $file, bool $isUpdatingExisting = false): TestResponse
    {
        return $this->actingAs($this->admin)->post($this->url('preview'), ['file' => $file, 'update_existing' => $isUpdatingExisting], ['Accept' => 'application/json']);
    }

    private function import(UploadedFile $file, bool $isUpdatingExisting = false): TestResponse
    {
        return $this->actingAs($this->admin)->post($this->url('store'), ['file' => $file, 'update_existing' => $isUpdatingExisting]);
    }

    private function product(string $sku): ?Product
    {
        return $this->store->run(fn () => Product::query()->with('productUnits')->where('sku', $sku)->first());
    }

    public function test_the_template_has_the_headings_the_instructions_and_the_units_of_the_store(): void
    {
        $this->store->run(fn () => Brand::query()->create(['name' => 'Nippon']));

        $response = $this->actingAs($this->admin)->get($this->url('template'));

        $response->assertOk()->assertDownload('Template Mass Insert Barang.xlsx');

        $path = tempnam(sys_get_temp_dir(), 'template').'.xlsx';
        $this->createdFiles[] = $path;
        file_put_contents($path, $response->streamedContent());

        $reader = new Reader;
        $reader->open($path);
        $sheets = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            $sheets[$sheet->getName()] = array_map(fn (Row $row): array => $row->toArray(), iterator_to_array($sheet->getRowIterator(), false));
        }

        $reader->close();

        $this->assertSame(['Barang', 'Petunjuk', 'Referensi'], array_keys($sheets));
        $this->assertCount(1, $sheets['Barang'], 'The sheet to fill holds headings only, so nothing is imported by mistake.');
        $this->assertSame('SKU *', $sheets['Barang'][0][0]);
        $this->assertSame('Konversi', $sheets['Barang'][0][8]);
        $this->assertContains('DUS', array_column($sheets['Referensi'], 0));
        $this->assertContains('Nippon', array_column($sheets['Referensi'], 3));
    }

    public function test_a_file_is_previewed_without_saving_anything(): void
    {
        $file = $this->sheet([
            $this->row(),
            $this->row(['sku' => 'MU0002', 'name' => 'Lakban', 'category' => 'Perekat', 'brand' => 'Nippon']),
        ]);

        $this->preview($file)
            ->assertOk()
            ->assertJsonPath('data.ready_count', 2)
            ->assertJsonPath('data.existing_count', 0)
            ->assertJsonPath('data.invalid_count', 0)
            ->assertJsonPath('data.new_categories', ['Alat Cat', 'Perekat'])
            ->assertJsonPath('data.new_brands', ['Nippon'])
            ->assertJsonPath('data.sample.0.sku', 'MU0001');

        $this->assertNull($this->product('MU0001'));
        $this->assertSame(0, $this->store->run(fn () => Brand::query()->count()));
    }

    public function test_a_one_unit_item_is_imported(): void
    {
        $this->import($this->sheet([$this->row(['brand' => 'Kuas Pro', 'barcode' => '8991234567890', 'min_stock' => '5', 'status' => 'Nonaktif'])]))
            ->assertRedirect()
            ->assertSessionHas('success', '1 barang masuk lewat Mass Insert.');

        $product = $this->product('MU0001');

        $this->assertSame('Kuas Cat 2 Inci', $product->name);
        $this->assertSame('8991234567890', $product->barcode);
        $this->assertSame('5.000', (string) $product->min_stock);
        $this->assertFalse($product->is_active);
        $this->assertSame('PCS', $product->base_unit_code);
        $this->assertSame('6000.00', (string) $product->cost_price);
        $this->assertSame('Alat Cat', $this->store->run(fn () => $product->category->name));
        $this->assertSame('Kuas Pro', $this->store->run(fn () => $product->brand->name));

        $unit = $product->productUnits->sole();

        $this->assertTrue($unit->is_base);
        $this->assertTrue($unit->is_sellable);
        $this->assertTrue($unit->is_default_sale);
        $this->assertSame('10000.00', (string) $unit->selling_price);
    }

    public function test_a_file_from_the_old_template_still_fills_the_modal(): void
    {
        $headings = array_map(
            fn (ProductImportColumn $column): string => $column === ProductImportColumn::CostPrice ? 'Harga Beli' : $column->heading(),
            ProductImportColumn::cases(),
        );

        $this->import($this->sheet([$this->row()], $headings));

        $this->assertSame('6000.00', (string) $this->product('MU0001')->cost_price);
    }

    public function test_rows_of_one_sku_become_the_units_of_one_item(): void
    {
        $this->import($this->sheet([
            $this->row(['sku' => 'MU0002', 'cost_price' => '4000', 'selling_price' => '6500']),
            ['sku' => 'MU0002', 'unit' => 'DUS', 'conversion_factor' => '12', 'selling_price' => '72000'],
        ]))->assertSessionHas('success', '1 barang masuk lewat Mass Insert.');

        $units = $this->product('MU0002')->productUnits;

        $this->assertSame(['PCS', 'DUS'], $units->pluck('unit_code')->all());
        $this->assertSame('12.000', (string) $units[1]->conversion_factor);
        $this->assertSame('48000.00', (string) $units[1]->cost_price, 'A further unit without a purchase price costs the base price times its content.');
        $this->assertTrue($units[0]->is_default_sale);
        $this->assertFalse($units[1]->is_default_sale);
    }

    public function test_the_default_unit_is_the_first_one_sold_when_the_base_unit_is_not_sold(): void
    {
        $this->import($this->sheet([
            $this->row(['is_sellable' => 'Tidak', 'selling_price' => '']),
            ['sku' => 'MU0001', 'unit' => 'DUS', 'conversion_factor' => '12', 'selling_price' => '110000'],
        ]));

        $units = $this->product('MU0001')->productUnits;

        $this->assertFalse($units[0]->is_sellable);
        $this->assertTrue($units[1]->is_default_sale);
    }

    public function test_an_existing_sku_is_left_alone_and_sending_the_file_twice_is_harmless(): void
    {
        $file = $this->sheet([$this->row()]);

        $this->import($file)->assertSessionHas('success', '1 barang masuk lewat Mass Insert.');

        $this->import($this->sheet([$this->row(['name' => 'Nama baru', 'selling_price' => '99999'])]))
            ->assertSessionHas('error', '0 barang masuk lewat Mass Insert, 1 sudah ada.');

        $product = $this->product('MU0001');

        $this->assertSame('Kuas Cat 2 Inci', $product->name);
        $this->assertSame(1, $this->store->run(fn () => Product::query()->count()));
    }

    public function test_existing_items_are_updated_when_asked_and_the_same_file_a_second_time_changes_nothing(): void
    {
        $this->import($this->sheet([$this->row(['brand' => 'Kenmaster', 'min_stock' => '5']), ['sku' => 'MU0001', 'unit' => 'DUS', 'conversion_factor' => '12', 'cost_price' => '70000', 'selling_price' => '110000']]));
        $versionBefore = $this->product('MU0001')->version;

        $changeFile = fn () => $this->sheet([$this->row(['name' => 'Kuas Cat 3 Inci', 'selling_price' => '12500', 'barcode' => '8991234', 'status' => 'Nonaktif']), ['sku' => 'MU0001', 'unit' => 'DUS', 'selling_price' => '125000']]);

        $this->preview($changeFile(), true)->assertOk()
            ->assertJsonPath('data.ready_count', 0)
            ->assertJsonPath('data.update_count', 1)
            ->assertJsonPath('data.update_sample.0.sku', 'MU0001')
            ->assertJsonPath('data.update_sample.0.changes', 'Nama, Barcode, Status, Harga Jual PCS, Harga Jual DUS');

        $this->import($changeFile(), true)->assertSessionHas('success', '0 barang masuk lewat Mass Insert, 1 diperbarui.');

        $product = $this->product('MU0001');
        $units = $product->productUnits->keyBy('unit_code');

        $this->assertSame(['Kuas Cat 3 Inci', '8991234', false], [$product->name, $product->barcode, $product->is_active]);
        $this->assertSame(['12500.00', '6000.00', '125000.00', '70000.00'], [(string) $units['PCS']->selling_price, (string) $units['PCS']->cost_price, (string) $units['DUS']->selling_price, (string) $units['DUS']->cost_price]);
        $this->assertSame(['5.000', 'Kenmaster'], [(string) $product->min_stock, $this->store->run(fn () => $product->brand->name)]);
        $this->assertSame($versionBefore + 1, $product->version);

        $this->import($changeFile(), true)->assertSessionHas('error', '0 barang masuk lewat Mass Insert, 1 sudah ada.');

        $this->assertSame($versionBefore + 1, $this->product('MU0001')->version);
    }

    public function test_an_empty_cell_leaves_the_value_of_an_existing_item_and_the_option_is_off_by_default(): void
    {
        $this->import($this->sheet([$this->row(['barcode' => '8990001'])]));

        $this->import($this->sheet([$this->row(['name' => '', 'category' => '', 'barcode' => '', 'cost_price' => '', 'selling_price' => '11000'])]), true)
            ->assertSessionHas('success', '0 barang masuk lewat Mass Insert, 1 diperbarui.');

        $product = $this->product('MU0001');

        $this->assertSame(['Kuas Cat 2 Inci', '8990001', '11000.00', '6000.00'], [$product->name, $product->barcode, (string) $product->productUnits[0]->selling_price, (string) $product->productUnits[0]->cost_price]);

        $this->import($this->sheet([$this->row(['selling_price' => '99999'])]))->assertSessionHas('error', '0 barang masuk lewat Mass Insert, 1 sudah ada.');

        $this->assertSame('11000.00', (string) $this->product('MU0001')->productUnits[0]->selling_price);
    }

    public function test_an_existing_item_with_stock_can_have_its_prices_updated(): void
    {
        $this->import($this->sheet([$this->row()]));
        $product = $this->product('MU0001');
        $this->store->run(fn () => Stock::query()->updateOrInsert(
            ['product_id' => $product->id, 'warehouse_id' => Warehouse::query()->where('code', 'MAIN')->value('id')],
            ['quantity' => 8],
        ));

        $this->import($this->sheet([$this->row(['selling_price' => '13000'])]), true)->assertSessionHas('success', '0 barang masuk lewat Mass Insert, 1 diperbarui.');

        $this->assertSame('13000.00', (string) $this->product('MU0001')->productUnits[0]->selling_price);
    }

    public function test_an_update_that_would_change_the_units_or_clash_with_another_item_is_refused(): void
    {
        $this->import($this->sheet([$this->row(), $this->row(['sku' => 'MU0002', 'name' => 'Kuas 4 Inci', 'barcode' => '8990002'])]));

        $file = $this->sheet([
            $this->row(['sku' => 'MU0001', 'unit' => 'DUS']),
            $this->row(['sku' => 'MU0002', 'conversion_factor' => '6']),
        ]);

        $problems = collect($this->preview($file, true)->assertOk()->assertJsonPath('data.update_count', 0)->assertJsonPath('data.invalid_count', 2)->json('data.problems'))->keyBy('sku');

        $this->assertSame('Satuan DUS belum ada di barang ini. Tambahkan lewat form barang.', $problems['MU0001']['message']);
        $this->assertSame('Konversi tidak bisa diubah lewat Mass Insert. Ubah lewat form barang.', $problems['MU0002']['message']);

        $clash = $this->preview($this->sheet([$this->row(['barcode' => '8990002'])]), true)->assertOk()->assertJsonPath('data.update_count', 0);

        $this->assertSame('Barcode ini sudah dipakai barang lain.', $clash->json('data.problems.0.message'));
    }

    public function test_a_new_category_that_an_update_brings_is_warned_about(): void
    {
        $this->import($this->sheet([$this->row()]));

        $this->preview($this->sheet([$this->row(['category' => 'Alat Tulis'])]), true)->assertOk()
            ->assertJsonPath('data.update_count', 1)
            ->assertJsonPath('data.new_categories', ['Alat Tulis']);
    }

    public function test_an_item_with_a_problem_is_left_out_whole_while_the_others_are_imported(): void
    {
        $file = $this->sheet([
            $this->row(['sku' => 'GOOD1']),
            $this->row(['sku' => 'BADUNIT', 'unit' => 'ZZZ']),
            $this->row(['sku' => 'NOPRICE', 'selling_price' => '']),
            $this->row(['sku' => 'BIGUNIT']),
            ['sku' => 'BIGUNIT', 'unit' => 'DUS', 'conversion_factor' => '12.500'],
            $this->row(['sku' => '', 'name' => 'Tanpa SKU']),
        ]);

        $preview = $this->preview($file)->assertOk()
            ->assertJsonPath('data.ready_count', 1)
            ->assertJsonPath('data.invalid_count', 4);

        $problems = collect($preview->json('data.problems'))->keyBy('sku');

        $this->assertSame(3, $problems['BADUNIT']['row']);
        $this->assertStringContainsString('ZZZ belum terdaftar', $problems['BADUNIT']['message']);
        $this->assertStringContainsString('Harga Jual belum diisi', $problems['NOPRICE']['message']);
        $this->assertStringContainsString('titik ribuan', $problems['BIGUNIT']['message']);
        $this->assertStringContainsString('SKU belum diisi', $problems['']['message']);

        $this->import($file)->assertSessionHas('success', '1 barang masuk lewat Mass Insert, 4 bermasalah.');

        $this->assertNotNull($this->product('GOOD1'));
        $this->assertNull($this->product('BIGUNIT'));
    }

    public function test_a_unit_may_appear_only_once_per_item_and_later_rows_may_not_contradict_the_first(): void
    {
        $file = $this->sheet([
            $this->row(['sku' => 'TWICE']),
            ['sku' => 'TWICE', 'unit' => 'PCS', 'conversion_factor' => '2', 'selling_price' => '1'],
            $this->row(['sku' => 'NAMES']),
            ['sku' => 'NAMES', 'name' => 'Nama lain', 'unit' => 'DUS', 'conversion_factor' => '12', 'selling_price' => '1'],
        ]);

        $problems = collect($this->preview($file)->json('data.problems'))->keyBy('sku');

        $this->assertStringContainsString('Satuan PCS sudah dipakai di baris 2', $problems['TWICE']['message']);
        $this->assertStringContainsString('Nama berbeda dari baris 4', $problems['NAMES']['message']);
    }

    public function test_the_base_unit_content_is_one_and_a_further_unit_needs_its_content(): void
    {
        $file = $this->sheet([
            $this->row(['sku' => 'BASE', 'conversion_factor' => '3']),
            $this->row(['sku' => 'NOCONV']),
            ['sku' => 'NOCONV', 'unit' => 'DUS', 'selling_price' => '1'],
            $this->row(['sku' => 'ONE']),
            ['sku' => 'ONE', 'unit' => 'DUS', 'conversion_factor' => '1', 'selling_price' => '1'],
        ]);

        $problems = collect($this->preview($file)->json('data.problems'))->keyBy('sku');

        $this->assertStringContainsString('satuan dasar', $problems['BASE']['message']);
        $this->assertStringContainsString('Konversi belum diisi', $problems['NOCONV']['message']);
        $this->assertStringContainsString('bukan 1', $problems['ONE']['message']);
    }

    public function test_a_number_typed_as_a_cell_keeps_its_digits_and_a_comma_is_a_decimal_mark(): void
    {
        $this->import($this->sheet([
            $this->row(['sku' => 8991234500001, 'barcode' => 8991234567890, 'min_stock' => '2,5', 'cost_price' => 6000.5]),
        ]))->assertSessionHas('success');

        $product = $this->product('8991234500001');

        $this->assertSame('8991234567890', $product->barcode);
        $this->assertSame('2.500', (string) $product->min_stock);
        $this->assertSame('6000.50', (string) $product->cost_price);
    }

    public function test_barcodes_may_not_clash_with_other_barcodes_or_skus(): void
    {
        $this->store->run(fn () => Product::factory()->create(['sku' => 'OLD1', 'barcode' => '111']));

        $file = $this->sheet([
            $this->row(['sku' => 'A', 'barcode' => '111']),
            $this->row(['sku' => 'B', 'barcode' => 'OLD1']),
            $this->row(['sku' => 'C', 'barcode' => '222']),
            $this->row(['sku' => 'D', 'barcode' => '222']),
            $this->row(['sku' => '111']),
            $this->row(['sku' => 'E', 'barcode' => 'F']),
            $this->row(['sku' => 'F']),
        ]);

        $preview = $this->preview($file)->assertJsonPath('data.ready_count', 2);
        $problems = collect($preview->json('data.problems'))->keyBy('sku');

        $this->assertStringContainsString('Barcode ini sudah dipakai barang lain', $problems['A']['message']);
        $this->assertStringContainsString('sebagai SKU barang lain', $problems['B']['message']);
        $this->assertStringContainsString('Barcode ini sudah dipakai barang lain', $problems['D']['message']);
        $this->assertStringContainsString('sebagai barcode barang lain', $problems['111']['message']);
        $this->assertStringContainsString('sebagai SKU barang lain', $problems['E']['message']);
    }

    public function test_an_item_in_the_tinting_category_needs_no_selling_price(): void
    {
        $this->import($this->sheet([$this->row(['category' => Category::TINTING_NAME, 'selling_price' => ''])]))
            ->assertSessionHas('success', '1 barang masuk lewat Mass Insert.');

        $this->assertFalse($this->product('MU0001')->productUnits->sole()->is_sellable);
    }

    public function test_a_file_that_is_not_the_template_is_refused_with_a_reason(): void
    {
        $this->preview($this->sheet([$this->row()], ['Kode', 'Barang']))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Kolom SKU, Nama, Kategori, Satuan tidak ditemukan di baris pertama. Pakai template Mass Insert barang yang terbaru.');

        $this->preview($this->sheet([]))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'File tidak berisi baris barang.');

        $notExcel = UploadedFile::fake()->createWithContent('barang.xlsx', 'bukan excel');

        $this->preview($notExcel)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'File tidak bisa dibaca. Pakai file .xlsx dari template Mass Insert barang.');

        $this->preview(UploadedFile::fake()->create('barang.csv', 1))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('file');
    }

    public function test_a_file_over_the_row_limit_is_refused(): void
    {
        $rows = array_map(fn (int $number): array => $this->row(['sku' => "SKU{$number}"]), range(1, ProductImportReader::MAX_ROWS + 1));

        $this->preview($this->sheet($rows))->assertUnprocessable()->assertJsonPath('message', 'File berisi lebih dari 1000 baris. Bagi menjadi beberapa file.');
    }

    public function test_the_item_list_offers_what_the_import_window_needs(): void
    {
        $this->actingAs($this->admin)
            ->get(route('tenant.products.index', ['tenant' => $this->store->code]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('product_import.max_rows', ProductImportReader::MAX_ROWS)
                ->where('product_import.urls.template', $this->url('template'))
                ->where('product_import.urls.preview', $this->url('preview'))
                ->where('product_import.urls.store', $this->url('store')));
    }

    public function test_only_users_who_manage_products_can_import(): void
    {
        $cashier = $this->storeUser(UserRole::Cashier);
        $this->actingAs($cashier);

        $this->get($this->url('template'))->assertForbidden();
        $this->post($this->url('preview'), ['file' => $this->sheet([$this->row()])])->assertForbidden();
        $this->post($this->url('store'), ['file' => $this->sheet([$this->row()])])->assertForbidden();

        $this->assertNull($this->product('MU0001'));
    }
}
