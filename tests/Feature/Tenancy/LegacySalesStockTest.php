<?php

namespace Tests\Feature\Tenancy;

use App\Console\Commands\ApplyLegacySalesToStock;
use App\Enums\StockMovementType;
use App\Enums\StockOpnameReason;
use App\Enums\StockOpnameStatus;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\Store;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\LegacySalesStockService;
use App\Services\StockService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

/**
 * The sales of the old system after a product's opname are taken off its stock from a CSV, never twice.
 */
class LegacySalesStockTest extends TestCase
{
    use PreparesStoreDatabase {
        tearDown as private tearDownStore;
    }
    use RefreshDatabase;

    private const STORE_DATABASE = 'store_test_legacy_sales';

    private const HEADER = 'tanggal,transaksi_id,status_pembayaran,barang_id,nama_satuan,jumlah';

    private Store $store;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_legacy_sales']);
    }

    protected function tearDown(): void
    {
        foreach ([...$this->files, storage_path(ApplyLegacySalesToStock::REPORT_FILE), storage_path(ApplyLegacySalesToStock::REVIEW_FILE)] as $file) {
            @unlink($file);
        }

        $this->tearDownStore();
    }

    /**
     * @param  list<string>  $rows  CSV rows without the header
     */
    private function csv(array $rows, string $header = self::HEADER): string
    {
        $path = tempnam(sys_get_temp_dir(), 'legacy-sales');
        file_put_contents($path, implode("\n", [$header, ...$rows]));
        $this->files[] = $path;

        return $path;
    }

    private function warehouse(): Warehouse
    {
        return $this->store->run(fn () => Warehouse::query()->where('code', 'MAIN')->firstOrFail());
    }

    private function unit(string $code): Unit
    {
        return $this->store->run(fn () => Unit::query()->find($code) ?? Unit::factory()->create(['code' => $code, 'name' => ucfirst(strtolower($code))]));
    }

    /**
     * An item sold in PCS (base) and DUS (12 PCS) whose shelf holds `$quantity` after an opname started at `$countedAt`.
     */
    private function countedProduct(string $sku, string $quantity, string $countedAt = '2026-11-18 09:00:00', ?StockOpnameReason $reason = null): Product
    {
        return $this->store->run(function () use ($sku, $quantity, $countedAt, $reason): Product {
            $product = Product::factory()->create(['sku' => $sku, 'base_unit_code' => $this->unit('PCS')->code]);
            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => 'PCS']);
            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => $this->unit('DUS')->code, 'conversion_factor' => 12, 'is_base' => false, 'sort_order' => 1]);

            app(StockService::class)->record($product->id, $this->warehouse()->id, StockMovementType::OpnameAdjustment, $quantity);
            $this->postedOpname($product, $quantity, $countedAt, $reason);

            return $product;
        });
    }

    private function postedOpname(Product $product, string $countedQuantity, string $startedAt, ?StockOpnameReason $reason = null, StockOpnameStatus $status = StockOpnameStatus::Posted): StockOpname
    {
        $opname = StockOpname::factory()->create(['warehouse_id' => $this->warehouse()->id, 'status' => $status, 'snapshot_at' => $startedAt, 'reason_code' => $reason]);
        StockOpnameItem::factory()->create(['stock_opname_id' => $opname->id, 'product_id' => $product->id, 'counted_quantity' => $countedQuantity]);

        return $opname;
    }

    private function plan(string $path, string $until = '2026-11-29'): array
    {
        return $this->store->run(fn () => app(LegacySalesStockService::class)->plan($path, CarbonImmutable::parse($until)));
    }

    private function apply(array $plan): int
    {
        return $this->store->run(fn () => app(LegacySalesStockService::class)->apply($plan));
    }

    private function shelfOf(Product $product): string
    {
        return $this->store->run(fn () => (string) Stock::query()->where('product_id', $product->id)->value('quantity'));
    }

    public function test_sales_after_the_opname_up_to_the_last_day_are_taken_off_in_base_units(): void
    {
        $nails = $this->countedProduct('MU0001', '100');
        $path = $this->csv([
            '2026-11-17 15:00:00,N1,lunas,MU0001,PCS,5',
            '2026-11-18 10:00:00,N2,lunas,MU0001,PCS,3',
            '2026-11-20 11:00:00,N3,hutang,MU0001,DUS,2',
            '2026-11-29 23:30:00,N4,lunas,MU0001,PCS,1',
            '2026-11-30 00:10:00,N5,lunas,MU0001,PCS,9',
        ]);

        $plan = $this->plan($path);

        $this->assertSame(['100.000', '28.000', '72.000'], [$plan['products'][0]['current_quantity'], $plan['products'][0]['sold_quantity'], $plan['products'][0]['final_quantity']]);
        $this->assertSame(2, $plan['ignored_line_count']);
        $this->assertSame(1, $this->apply($plan));
        $this->assertSame('72.000', $this->shelfOf($nails));

        $movement = $this->store->run(fn () => StockMovement::query()->where('type', StockMovementType::LegacySale)->sole());
        $this->assertSame(['-28.000', '72.000'], [$movement->quantity, $movement->balance_after]);
    }

    public function test_a_plan_alone_changes_nothing(): void
    {
        $nails = $this->countedProduct('MU0001', '100');

        $this->plan($this->csv(['2026-11-19 10:00:00,N1,lunas,MU0001,PCS,3']));

        $this->assertSame('100.000', $this->shelfOf($nails));
        $this->assertSame(0, $this->store->run(fn () => StockMovement::query()->where('type', StockMovementType::LegacySale)->count()));
    }

    public function test_a_second_run_does_not_take_the_same_sales_off_again(): void
    {
        $nails = $this->countedProduct('MU0001', '100');
        $path = $this->csv(['2026-11-19 10:00:00,N1,lunas,MU0001,PCS,3']);

        $this->apply($this->plan($path));
        $secondPlan = $this->plan($path);

        $this->assertTrue($secondPlan['products'][0]['is_applied']);
        $this->assertSame(0, $this->apply($secondPlan));
        $this->assertSame('97.000', $this->shelfOf($nails));
    }

    public function test_only_the_last_posted_count_of_the_whole_shelf_sets_the_start(): void
    {
        $nails = $this->countedProduct('MU0001', '100', '2026-11-18 09:00:00');
        $this->store->run(function () use ($nails): void {
            $this->postedOpname($nails, '80', '2026-11-22 09:00:00');
            $this->postedOpname($nails, '1', '2026-11-25 09:00:00', StockOpnameReason::StockIncrease);
            $this->postedOpname($nails, '1', '2026-11-26 09:00:00', status: StockOpnameStatus::Review);
        });
        $path = $this->csv([
            '2026-11-20 10:00:00,N1,lunas,MU0001,PCS,4',
            '2026-11-23 10:00:00,N2,lunas,MU0001,PCS,6',
        ]);

        $row = $this->plan($path)['products'][0];

        $this->assertSame(['6.000', '2026-11-22 09:00'], [$row['sold_quantity'], $row['started_at']]);
    }

    public function test_lines_that_cannot_be_turned_into_base_units_are_listed_and_not_taken_off(): void
    {
        $this->countedProduct('MU0001', '100');
        $this->store->run(fn () => ProductUnit::factory()->unconfirmed()->create(['product_id' => Product::query()->where('sku', 'MU0001')->value('id'), 'unit_code' => $this->unit('BOX')->code, 'conversion_factor' => 5, 'sort_order' => 2]));
        $path = $this->csv([
            '2026-11-19 10:00:00,N1,lunas,MU0001,PCS,3',
            '2026-11-19 10:05:00,N2,lunas,MU0001,AMBIL SENDIRI,1',
            '2026-11-19 10:10:00,N3,lunas,MU0001,BOX,1',
            '2026-11-19 10:15:00,N4,pending,MU0001,PCS,7',
            '2026-11-19 10:20:00,N5,lunas,MU0001,PCS,abc',
            '2026-11-19 10:25:00,N6,lunas,XX9999,PCS,1',
        ]);

        $plan = $this->plan($path);

        $this->assertSame('3.000', $plan['products'][0]['sold_quantity']);
        $this->assertSame(
            ['Tanggal atau jumlah tidak terbaca', 'Satuan tidak dikenal pada barang ini', 'Konversi satuan belum dikonfirmasi', 'Nota belum lunas atau belum selesai, tidak dikurangkan', 'Barang tidak ditemukan di toko'],
            array_column($plan['review'], 'reason'),
        );
    }

    public function test_an_item_sold_but_never_counted_is_listed_and_left_alone(): void
    {
        $this->countedProduct('MU0001', '100');
        $uncounted = $this->store->run(function (): Product {
            $product = Product::factory()->create(['sku' => 'MU0002', 'base_unit_code' => $this->unit('PCS')->code]);
            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => 'PCS']);

            return $product;
        });

        $plan = $this->plan($this->csv(['2026-11-19 10:00:00,N1,lunas,MU0002,PCS,3']));

        $this->assertSame([], $plan['products']);
        $this->assertSame(['MU0002' => 1], $plan['uncounted_skus']);
        $this->assertSame(0, $this->apply($plan));
        $this->assertNull($this->store->run(fn () => Stock::query()->where('product_id', $uncounted->id)->value('quantity')));
    }

    public function test_an_old_code_with_a_space_finds_the_item_of_the_import(): void
    {
        $this->countedProduct('MU2409', '100');

        $plan = $this->plan($this->csv(['2026-11-19 10:00:00,N1,lunas,MU 2409,PCS,3']));

        $this->assertSame('3.000', $plan['products'][0]['sold_quantity']);
    }

    public function test_whole_sealed_packs_sold_lower_the_pack_count_and_loose_pieces_open_a_pack_only_when_needed(): void
    {
        $wire = $this->store->run(function (): Product {
            $product = Product::factory()->create(['sku' => 'MU0003', 'base_unit_code' => $this->unit('MTR')->code]);
            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => 'MTR']);
            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => $this->unit('ROL')->code, 'conversion_factor' => 100, 'is_base' => false, 'is_sealed_pack' => true, 'sort_order' => 1]);

            app(StockService::class)->record($product->id, $this->warehouse()->id, StockMovementType::OpnameAdjustment, '450', packChange: 4);
            $this->postedOpname($product, '450', '2026-11-18 09:00:00');

            return $product;
        });
        $path = $this->csv([
            '2026-11-19 10:00:00,N1,lunas,MU0003,ROL,1',
            '2026-11-19 10:05:00,N2,lunas,MU0003,MTR,30',
            '2026-11-19 10:10:00,N3,lunas,MU0003,MTR,40',
        ]);

        $this->apply($this->plan($path));

        $shelf = $this->store->run(fn () => Stock::query()->where('product_id', $wire->id)->first(['quantity', 'intact_packs']));
        $this->assertSame(['280.000', 2], [$shelf->quantity, (int) $shelf->intact_packs]);
    }

    public function test_a_file_without_the_expected_columns_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Kolom tidak ada di file: jumlah');

        $this->plan($this->csv(['2026-11-19 10:00:00,N1,lunas,MU0001,PCS'], 'tanggal,transaksi_id,status_pembayaran,barang_id,nama_satuan'));
    }

    public function test_the_command_only_reports_until_apply_is_confirmed(): void
    {
        $nails = $this->countedProduct('MU0001', '100');
        $path = $this->csv(['2026-11-19 10:00:00,N1,lunas,MU0001,PCS,3']);
        $arguments = ['file' => $path, '--store' => 'test_legacy_sales', '--until' => '2026-11-29'];

        $this->artisan('stock:apply-legacy-sales', $arguments)->expectsOutputToContain('stok belum diubah')->assertSuccessful();
        $this->assertSame('100.000', $this->shelfOf($nails));

        $this->artisan('stock:apply-legacy-sales', [...$arguments, '--apply' => true])->expectsConfirmation('Kurangi stok 1 barang di toko test_legacy_sales? Ini tidak bisa diulang untuk barang yang sama.', 'no')->assertFailed();
        $this->assertSame('100.000', $this->shelfOf($nails));

        $this->artisan('stock:apply-legacy-sales', [...$arguments, '--apply' => true])->expectsConfirmation('Kurangi stok 1 barang di toko test_legacy_sales? Ini tidak bisa diulang untuk barang yang sama.', 'yes')->assertSuccessful();
        $this->assertSame('97.000', $this->shelfOf($nails));
        $this->assertFileExists(storage_path(ApplyLegacySalesToStock::REPORT_FILE));
    }

    public function test_the_command_refuses_an_unknown_store_and_a_bad_date(): void
    {
        $path = $this->csv([]);

        $this->artisan('stock:apply-legacy-sales', ['file' => $path, '--store' => 'tidak_ada', '--until' => '2026-11-29'])->expectsOutputToContain('Toko tidak ditemukan')->assertFailed();
        $this->artisan('stock:apply-legacy-sales', ['file' => $path, '--store' => 'test_legacy_sales', '--until' => '29/11'])->expectsOutputToContain('--until harus')->assertFailed();
    }

    public function test_the_export_query_starts_the_day_before_the_earliest_opname(): void
    {
        $this->countedProduct('MU0001', '100', '2026-11-18 09:00:00');
        $this->countedProduct('MU0002', '10', '2026-11-20 09:00:00');

        $this->artisan('stock:legacy-sales-export-sql', ['--store' => 'test_legacy_sales'])->expectsOutputToContain("t0.tanggal >= '2026-11-17 00:00:00'")->assertSuccessful();
    }
}
