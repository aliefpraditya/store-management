<?php

namespace Tests\Feature\Tenancy;

use App\Models\Store;
use App\Services\StockMovementTypeColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

/**
 * A store database may have run the stock transfer and item price history migrations before the goods receipt ones
 * (they come from another branch). Provisioning a new store never meets that order, so it is rebuilt here by taking the
 * goods receipt tables away and running that migration again. It breaks the store database, so this class holds one test.
 */
class StockMovementTypeMigrationOrderTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_movement_type_order';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_movement_type_order', 'receipt_prefix' => 'TMO']);
    }

    private function migration(string $file): Migration
    {
        return require database_path("migrations/tenant/{$file}.php");
    }

    public function test_the_goods_receipt_migrations_keep_the_transfer_types_and_the_price_history_that_are_already_there(): void
    {
        $this->store->run(function (): void {
            DB::statement('SET FOREIGN_KEY_CHECKS=0');
            Schema::dropIfExists('goods_receipt_lines');
            Schema::dropIfExists('goods_receipts');
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
            app(StockMovementTypeColumn::class)->removeTypes(['goods_receipt', 'goods_receipt_cancel', 'legacy_sale']);

            $this->assertContains('transfer_in', app(StockMovementTypeColumn::class)->currentTypes());
            $this->assertTrue(Schema::hasColumn('price_histories', 'unit_code'));

            $this->migration('2026_11_27_112007_create_goods_receipts_tables')->up();
            $this->migration('2026_11_27_141746_add_legacy_sale_to_stock_movements_type')->up();

            $this->assertEqualsCanonicalizing(
                ['opening_balance', 'sale', 'sale_void', 'sale_return', 'opname_adjustment', 'goods_receipt', 'goods_receipt_cancel', 'legacy_sale', 'transfer_out', 'transfer_in', 'transfer_cancel', 'pack_adjustment'],
                app(StockMovementTypeColumn::class)->currentTypes(),
            );
            $this->assertTrue(Schema::hasTable('goods_receipts'));
            $this->assertTrue(Schema::hasColumn('price_histories', 'unit_code'));
        });
    }
}
