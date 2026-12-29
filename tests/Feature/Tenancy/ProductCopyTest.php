<?php

namespace Tests\Feature\Tenancy;

use App\Enums\UserRole;
use App\Models\Category;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Role;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

/**
 * Looking through another store's items and starting a new item from one of them. Both stores have their own database.
 */
class ProductCopyTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_transfer_a';

    private const SECOND_STORE_DATABASE = 'store_test_transfer_b';

    private Store $source;

    private Store $store;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->source = $this->prepareStoreDatabase(['code' => 'test_copy_a', 'name' => 'Toko Sumber', 'receipt_prefix' => 'CA']);
        $this->store = $this->prepareStoreDatabase(['code' => 'test_copy_b', 'name' => 'Toko Kita', 'receipt_prefix' => 'CB'], self::SECOND_STORE_DATABASE);
        $this->admin = $this->userIn(UserRole::StoreAdmin);
    }

    private function userIn(UserRole $role): User
    {
        $user = User::factory()->create();
        $this->store->users()->attach($user->id, ['role_id' => Role::idOf($role)]);

        return $user;
    }

    /**
     * An item counted in PCS and also sold by a unit only the source store has.
     */
    private function sourceProduct(string $name, ?string $barcode = null): Product
    {
        return $this->source->run(function () use ($name, $barcode): Product {
            $pcs = Unit::query()->firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces']);
            $box = Unit::query()->firstOrCreate(['code' => 'BOX'], ['name' => 'Box']);
            $category = Category::query()->firstOrCreate(['name' => 'Alat Sumber']);

            $product = Product::factory()->create(['name' => $name, 'sku' => 'CA0001', 'barcode' => $barcode, 'base_unit_code' => $pcs->code, 'category_id' => $category->id, 'cost_price' => 6000]);

            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => $pcs->code, 'conversion_factor' => 1, 'is_base' => true, 'cost_price' => 6000, 'selling_price' => 10000, 'sort_order' => 0]);
            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => $box->code, 'conversion_factor' => 12, 'is_base' => false, 'is_default_sale' => false, 'cost_price' => 70000, 'selling_price' => 110000, 'sort_order' => 1]);

            return $product;
        });
    }

    public function test_the_list_shows_the_other_stores_items_with_their_cost_and_flags_what_is_already_here(): void
    {
        $this->sourceProduct('Kuas');
        $this->store->run(function (): void {
            Unit::query()->firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces']);
            Product::factory()->create(['name' => 'KUAS', 'base_unit_code' => 'PCS']);
        });

        $this->actingAs($this->admin)->get(route('tenant.products.other-stores', ['tenant' => $this->store->code]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tenant/Products/OtherStores')
                ->where('filters.store', $this->source->id)
                ->where('products.data.0.name', 'Kuas')
                ->where('products.data.0.unit_options.0.cost_price', '6000.00')
                ->where('products.data.0.is_existing', true));
    }

    public function test_the_form_starts_filled_in_from_the_copied_item_without_saving_anything(): void
    {
        $product = $this->sourceProduct('Kuas', '8990001');
        $this->store->run(fn () => Unit::query()->firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces']));
        $this->store->run(fn () => Unit::query()->where('code', 'BOX')->delete());

        $this->actingAs($this->admin)->get(route('tenant.products.create', ['tenant' => $this->store->code, 'from_store' => $this->source->id, 'from_product' => $product->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tenant/Products/Form')
                ->where('copy.product.name', 'Kuas')
                ->where('copy.product.barcode', '8990001')
                ->where('copy.product.category', ['id' => null, 'name' => 'Alat Sumber'])
                ->where('copy.product.units.0.cost_price', '6000.00')
                ->where('copy.product.units.0.unit.code', 'PCS')
                ->where('copy.product.units.1.unit', null)
                ->where('copy.missing_units', ['BOX']));

        $this->assertSame(0, $this->store->run(fn () => Product::query()->count()));
    }

    public function test_a_barcode_already_used_here_is_left_out(): void
    {
        $product = $this->sourceProduct('Kuas', '8990001');
        $this->store->run(function (): void {
            Unit::query()->firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces']);
            Product::factory()->create(['barcode' => '8990001', 'base_unit_code' => 'PCS']);
        });

        $this->actingAs($this->admin)->get(route('tenant.products.create', ['tenant' => $this->store->code, 'from_store' => $this->source->id, 'from_product' => $product->id]))
            ->assertInertia(fn (Assert $page) => $page->where('copy.product.barcode', null)->where('copy.is_barcode_taken', true));
    }

    public function test_managing_items_alone_does_not_open_other_stores(): void
    {
        $product = $this->sourceProduct('Kuas');
        $role = Role::factory()->create();
        $role->permissions()->attach(Permission::query()->where('name', 'products.manage')->value('id'));
        $user = User::factory()->create();
        $this->store->users()->attach($user->id, ['role_id' => $role->id]);

        $this->actingAs($user)->get(route('tenant.products.other-stores', ['tenant' => $this->store->code]))->assertForbidden();
        $this->actingAs($user)->get(route('tenant.products.create', ['tenant' => $this->store->code, 'from_store' => $this->source->id, 'from_product' => $product->id]))->assertForbidden();
    }
}
