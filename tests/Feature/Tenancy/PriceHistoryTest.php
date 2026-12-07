<?php

namespace Tests\Feature\Tenancy;

use App\Enums\PriceHistorySource;
use App\Enums\PriceHistoryType;
use App\Enums\UserRole;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Store;
use App\Models\User;
use App\Services\PriceHistoryBackfill;
use App\Services\ProductService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

/**
 * The history of the purchase and selling price of every unit: written when the item form or the bulk price change moves a
 * price, copied from the audit trail for what happened before it existed, and read on the price history page of an item.
 */
class PriceHistoryTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_price_history';

    private Store $store;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_price_history']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
    }

    private function url(string $route, array $parameters = []): string
    {
        return route("tenant.products.{$route}", ['tenant' => $this->store->code, ...$parameters]);
    }

    /**
     * The item form as the browser sends it back, with the prices of the given units replaced.
     *
     * @param  array<string, array{cost_price?: string, selling_price?: string}>  $pricesByUnit  by unit code
     * @return array<string, mixed>
     */
    private function editPayload(Product $product, array $pricesByUnit): array
    {
        $product = $this->store->run(fn () => Product::query()->with('productUnits')->findOrFail($product->id));

        return [
            'name' => $product->name,
            'sku' => $product->sku,
            'category' => ['id' => $product->category_id],
            'min_stock' => 0,
            'is_active' => true,
            'version' => $product->version,
            'units' => $product->productUnits->map(fn (ProductUnit $unit): array => [
                'id' => $unit->id,
                'unit' => ['code' => $unit->unit_code],
                'conversion_factor' => $unit->conversion_factor,
                'is_sellable' => $unit->is_sellable,
                'cost_price' => $pricesByUnit[$unit->unit_code]['cost_price'] ?? $unit->cost_price,
                'selling_price' => $pricesByUnit[$unit->unit_code]['selling_price'] ?? $unit->selling_price,
                'is_default_sale' => $unit->is_default_sale,
            ])->all(),
        ];
    }

    private function editPrices(Product $product, array $pricesByUnit, ?User $user = null): void
    {
        $this->actingAs($user ?? $this->admin)->put($this->url('update', ['product' => $product->id]), $this->editPayload($product, $pricesByUnit))->assertSessionHasNoErrors();
    }

    /**
     * @return list<array{string, string, string, string, string, string|null}> unit, type, old, new, source and note of every row, oldest first
     */
    private function historyOf(Product $product): array
    {
        return $this->store->run(fn () => PriceHistory::query()->where('product_id', $product->id)->orderBy('id')->get()
            ->map(fn (PriceHistory $history): array => [$history->unit_code, $history->type->value, $history->old_value, $history->new_value, $history->source->value, $history->note])
            ->all());
    }

    public function test_an_edit_of_the_item_form_writes_each_price_it_moved_by_unit(): void
    {
        $product = $this->sellableProduct();

        $this->editPrices($product, ['PCS' => ['selling_price' => '12000'], 'DUS' => ['cost_price' => '72000']]);

        $this->assertSame([
            ['PCS', 'selling', '10000.00', '12000.00', 'manual', null],
            ['DUS', 'purchase', '70000.00', '72000.00', 'manual', null],
        ], $this->historyOf($product));

        $row = $this->store->run(fn () => PriceHistory::query()->firstOrFail());
        $this->assertSame([$this->admin->id, $this->admin->name], [$row->user_id, $row->user_name]);
        $this->assertNotNull($row->product_unit_id);
    }

    public function test_saving_an_item_without_moving_a_price_writes_nothing(): void
    {
        $product = $this->sellableProduct();

        $this->editPrices($product, ['PCS' => ['selling_price' => '10000.00']]);
        $this->editPrices($product, []);

        $this->assertSame([], $this->historyOf($product));
    }

    public function test_a_new_item_and_its_first_prices_are_not_a_change(): void
    {
        $this->store->run(fn () => app(ProductService::class)->createWithBaseUnit([
            'name' => 'Paku', 'sku' => 'MU0001', 'category' => ['id' => null, 'name' => 'Paku'], 'unit_code' => $this->sellableProduct()->base_unit_code, 'cost_price' => '1000', 'selling_price' => '1500',
        ]));

        $this->assertSame(0, $this->store->run(fn () => PriceHistory::query()->count()));
    }

    public function test_a_bulk_price_change_writes_history_with_its_own_note(): void
    {
        $product = $this->sellableProduct();
        $payload = ['product_ids' => [$product->id], 'selling_method' => 'percent', 'selling_value' => 10];
        $payload['preview_fingerprint'] = $this->actingAs($this->admin)->postJson(route('tenant.bulk-prices.preview', ['tenant' => $this->store->code]), $payload)->json('data.fingerprint');

        $this->actingAs($this->admin)->post(route('tenant.bulk-prices.apply', ['tenant' => $this->store->code]), $payload)->assertSessionHasNoErrors();

        $this->assertSame([
            ['PCS', 'selling', '10000.00', '11000.00', 'manual', 'Ubah harga massal'],
            ['DUS', 'selling', '110000.00', '121000.00', 'manual', 'Ubah harga massal'],
        ], $this->historyOf($product));
    }

    public function test_the_history_page_gives_the_prices_now_and_the_changes_of_a_tab_newest_first(): void
    {
        $product = $this->sellableProduct('Kuas');
        $this->editPrices($product, ['PCS' => ['selling_price' => '12000']]);
        $this->editPrices($product, ['PCS' => ['selling_price' => '15000'], 'DUS' => ['cost_price' => '72000']]);

        $this->actingAs($this->admin)->get($this->url('price-history', ['product' => $product->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tenant/Products/PriceHistory')
                ->where('product.name', 'Kuas')
                ->where('product.units.0.unit_code', 'PCS')
                ->where('product.units.0.selling_price', '15000.00')
                ->where('product.units.0.margin_percent', '60.0')
                ->where('type', 'selling')
                ->has('histories.data', 2)
                ->where('histories.data.0.new_value', '15000.00')
                ->where('histories.data.0.change_percent', '25.0')
                ->where('histories.data.0.source_label', 'Manual')
                ->where('histories.data.0.user_name', $this->admin->name)
                ->where('histories.data.1.new_value', '12000.00'));

        $this->actingAs($this->admin)->get($this->url('price-history', ['product' => $product->id, 'type' => 'purchase']))
            ->assertInertia(fn (Assert $page) => $page->where('type', 'purchase')->has('histories.data', 1)->where('histories.data.0.unit_code', 'DUS')->where('histories.data.0.old_value', '70000.00'));
    }

    public function test_removing_a_unit_that_has_history_keeps_its_rows_under_the_unit_code(): void
    {
        $product = $this->sellableProduct('Kuas', '0');
        $this->editPrices($product, ['DUS' => ['selling_price' => '120000']]);

        $payload = $this->editPayload($product, []);
        $payload['units'] = array_values(array_filter($payload['units'], fn (array $row): bool => $row['unit']['code'] !== 'DUS'));
        $this->actingAs($this->admin)->put($this->url('update', ['product' => $product->id]), $payload)->assertSessionHasNoErrors();

        $row = $this->store->run(fn () => PriceHistory::query()->sole());
        $this->assertSame([null, 'DUS', '120000.00'], [$row->product_unit_id, $row->unit_code, $row->new_value]);
    }

    public function test_deleting_an_item_for_good_deletes_its_history(): void
    {
        $product = $this->sellableProduct('Kuas', '0');
        $this->editPrices($product, ['PCS' => ['selling_price' => '12000']]);

        $this->actingAs($this->admin)->delete($this->url('destroy', ['product' => $product->id]))->assertSessionHas('success');

        $this->assertSame(0, $this->store->run(fn () => PriceHistory::query()->count()));
    }

    public function test_the_history_page_is_for_whoever_manages_items(): void
    {
        $product = $this->sellableProduct();

        $this->actingAs($this->storeUser(UserRole::Cashier))->get($this->url('price-history', ['product' => $product->id]))->assertForbidden();
        $this->actingAs($this->storeUser(UserRole::WarehouseStaff))->get($this->url('price-history', ['product' => $product->id]))->assertForbidden();
    }

    public function test_the_item_list_and_the_item_form_link_to_the_history(): void
    {
        $product = $this->sellableProduct();
        $historyUrl = $this->url('price-history', ['product' => $product->id]);

        $this->actingAs($this->admin)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->where('products.data.0.price_history_url', $historyUrl));
        $this->actingAs($this->admin)->get($this->url('edit', ['product' => $product->id]))->assertInertia(fn (Assert $page) => $page->where('product.price_history_url', $historyUrl));
    }

    public function test_the_audit_trail_is_copied_into_the_history_for_what_happened_before_it_existed(): void
    {
        $product = $this->sellableProduct();
        $pcs = $this->unitOf($product, 'PCS');
        $dus = $this->unitOf($product, 'DUS');
        $removedUnitId = $dus->id + 1000;
        $audit = fn (int $unitId, string $old, string $new, string $url, ?int $userId, string $at): array => [
            'user_type' => User::class, 'user_id' => $userId, 'event' => 'updated', 'auditable_type' => ProductUnit::class, 'auditable_id' => $unitId,
            'old_values' => $old, 'new_values' => $new, 'url' => $url, 'created_at' => $at, 'updated_at' => $at,
        ];

        $this->store->run(function () use ($audit, $pcs, $dus, $removedUnitId): void {
            DB::table('audits')->insert([
                $audit($pcs->id, '{"selling_price":"10000.00","cost_price":"6000.00"}', '{"selling_price":"11000.00","cost_price":"6000.00"}', 'http://localhost/t/x/products/1', $this->admin->id, '2026-11-20 09:00:00'),
                $audit($dus->id, '{"cost_price":"70000.00"}', '{"cost_price":"72000.00"}', 'http://localhost/t/x/products/bulk-prices', $this->admin->id, '2026-11-21 10:00:00'),
                $audit($pcs->id, '{"name":"old"}', '{"name":"new"}', 'http://localhost/t/x/products/1', $this->admin->id, '2026-11-22 10:00:00'),
                $audit($removedUnitId, '{"selling_price":"1.00"}', '{"selling_price":"2.00"}', 'http://localhost/t/x/products/9', $this->admin->id, '2026-11-23 10:00:00'),
            ]);
        });

        $written = $this->store->run(fn () => app(PriceHistoryBackfill::class)->run());

        $this->assertSame(2, $written);
        $this->assertSame([
            ['PCS', 'selling', '10000.00', '11000.00', 'manual', null],
            ['DUS', 'purchase', '70000.00', '72000.00', 'manual', 'Ubah harga massal'],
        ], $this->historyOf($product));

        $rows = $this->store->run(fn () => PriceHistory::query()->orderBy('id')->get()->map(fn (PriceHistory $history): array => [$history->user_name, $history->created_at->format('Y-m-d H:i:s'), $history->type, $history->source])->all());
        $this->assertSame([$this->admin->name, '2026-11-20 09:00:00'], [$rows[0][0], $rows[0][1]]);
        $this->assertSame([PriceHistoryType::Purchase, PriceHistorySource::Manual], [$rows[1][2], $rows[1][3]]);
    }
}
