<?php

namespace Tests\Feature\Tenancy;

use App\Enums\StockOpnameReason;
use App\Enums\StockOpnameStatus;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockOpname;
use App\Models\Store;
use App\Models\User;
use Database\Seeders\OpeningBalanceWarningDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class OpeningBalanceWarningDemoSeederTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_opening_warning_seed';

    private Store $store;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_opening_warning_seed', 'receipt_prefix' => 'TOW']);
        $this->superAdmin = User::factory()->create(['is_super_admin' => true]);
    }

    private function runSeeder(): void
    {
        $this->store->run(fn () => app()->call([app(OpeningBalanceWarningDemoSeeder::class), 'run']));
    }

    public function test_it_leaves_an_opening_balance_count_open_over_items_that_already_have_stock(): void
    {
        $this->runSeeder();

        $open = $this->store->run(fn (): StockOpname => StockOpname::query()->where('status', StockOpnameStatus::Counting)->sole());
        $this->assertSame(StockOpnameReason::OpeningBalance, $open->reason_code);

        $stocks = $this->store->run(fn (): array => Stock::query()->join('products', 'products.id', '=', 'stocks.product_id')->orderBy('products.sku')->pluck('stocks.quantity', 'products.sku')->map(fn ($quantity): float => (float) $quantity)->all());
        $this->assertSame(['DEMO-OPN-1' => 5.0, 'DEMO-OPN-2' => 8.0], $stocks);

        $this->actingAs($this->superAdmin)->get(route('tenant.stock-opnames.show', ['tenant' => $this->store->code, 'stock_opname' => $open->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 3)
                ->where('items.data.0.product.sku', 'DEMO-OPN-3')
                ->where('items.data.0.system_quantity', fn ($quantity): bool => (float) $quantity === 0.0)
                ->where('items.data.1.product.sku', 'DEMO-OPN-1')
                ->where('items.data.1.system_quantity', fn ($quantity): bool => (float) $quantity === 5.0)
                ->where('items.data.1.counted_quantity', fn ($quantity): bool => (float) $quantity === 10.0)
                ->where('items.data.2.product.sku', 'DEMO-OPN-2')
                ->where('items.data.2.system_quantity', fn ($quantity): bool => (float) $quantity === 8.0)
                ->where('items.data.2.counted_quantity', null)
            );
    }

    public function test_it_does_nothing_when_its_items_exist(): void
    {
        $this->runSeeder();
        $this->runSeeder();

        $this->assertSame(3, $this->store->run(fn (): int => Product::query()->where('sku', 'like', 'DEMO-OPN-%')->count()));
        $this->assertSame(2, $this->store->run(fn (): int => StockOpname::query()->count()));
    }
}
