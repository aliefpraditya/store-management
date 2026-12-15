<?php

namespace Tests\Feature\Tenancy;

use App\Enums\StockMovementType;
use App\Enums\StoreStatus;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockLayer;
use App\Models\Store;
use App\Models\Warehouse;
use App\Services\StockLayers\LayerCost;
use App\Services\StockLayers\StockLayerHint;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class CheckStockLayersTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_check_layers_alfa';

    private const SECOND_STORE_DATABASE = 'store_test_check_layers_beta';

    private Store $alfa;

    private Store $beta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alfa = $this->prepareStoreDatabase(['name' => 'Alfa', 'code' => 'check_alfa']);
        $this->beta = $this->prepareStoreDatabase(['name' => 'Beta', 'code' => 'check_beta'], self::SECOND_STORE_DATABASE);
    }

    private function product(Store $store, string $name, ?string $sku = null): Product
    {
        return $store->run(fn (): Product => Product::factory()->create(['name' => $name, 'sku' => $sku ?? strtoupper($name)]));
    }

    private function mainWarehouseId(Store $store): int
    {
        return $store->run(fn (): int => Warehouse::query()->where('code', 'MAIN')->value('id'));
    }

    /** Goods come onto the main shelf with a layer of their own, as every real stock movement leaves it. */
    private function receive(Store $store, Product $product, string $quantity): void
    {
        $store->run(fn () => app(StockService::class)->record(
            $product->id,
            $this->mainWarehouseId($store),
            StockMovementType::OpeningBalance,
            $quantity,
            layerHint: StockLayerHint::cost(new LayerCost('1000', '0', false)),
        ));
    }

    private function setStock(Store $store, Product $product, string $quantity): void
    {
        $store->run(fn () => Stock::query()->updateOrInsert(
            ['product_id' => $product->id, 'warehouse_id' => $this->mainWarehouseId($store)],
            ['quantity' => $quantity],
        ));
    }

    public function test_stores_whose_layers_add_up_to_their_stock_pass(): void
    {
        $this->receive($this->alfa, $this->product($this->alfa, 'Semen'), '10');
        $this->receive($this->beta, $this->product($this->beta, 'Paku'), '4');

        $this->artisan('stock:check-layers')
            ->expectsOutputToContain('Alfa (check_alfa): cocok.')
            ->expectsOutputToContain('Beta (check_beta): cocok.')
            ->expectsOutputToContain('2 toko diperiksa: 0 tidak cocok, 0 tidak terjangkau.')
            ->assertSuccessful();
    }

    public function test_a_store_without_stock_passes(): void
    {
        $this->artisan('stock:check-layers')->expectsOutputToContain('Alfa (check_alfa): cocok.')->assertSuccessful();
    }

    public function test_a_mismatch_is_reported_with_the_figures_and_fails_the_command_but_not_the_other_stores(): void
    {
        $cement = $this->product($this->alfa, 'Semen', 'SMN-1');
        $this->receive($this->alfa, $cement, '10');
        $this->setStock($this->alfa, $cement, '8');
        $this->receive($this->beta, $this->product($this->beta, 'Paku'), '4');

        $this->artisan('stock:check-layers')
            ->expectsOutputToContain('Alfa (check_alfa): 1 barang-gudang tidak cocok.')
            ->expectsTable(
                ['SKU', 'Barang', 'Gudang', 'Stok', 'Layer', 'Selisih (layer - stok)'],
                [['SMN-1', 'Semen', 'Main Warehouse', '8.000', '10.000', '2.000']],
            )
            ->expectsOutputToContain('Beta (check_beta): cocok.')
            ->expectsOutputToContain('2 toko diperiksa: 1 tidak cocok, 0 tidak terjangkau.')
            ->assertFailed();
    }

    public function test_stock_that_no_layer_holds_and_layers_that_no_stock_row_holds_are_both_mismatches(): void
    {
        $this->setStock($this->alfa, $this->product($this->alfa, 'Paku', 'PKU-1'), '7');
        $rope = $this->product($this->alfa, 'Tali', 'TLI-1');
        $this->receive($this->alfa, $rope, '3');
        $this->alfa->run(fn () => Stock::query()->where('product_id', $rope->id)->delete());

        $this->artisan('stock:check-layers')
            ->expectsTable(
                ['SKU', 'Barang', 'Gudang', 'Stok', 'Layer', 'Selisih (layer - stok)'],
                [
                    ['PKU-1', 'Paku', 'Main Warehouse', '7.000', '0.000', '-7.000'],
                    ['TLI-1', 'Tali', 'Main Warehouse', '0.000', '3.000', '3.000'],
                ],
            )
            ->assertFailed();
    }

    public function test_a_layer_that_is_owed_counts_as_a_minus(): void
    {
        $cement = $this->product($this->alfa, 'Semen');
        $this->receive($this->alfa, $cement, '10');
        $this->alfa->run(function () use ($cement): void {
            Stock::query()->where('product_id', $cement->id)->update(['quantity' => 4]);
            StockLayer::query()->where('product_id', $cement->id)->update(['remaining_quantity' => 6]);
            StockLayer::query()->create([
                'product_id' => $cement->id, 'warehouse_id' => $this->mainWarehouseId($this->alfa), 'entered_at' => now(),
                'original_quantity' => 0, 'remaining_quantity' => -2, 'purchase_cost' => 1000, 'freight_cost' => 0, 'unit_cost' => 1000, 'is_cost_estimated' => true,
            ]);
        });

        $this->artisan('stock:check-layers')->expectsOutputToContain('Alfa (check_alfa): cocok.')->assertSuccessful();
    }

    public function test_the_check_only_reports_and_leaves_the_stock_and_the_layers_as_they_are(): void
    {
        $cement = $this->product($this->alfa, 'Semen');
        $this->receive($this->alfa, $cement, '10');
        $this->setStock($this->alfa, $cement, '8');

        $this->artisan('stock:check-layers')->assertFailed();

        $this->assertSame('8.000', $this->alfa->run(fn (): string => (string) Stock::query()->where('product_id', $cement->id)->value('quantity')));
        $this->assertSame('10.000', $this->alfa->run(fn (): string => (string) StockLayer::query()->where('product_id', $cement->id)->value('remaining_quantity')));
    }

    public function test_a_store_that_is_not_active_is_not_checked(): void
    {
        $cement = $this->product($this->beta, 'Semen');
        $this->receive($this->beta, $cement, '10');
        $this->setStock($this->beta, $cement, '8');
        $this->beta->forceFill(['status' => StoreStatus::Inactive])->save();

        $this->artisan('stock:check-layers')
            ->expectsOutputToContain('1 toko diperiksa: 0 tidak cocok, 0 tidak terjangkau.')
            ->assertSuccessful();
    }

    public function test_a_store_whose_database_cannot_be_reached_fails_the_command_and_the_others_are_still_checked(): void
    {
        Store::factory()->create(['name' => 'Delta', 'code' => 'check_delta', 'db_name' => 'store_check_delta_missing_database']);
        $this->receive($this->beta, $this->product($this->beta, 'Paku'), '4');

        $this->artisan('stock:check-layers')
            ->expectsOutputToContain('Delta (check_delta): database tidak bisa dijangkau, belum diperiksa.')
            ->expectsOutputToContain('Beta (check_beta): cocok.')
            ->expectsOutputToContain('3 toko diperiksa: 0 tidak cocok, 1 tidak terjangkau.')
            ->assertFailed();
    }
}
