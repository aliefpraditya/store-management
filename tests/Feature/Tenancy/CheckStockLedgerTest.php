<?php

namespace Tests\Feature\Tenancy;

use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Warehouse;
use App\Services\StockLayers\LayerCost;
use App\Services\StockLayers\StockLayerHint;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class CheckStockLedgerTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_check_ledger_alfa';

    private Store $alfa;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alfa = $this->prepareStoreDatabase(['name' => 'Alfa', 'code' => 'ledger_alfa']);
    }

    private function product(string $name, string $sku): Product
    {
        return $this->alfa->run(fn (): Product => Product::factory()->create(['name' => $name, 'sku' => $sku]));
    }

    private function mainWarehouseId(): int
    {
        return $this->alfa->run(fn (): int => Warehouse::query()->where('code', 'MAIN')->value('id'));
    }

    private function receive(Product $product, string $quantity, int $packChange = 0): void
    {
        $this->alfa->run(fn () => app(StockService::class)->record(
            $product->id,
            $this->mainWarehouseId(),
            StockMovementType::OpeningBalance,
            $quantity,
            packChange: $packChange,
            layerHint: StockLayerHint::cost(new LayerCost('1000', '0', false)),
        ));
    }

    public function test_a_store_whose_stock_adds_up_to_its_ledger_passes(): void
    {
        $this->receive($this->product('Semen', 'SMN-1'), '10');
        $this->receive($this->product('Kawat', 'KWT-1'), '400', packChange: 3);

        $this->artisan('stock:check-ledger')
            ->expectsOutputToContain('Alfa (ledger_alfa): cocok.')
            ->expectsOutputToContain('1 toko diperiksa: 0 tidak cocok, 0 tidak terjangkau.')
            ->assertSuccessful();
    }

    public function test_stock_that_was_changed_without_a_movement_is_reported_and_fails_the_command(): void
    {
        $cement = $this->product('Semen', 'SMN-1');
        $this->receive($cement, '10');
        $this->alfa->run(fn () => Stock::query()->where('product_id', $cement->id)->update(['quantity' => 8]));

        $this->artisan('stock:check-ledger')
            ->expectsOutputToContain('Alfa (ledger_alfa): 1 barang-gudang tidak cocok.')
            ->expectsTable(
                ['SKU', 'Barang', 'Gudang', 'Stok', 'Buku stok', 'Selisih (buku - stok)', 'Kemasan utuh (stok)', 'Kemasan utuh (buku)'],
                [['SMN-1', 'Semen', 'Main Warehouse', '8.000', '10.000', '2.000', '0', '0']],
            )
            ->assertFailed();
    }

    public function test_a_whole_pack_count_that_differs_from_the_ledger_is_reported_even_when_the_quantity_matches(): void
    {
        $wire = $this->product('Kawat', 'KWT-1');
        $this->receive($wire, '400', packChange: 3);
        $this->alfa->run(fn () => Stock::query()->where('product_id', $wire->id)->update(['intact_packs' => 2]));

        $this->artisan('stock:check-ledger')
            ->expectsTable(
                ['SKU', 'Barang', 'Gudang', 'Stok', 'Buku stok', 'Selisih (buku - stok)', 'Kemasan utuh (stok)', 'Kemasan utuh (buku)'],
                [['KWT-1', 'Kawat', 'Main Warehouse', '400.000', '400.000', '0.000', '2', '3']],
            )
            ->assertFailed();
    }

    public function test_the_check_only_reports_and_leaves_the_stock_as_it_is(): void
    {
        $cement = $this->product('Semen', 'SMN-1');
        $this->receive($cement, '10');
        $this->alfa->run(fn () => Stock::query()->where('product_id', $cement->id)->update(['quantity' => 8]));

        $this->artisan('stock:check-ledger')->assertFailed();

        $this->assertSame('8.000', $this->alfa->run(fn (): string => (string) Stock::query()->where('product_id', $cement->id)->value('quantity')));
    }
}
