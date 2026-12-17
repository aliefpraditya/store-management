<?php

namespace Tests\Feature\Tenancy;

use App\Enums\Permission;
use App\Enums\PurchasePaymentMethod;
use App\Enums\PurchaseStatus;
use App\Enums\ShipmentStatus;
use App\Enums\UserRole;
use App\Models\Carrier;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseAttachment;
use App\Models\PurchaseItem;
use App\Models\Shipment;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PurchaseService;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class PurchaseTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_purchases';

    private Store $store;

    private User $admin;

    private User $cashier;

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_purchases', 'receipt_prefix' => 'TPU']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
        $this->supplier = $this->store->run(fn (): Supplier => Supplier::factory()->create(['name' => 'PT Cat Jaya']));
    }

    private function url(string $name, array $parameters = []): string
    {
        return route("tenant.purchases.{$name}", ['tenant' => $this->store->code, ...$parameters]);
    }

    /**
     * A nota as the form sends it, with one line of 5 DUS (of 12 PCS) at 70.000; `$overrides` replaces any field.
     *
     * @return array<string, mixed>
     */
    private function body(Product $product, array $overrides = []): array
    {
        return [
            'client_uuid' => (string) Str::uuid(),
            'supplier_id' => $this->supplier->id,
            'supplier_document_number' => 'INV-001',
            'purchase_date' => today()->toDateString(),
            'warehouse_id' => $this->mainWarehouse()->id,
            'items' => [['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 5, 'unit_cost' => 70000]],
            ...$overrides,
        ];
    }

    private function onlyPurchase(): Purchase
    {
        return $this->store->run(fn (): Purchase => Purchase::query()->sole());
    }

    private function draft(Product $product, array $overrides = []): Purchase
    {
        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, $overrides))->assertSessionHasNoErrors();

        return $this->store->run(fn (): Purchase => Purchase::query()->latest('id')->firstOrFail());
    }

    /** Confirms a draft as the Konfirmasi button does; paying is a separate step, see {@see self::markPaid()}. */
    private function confirm(Purchase $draft): void
    {
        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $draft->id]))->assertSessionHasNoErrors()->assertSessionMissing('error');
    }

    /**
     * Marks a confirmed nota as paid, as the payment window sends it.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function markPaid(Purchase $purchase, array $overrides = []): void
    {
        $this->actingAs($this->admin)->post($this->url('pay', ['purchase' => $purchase->id]), ['payment_method' => 'transfer', 'paid_date' => today()->toDateString(), ...$overrides])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
    }

    /** A draft whose only line is free, as a supplier's replacement nota is: nothing to pay. */
    private function freeDraft(Product $product): Purchase
    {
        return $this->draft($product, ['supplier_document_number' => 'INV-GANTI', 'items' => [['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 2, 'unit_cost' => 0]]]);
    }

    /** One confirmed nota from the default supplier with a single line, dated `$date`. */
    private function orderedLine(Product $product, string $documentNumber, CarbonInterface $date, string $unitCode, int $quantity, int $unitCost): void
    {
        $draft = $this->draft($product, [
            'supplier_document_number' => $documentNumber,
            'purchase_date' => $date->toDateString(),
            'items' => [['product_id' => $product->id, 'unit_code' => $unitCode, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ]);
        $this->confirm($draft);
    }

    private function statusOf(Purchase $purchase): PurchaseStatus
    {
        return $this->store->run(fn (): PurchaseStatus => Purchase::query()->findOrFail($purchase->id)->status);
    }

    public function test_only_users_who_may_manage_purchases_can_open_them(): void
    {
        $purchase = $this->draft($this->sellableProduct());

        foreach (['index' => [], 'create' => [], 'show' => ['purchase' => $purchase->id]] as $name => $parameters) {
            $this->actingAs($this->cashier)->get($this->url($name, $parameters))->assertForbidden();
            $this->actingAs($this->admin)->get($this->url($name, $parameters))->assertOk();
        }

        $this->actingAs($this->cashier)->post($this->url('store'), $this->body($this->sellableProduct('Lain')))->assertForbidden();
    }

    public function test_a_draft_keeps_each_line_in_the_unit_it_was_bought_in_and_in_the_base_unit(): void
    {
        $product = $this->sellableProduct();

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, [
            'items' => [
                ['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 5, 'unit_cost' => 70000],
                ['product_id' => $product->id, 'unit_code' => 'PCS', 'quantity' => '3.5', 'unit_cost' => '6000.50', 'notes' => 'eceran'],
            ],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $purchase = $this->onlyPurchase();
        $items = $this->store->run(fn () => $purchase->items()->orderBy('id')->get());

        $this->assertSame(PurchaseStatus::Draft, $purchase->status);
        $this->assertSame('PB/TPU/'.today()->format('ym').'/0001', $purchase->number);
        $this->assertSame('371001.75', $purchase->total_amount);
        $this->assertSame(['DUS', '12.000', '5.000', '60.000', '70000.00', '5833.3333', '350000.00'], [$items[0]->unit_code, $items[0]->conversion_factor, $items[0]->quantity, $items[0]->base_quantity, $items[0]->unit_cost, $items[0]->base_unit_cost, $items[0]->subtotal]);
        $this->assertSame(['PCS', '1.000', '3.500', '3.500', '6000.50', '6000.5000', '21001.75'], [$items[1]->unit_code, $items[1]->conversion_factor, $items[1]->quantity, $items[1]->base_quantity, $items[1]->unit_cost, $items[1]->base_unit_cost, $items[1]->subtotal]);
        $this->assertSame('eceran', $items[1]->notes);
    }

    public function test_a_purchase_delivered_by_the_store_keeps_no_carrier(): void
    {
        $carrier = $this->store->run(fn (): Carrier => Carrier::factory()->create());

        $purchase = $this->draft($this->sellableProduct(), ['carrier_id' => $carrier->id, 'is_delivered_by_store' => true]);

        $this->assertTrue($purchase->is_delivered_by_store);
        $this->assertNull($purchase->carrier_id);
        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $purchase->id]))->assertInertia(fn (Assert $page) => $page
            ->where('purchase.is_delivered_by_store', true)
            ->where('purchase.carrier_name', 'Armada toko'));
    }

    public function test_confirming_a_purchase_delivered_by_the_store_ships_it_without_a_carrier_into_the_warehouse_queue(): void
    {
        $purchase = $this->draft($this->sellableProduct(), ['is_delivered_by_store' => true]);

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $purchase->id]))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Nota dikonfirmasi. Barang dan harganya sekarang terkunci. Barang menunggu diterima di Penerimaan Gudang.');

        $shipped = $this->store->run(fn (): Purchase => Purchase::query()->findOrFail($purchase->id));
        $this->assertSame(PurchaseStatus::Shipped, $shipped->status);

        $shipment = $this->store->run(fn (): Shipment => Shipment::query()->sole());
        $this->assertSame($shipment->id, $shipped->shipment_id);
        $this->assertNull($shipment->carrier_id);
        $this->assertSame(ShipmentStatus::Shipped, $shipment->status);
        $this->assertSame(today()->toDateString(), $shipment->departure_date->toDateString());

        $load = $this->store->run(fn () => $shipment->containers()->with('lines')->sole());
        $this->assertNull($load->number);
        $this->assertSame(['5.000', '60.000', '0.00'], [$load->lines->sole()->quantity, $load->lines->sole()->base_quantity, $load->lines->sole()->freight_cost]);

        $this->actingAs($this->admin)->get(route('tenant.goods-receipts.index', ['tenant' => $this->store->code]))->assertInertia(fn (Assert $page) => $page
            ->has('waiting_containers', 1)
            ->where('waiting_containers.0.carrier_name', 'Armada toko')
            ->where('waiting_containers.0.is_delivered_by_store', true)
            ->where('waiting_containers.0.number', '(tanpa nomor)'));
        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $purchase->id]))->assertInertia(fn (Assert $page) => $page
            ->where('purchase.status', 'shipped')
            ->where('purchase.is_cancellable', false)
            ->where('purchase.shipment_number', $shipment->number));
    }

    public function test_confirming_a_free_purchase_delivered_by_the_store_ships_it_too(): void
    {
        $product = $this->sellableProduct();
        $purchase = $this->draft($product, ['is_delivered_by_store' => true, 'items' => [['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 2, 'unit_cost' => 0]]]);

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $purchase->id]))->assertSessionHasNoErrors();

        $this->assertSame(PurchaseStatus::Shipped, $this->statusOf($purchase));
        $this->assertSame(1, $this->store->run(fn (): int => Shipment::query()->whereNull('carrier_id')->count()));
    }

    public function test_a_purchase_that_is_not_delivered_by_the_store_waits_to_be_put_in_a_shipment(): void
    {
        $purchase = $this->draft($this->sellableProduct());

        $this->confirm($purchase);

        $this->assertSame(PurchaseStatus::Ordered, $this->statusOf($purchase));
        $this->assertSame(0, $this->store->run(fn (): int => Shipment::query()->count()));
    }

    public function test_the_form_tells_which_suppliers_the_store_delivers_from_itself(): void
    {
        $this->store->run(function (): void {
            Supplier::factory()->create(['name' => 'Toko Sekota', 'is_delivered_by_store' => true]);
            Supplier::factory()->create(['name' => 'Pabrik Jauh']);
        });

        $this->actingAs($this->admin)->get($this->url('create'))->assertInertia(fn (Assert $page) => $page
            ->where('suppliers', fn ($suppliers): bool => collect($suppliers)->pluck('is_delivered_by_store', 'name')->only(['Toko Sekota', 'Pabrik Jauh'])->all() == ['Toko Sekota' => true, 'Pabrik Jauh' => false]));
    }

    public function test_the_form_carries_what_the_new_supplier_window_needs(): void
    {
        $this->actingAs($this->admin)->get($this->url('create'))->assertInertia(fn (Assert $page) => $page
            ->where('supplier_store_url', route('tenant.suppliers.store', ['tenant' => $this->store->code]))
            ->has('regions.provinces')
            ->has('regions.cities'));
    }

    public function test_the_form_carries_what_the_new_carrier_window_and_the_supplier_list_need(): void
    {
        $this->actingAs($this->admin)->get($this->url('create'))->assertInertia(fn (Assert $page) => $page
            ->where('carrier_store_url', route('tenant.carriers.store', ['tenant' => $this->store->code]))
            ->where('supplier_products_url', $this->url('supplier-products'))
            ->has('carrier_types'));
    }

    public function test_the_product_search_for_a_nota_gives_the_stock_and_keeps_an_empty_shelf_in_name_order(): void
    {
        $this->sellableProduct('Pipa A', '0');
        $this->sellableProduct('Pipa B', '30');
        $this->sellableProduct('Pipa C', '5');
        $search = fn (array $query) => $this->actingAs($this->admin)->getJson(route('tenant.products.search', ['tenant' => $this->store->code, 'q' => 'Pipa', ...$query]))->assertOk();

        $withInfo = $search(['stock_info' => 1]);
        $this->assertSame(['Pipa A', 'Pipa B', 'Pipa C'], $withInfo->json('data.*.name'));
        $this->assertSame([0.0, 30.0, 5.0], array_map('floatval', $withInfo->json('data.*.stock')));

        $this->assertSame(['Pipa A', 'Pipa B'], $search(['stock_info' => 1, 'limit' => 2])->json('data.*.name'));
    }

    public function test_the_products_ordered_from_a_supplier_before_come_with_their_latest_unit_and_price(): void
    {
        $paint = $this->sellableProduct('Cat Tembok', '40');
        $brush = $this->sellableProduct('Kuas');
        $cancelledOnly = $this->sellableProduct('Roller');
        $otherSupplierOnly = $this->sellableProduct('Lem');
        $otherSupplier = $this->store->run(fn (): Supplier => Supplier::factory()->create(['name' => 'CV Lain']));

        $this->orderedLine($paint, 'INV-001', today()->subDays(3), 'DUS', 5, 70000);
        $this->orderedLine($brush, 'INV-002', today()->subDays(2), 'PCS', 10, 6500);
        $this->orderedLine($paint, 'INV-003', today()->subDay(), 'PCS', 12, 6200);
        $this->orderedLine($paint, 'INV-004', today()->subDays(10), 'DUS', 1, 1000);
        $cancelled = $this->draft($cancelledOnly, ['supplier_document_number' => 'INV-005']);
        $this->actingAs($this->admin)->post($this->url('cancel', ['purchase' => $cancelled->id]), ['reason' => 'Salah input'])->assertSessionHasNoErrors();
        $this->draft($otherSupplierOnly, ['supplier_id' => $otherSupplier->id]);

        $response = $this->actingAs($this->admin)->getJson($this->url('supplier-products', ['supplier' => $this->supplier->id]))->assertOk();

        $this->assertSame(['Cat Tembok', 'Kuas'], $response->json('data.*.name'));
        $this->assertSame(['PCS', 'PCS'], $response->json('data.*.last_unit_code'));
        $this->assertSame([6200.0, 6500.0], array_map('floatval', $response->json('data.*.last_unit_cost')));
        $this->assertSame(today()->subDay()->toDateString(), $response->json('data.0.last_purchased_on'));
        $this->assertSame(40.0, (float) $response->json('data.0.stock'));
        $this->assertFalse($response->json('has_more'));
    }

    public function test_the_products_ordered_before_leave_out_a_nota_that_is_still_a_draft(): void
    {
        $this->draft($this->sellableProduct('Cat Draft'));

        $this->actingAs($this->admin)->getJson($this->url('supplier-products', ['supplier' => $this->supplier->id]))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_products_ordered_before_leave_out_an_item_that_is_no_longer_sold(): void
    {
        $product = $this->sellableProduct('Cat Lama');
        $this->orderedLine($product, 'INV-001', today(), 'DUS', 5, 70000);
        $this->store->run(fn () => Product::query()->whereKey($product->id)->update(['is_active' => false]));

        $this->actingAs($this->admin)->getJson($this->url('supplier-products', ['supplier' => $this->supplier->id]))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_ordered_products_are_cut_at_the_limit_with_the_newest_kept(): void
    {
        $older = $this->sellableProduct('Cat Lama');
        $newer = $this->sellableProduct('Cat Baru');
        $this->orderedLine($older, 'INV-001', today()->subDays(2), 'DUS', 5, 70000);
        $this->orderedLine($newer, 'INV-002', today()->subDay(), 'DUS', 5, 70000);

        $items = $this->store->run(fn () => app(PurchaseService::class)->lastOrderedFrom($this->supplier, 1));

        $this->assertSame([$newer->id], $items->pluck('product_id')->all());
    }

    public function test_looking_up_what_was_ordered_before_needs_a_known_supplier(): void
    {
        $this->actingAs($this->admin)->getJson($this->url('supplier-products'))->assertUnprocessable()->assertJsonValidationErrors('supplier');
        $this->actingAs($this->admin)->getJson($this->url('supplier-products', ['supplier' => 999999]))->assertUnprocessable()->assertJsonValidationErrors('supplier');
    }

    public function test_only_users_who_may_manage_purchases_can_look_up_what_was_ordered_before(): void
    {
        $this->actingAs($this->cashier)->getJson($this->url('supplier-products', ['supplier' => $this->supplier->id]))->assertForbidden();
    }

    public function test_editing_a_draft_gives_the_stock_of_each_line_s_product(): void
    {
        $product = $this->sellableProduct('Cat Tembok', '40');
        $purchase = $this->draft($product);

        $this->actingAs($this->admin)->get($this->url('edit', ['purchase' => $purchase->id]))->assertInertia(fn (Assert $page) => $page
            ->where('purchase.items.0.product.stock', fn ($stock): bool => (float) $stock === 40.0)
            ->has('purchase.items.0.product.unit_options'));
    }

    public function test_a_nota_changes_no_stock_and_no_cost_price(): void
    {
        $product = $this->sellableProduct(stockInPieces: '100');

        $this->draft($product);

        $this->assertSame('100.000', $this->store->run(fn (): string => (string) $product->stocks()->sole()->quantity));
        $this->assertSame('6000.00', $this->store->run(fn (): string => (string) Product::query()->findOrFail($product->id)->cost_price));
    }

    public function test_sending_the_same_nota_twice_makes_only_one(): void
    {
        $product = $this->sellableProduct();
        $body = $this->body($product);

        $this->actingAs($this->admin)->post($this->url('store'), $body)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url('store'), $body)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->store->run(fn (): int => Purchase::query()->count()));
        $this->assertSame(1, $this->store->run(fn (): int => PurchaseItem::query()->count()));
    }

    public function test_the_marker_of_someone_elses_nota_is_refused(): void
    {
        $product = $this->sellableProduct();
        $body = $this->body($product);
        $this->actingAs($this->admin)->post($this->url('store'), $body)->assertSessionHasNoErrors();

        $otherAdmin = $this->storeUser(UserRole::StoreAdmin);
        $this->actingAs($otherAdmin)->post($this->url('store'), $body)->assertSessionHas('error', 'Nota ini sudah dibuat oleh orang lain. Muat ulang layar lalu coba lagi.');

        $this->assertSame(1, $this->store->run(fn (): int => Purchase::query()->count()));
    }

    public function test_the_numbers_run_on_in_a_month(): void
    {
        $product = $this->sellableProduct();

        $this->draft($product, ['supplier_document_number' => 'A-1']);
        $second = $this->draft($product, ['supplier_document_number' => 'A-2']);

        $this->assertSame('PB/TPU/'.today()->format('ym').'/0002', $second->number);
    }

    public function test_a_nota_needs_a_supplier_a_sellable_warehouse_a_date_and_at_least_one_line(): void
    {
        $product = $this->sellableProduct();
        $deadStockWarehouseId = $this->store->run(fn (): int => Warehouse::query()->where('type', 'dead_stock')->value('id'));

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['supplier_id' => null, 'purchase_date' => '', 'items' => []]))
            ->assertSessionHasErrors(['supplier_id' => 'Pilih supplier.', 'purchase_date' => 'Isi tanggal nota.', 'items' => 'Tambahkan minimal satu barang.']);
        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['warehouse_id' => $deadStockWarehouseId]))
            ->assertSessionHasErrors(['warehouse_id' => 'Gudang tujuan harus gudang jual yang aktif.']);
        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['expected_date' => today()->subDay()->toDateString()]))
            ->assertSessionHasErrors(['expected_date' => 'Perkiraan tiba di ekspedisi tidak boleh sebelum tanggal nota.']);

        $this->assertSame(0, $this->store->run(fn (): int => Purchase::query()->count()));
    }

    private function carrier(string $name = 'Ekspedisi Laut Jaya', bool $isActive = true): Carrier
    {
        return $this->store->run(fn (): Carrier => Carrier::factory()->create(['name' => $name, 'is_active' => $isActive]));
    }

    public function test_the_form_gives_each_supplier_and_carrier_with_its_city_so_the_matching_carrier_can_be_suggested(): void
    {
        $this->store->run(function (): void {
            $this->supplier->update(['city' => 'Surabaya']);
            Carrier::factory()->create(['name' => 'Trans Papua', 'city' => 'Surabaya']);
        });

        $this->actingAs($this->admin)->get($this->url('create'))->assertInertia(fn (Assert $page) => $page
            ->where('suppliers.0.city', 'Surabaya')
            ->where('carriers.0.name', 'Trans Papua')
            ->where('carriers.0.city', 'Surabaya'));
    }

    public function test_the_list_can_be_narrowed_to_one_carrier_and_shows_it(): void
    {
        $product = $this->sellableProduct();
        $viaLautJaya = $this->draft($product, ['carrier_id' => $this->carrier()->id, 'supplier_document_number' => 'INV-LAUT']);
        $withoutCarrier = $this->draft($product, ['supplier_document_number' => 'INV-TANPA']);
        $carrierId = $this->store->run(fn (): int => Purchase::query()->findOrFail($viaLautJaya->id)->carrier_id);

        $this->actingAs($this->admin)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->has('purchases.data', 2)->has('carriers', 1));
        $this->actingAs($this->admin)->get($this->url('index', ['carrier' => $carrierId]))->assertInertia(fn (Assert $page) => $page
            ->has('purchases.data', 1)
            ->where('purchases.data.0.number', $viaLautJaya->number)
            ->where('purchases.data.0.carrier_name', 'Ekspedisi Laut Jaya')
            ->where('filters.carrier', $carrierId));

        $this->assertNotSame($viaLautJaya->number, $withoutCarrier->number);
    }

    public function test_a_nota_saves_when_the_browser_sends_an_empty_attachments_field(): void
    {
        $product = $this->sellableProduct();

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['attachments' => '', 'carrier_id' => '']))->assertSessionHasNoErrors();

        $this->assertSame(0, $this->store->run(fn (): int => $this->onlyPurchase()->attachments()->count()));
    }

    public function test_a_nota_can_name_the_carrier_it_is_sent_with(): void
    {
        $carrier = $this->carrier();

        $draft = $this->draft($this->sellableProduct(), ['carrier_id' => $carrier->id, 'expected_date' => today()->addDays(3)->toDateString()]);

        $this->assertSame($carrier->id, $this->store->run(fn (): ?int => Purchase::query()->findOrFail($draft->id)->carrier_id));
        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $draft->id]))->assertInertia(fn (Assert $page) => $page->where('purchase.carrier_name', 'Ekspedisi Laut Jaya'));
    }

    public function test_the_carrier_is_optional_and_can_be_cleared_from_a_draft(): void
    {
        $product = $this->sellableProduct();
        $draft = $this->draft($product);
        $this->assertNull($this->store->run(fn (): ?int => Purchase::query()->findOrFail($draft->id)->carrier_id));

        $body = $this->body($product, ['carrier_id' => $this->carrier()->id]);
        unset($body['client_uuid']);
        $this->actingAs($this->admin)->put($this->url('update', ['purchase' => $draft->id]), $body)->assertSessionHasNoErrors();
        $this->assertNotNull($this->store->run(fn (): ?int => Purchase::query()->findOrFail($draft->id)->carrier_id));

        unset($body['carrier_id']);
        $this->actingAs($this->admin)->put($this->url('update', ['purchase' => $draft->id]), $body)->assertSessionHasNoErrors();
        $this->assertNull($this->store->run(fn (): ?int => Purchase::query()->findOrFail($draft->id)->carrier_id));
    }

    public function test_a_switched_off_carrier_cannot_be_newly_chosen_but_stays_on_the_nota_that_has_it(): void
    {
        $product = $this->sellableProduct();
        $carrier = $this->carrier();
        $draft = $this->draft($product, ['carrier_id' => $carrier->id]);
        $this->store->run(fn () => $carrier->update(['is_active' => false]));

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['supplier_document_number' => 'INV-002', 'carrier_id' => $carrier->id]))
            ->assertSessionHasErrors(['carrier_id' => 'Ekspedisi tidak ditemukan atau sudah nonaktif.']);

        $body = $this->body($product, ['notes' => 'Tetap', 'carrier_id' => $carrier->id]);
        unset($body['client_uuid']);
        $this->actingAs($this->admin)->put($this->url('update', ['purchase' => $draft->id]), $body)->assertSessionHasNoErrors();
    }

    public function test_the_form_offers_the_active_carriers_and_the_one_the_nota_already_has(): void
    {
        $this->carrier('Ekspedisi Aktif');
        $switchedOff = $this->carrier('Ekspedisi Lama');
        $draft = $this->draft($this->sellableProduct(), ['carrier_id' => $switchedOff->id]);
        $this->store->run(fn () => $switchedOff->update(['is_active' => false]));
        $this->carrier('Ekspedisi Mati', isActive: false);
        $names = fn (array $expected) => fn (Assert $page) => $page->where('carriers', fn ($rows) => collect($rows)->pluck('name')->all() === $expected);

        $this->actingAs($this->admin)->get($this->url('create'))->assertInertia($names(['Ekspedisi Aktif']));
        $this->actingAs($this->admin)->get($this->url('edit', ['purchase' => $draft->id]))->assertInertia($names(['Ekspedisi Aktif', 'Ekspedisi Lama']));
    }

    public function test_a_supplier_nota_can_list_free_goods_at_price_zero(): void
    {
        $product = $this->sellableProduct();

        $draft = $this->draft($product, ['supplier_document_number' => 'INV-GANTI', 'items' => [['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 2, 'unit_cost' => 0]]]);

        $item = $this->store->run(fn (): PurchaseItem => PurchaseItem::query()->where('purchase_id', $draft->id)->sole());

        $this->assertSame(['0.00', '0.0000', '0.00'], [$item->unit_cost, $item->base_unit_cost, $item->subtotal]);
        $this->assertSame('0.00', $this->store->run(fn (): string => (string) Purchase::query()->findOrFail($draft->id)->total_amount));
    }

    public function test_quantities_and_prices_must_be_positive_numbers_within_their_decimals(): void
    {
        $product = $this->sellableProduct();

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['items' => [['product_id' => $product->id, 'unit_code' => 'PCS', 'quantity' => 0, 'unit_cost' => -1]]]))
            ->assertSessionHasErrors(['items.0.quantity' => 'Jumlah harus lebih dari nol.', 'items.0.unit_cost' => 'Harga tidak boleh negatif.']);
        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['items' => [['product_id' => $product->id, 'unit_code' => 'PCS', 'quantity' => '1.2345', 'unit_cost' => '10.123']]]))
            ->assertSessionHasErrors(['items.0.quantity' => 'Jumlah maksimal 3 angka desimal.', 'items.0.unit_cost' => 'Harga maksimal 2 angka desimal.']);
    }

    public function test_a_draft_keeps_lines_whose_quantity_or_price_is_still_empty(): void
    {
        $product = $this->sellableProduct();

        $draft = $this->draft($product, ['items' => [
            ['product_id' => $product->id, 'unit_code' => 'PCS', 'quantity' => '', 'unit_cost' => ''],
            ['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 3, 'unit_cost' => ''],
        ]]);

        $items = $this->store->run(fn () => PurchaseItem::query()->where('purchase_id', $draft->id)->orderBy('id')->get());

        $this->assertSame([null, null, null, null, null], [$items[0]->quantity, $items[0]->base_quantity, $items[0]->unit_cost, $items[0]->base_unit_cost, $items[0]->subtotal]);
        $this->assertSame(['3.000', '36.000', null, null, null], [$items[1]->quantity, $items[1]->base_quantity, $items[1]->unit_cost, $items[1]->base_unit_cost, $items[1]->subtotal]);
        $this->assertSame('0.00', $this->store->run(fn (): string => (string) Purchase::query()->findOrFail($draft->id)->total_amount));
    }

    public function test_the_total_of_a_draft_counts_only_the_lines_that_are_complete(): void
    {
        $product = $this->sellableProduct();

        $draft = $this->draft($product, ['items' => [
            ['product_id' => $product->id, 'unit_code' => 'PCS', 'quantity' => '', 'unit_cost' => 500],
            ['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 2, 'unit_cost' => 70000],
        ]]);

        $this->assertSame('140000.00', $this->store->run(fn (): string => (string) Purchase::query()->findOrFail($draft->id)->total_amount));
    }

    public function test_a_nota_with_a_line_still_empty_cannot_be_confirmed_until_it_is_filled_in(): void
    {
        $product = $this->sellableProduct();
        $draft = $this->draft($product, ['items' => [
            ['product_id' => $product->id, 'unit_code' => 'PCS', 'quantity' => '', 'unit_cost' => 1000],
            ['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 2, 'unit_cost' => ''],
        ]]);
        $message = 'Ada 2 barang di nota yang jumlah atau harganya belum diisi. Lengkapi lewat Ubah, lalu konfirmasi lagi.';

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $draft->id]))->assertSessionHas('error', $message);
        $this->assertSame(PurchaseStatus::Draft, $this->statusOf($draft));

        $body = $this->body($product, ['items' => [
            ['product_id' => $product->id, 'unit_code' => 'PCS', 'quantity' => 4, 'unit_cost' => 1000],
            ['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 2, 'unit_cost' => 70000],
        ]]);
        unset($body['client_uuid']);
        $this->actingAs($this->admin)->put($this->url('update', ['purchase' => $draft->id]), $body)->assertSessionHasNoErrors();

        $this->confirm($draft);
        $this->assertSame(PurchaseStatus::Ordered, $this->statusOf($draft));
    }

    public function test_a_price_of_zero_is_filled_in_so_a_free_line_can_be_confirmed(): void
    {
        $product = $this->sellableProduct();
        $draft = $this->draft($product, ['items' => [['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 2, 'unit_cost' => '']]]);

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $draft->id]))->assertSessionHas('error');
        $this->assertSame(PurchaseStatus::Draft, $this->statusOf($draft));
    }

    public function test_the_screens_tell_which_draft_lines_are_still_empty(): void
    {
        $product = $this->sellableProduct();
        $draft = $this->draft($product, ['items' => [['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => '', 'unit_cost' => 70000]]]);

        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $draft->id]))
            ->assertInertia(fn (Assert $page) => $page->where('purchase.has_incomplete_items', true)->where('purchase.items.0.quantity', null)->where('purchase.items.0.subtotal', null));
        $this->actingAs($this->admin)->get($this->url('edit', ['purchase' => $draft->id]))
            ->assertInertia(fn (Assert $page) => $page->where('purchase.items.0.quantity', null)->where('purchase.items.0.unit_cost', '70000.00'));
    }

    public function test_a_product_can_be_on_a_nota_once_per_unit(): void
    {
        $product = $this->sellableProduct();
        $line = ['product_id' => $product->id, 'unit_code' => 'DUS', 'quantity' => 1, 'unit_cost' => 70000];

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['items' => [$line, $line]]))
            ->assertSessionHas('error', 'Kuas dalam satuan DUS muncul dua kali di nota. Gabungkan jadi satu baris.');

        $this->assertSame(0, $this->store->run(fn (): int => Purchase::query()->count()));
    }

    public function test_a_unit_the_product_does_not_have_is_refused(): void
    {
        $product = $this->sellableProduct();

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['items' => [['product_id' => $product->id, 'unit_code' => 'ROL', 'quantity' => 1, 'unit_cost' => 1000]]]))
            ->assertSessionHas('error', 'Satuan ROL bukan satuan barang Kuas.');
    }

    public function test_an_inactive_product_and_a_damaged_goods_product_cannot_be_bought(): void
    {
        $inactive = $this->sellableProduct('Lama', productAttributes: ['is_active' => false]);
        $damaged = $this->sellableProduct('Kuas DG', productAttributes: ['is_damaged_goods' => true]);

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($inactive))
            ->assertSessionHas('error', 'Barang Lama sudah dinonaktifkan, jadi tidak bisa dibeli. Aktifkan dulu di Daftar Barang.');
        $this->actingAs($this->admin)->post($this->url('store'), $this->body($damaged))
            ->assertSessionHas('error', 'Kuas DG adalah barang DG (rusak) yang dibuat dari stok sendiri, jadi tidak dibeli dari supplier.');
    }

    public function test_an_inactive_supplier_cannot_be_bought_from(): void
    {
        $product = $this->sellableProduct();
        $this->store->run(fn () => $this->supplier->forceFill(['is_active' => false])->save());

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product))
            ->assertSessionHas('error', 'Supplier ini sudah dinonaktifkan. Pilih supplier lain atau aktifkan kembali.');
    }

    public function test_a_suppliers_nota_number_is_used_once_unless_the_first_was_cancelled(): void
    {
        $product = $this->sellableProduct();
        $first = $this->draft($product);

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product))
            ->assertSessionHasErrors(['supplier_document_number' => 'Nomor nota supplier ini sudah dipakai di nota lain dari supplier yang sama.']);

        $otherSupplier = $this->store->run(fn (): Supplier => Supplier::factory()->create());
        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['supplier_id' => $otherSupplier->id]))->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->post($this->url('cancel', ['purchase' => $first->id]), ['reason' => 'Salah input'])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product))->assertSessionHasNoErrors();
    }

    public function test_a_draft_can_be_changed_and_its_lines_are_replaced(): void
    {
        $product = $this->sellableProduct();
        $other = $this->sellableProduct('Cat');
        $draft = $this->draft($product);

        $body = $this->body($other, ['items' => [['product_id' => $other->id, 'unit_code' => 'PCS', 'quantity' => 24, 'unit_cost' => 5000]]]);
        unset($body['client_uuid']);

        $this->actingAs($this->admin)->put($this->url('update', ['purchase' => $draft->id]), $body)->assertRedirect($this->url('show', ['purchase' => $draft->id]))->assertSessionHasNoErrors();

        $items = $this->store->run(fn () => PurchaseItem::query()->where('purchase_id', $draft->id)->get());

        $this->assertCount(1, $items);
        $this->assertSame($other->id, $items[0]->product_id);
        $this->assertSame('120000.00', $this->store->run(fn (): string => (string) Purchase::query()->findOrFail($draft->id)->total_amount));
    }

    public function test_a_confirmed_nota_is_locked(): void
    {
        $product = $this->sellableProduct();
        $draft = $this->draft($product);
        $this->confirm($draft);

        $body = $this->body($product);
        unset($body['client_uuid']);

        $this->actingAs($this->admin)->put($this->url('update', ['purchase' => $draft->id]), $body)
            ->assertSessionHas('error', 'Nota ini sudah dikonfirmasi, jadi tidak bisa diubah lagi. Batalkan lalu buat nota baru bila ada yang salah.');
        $this->actingAs($this->admin)->get($this->url('edit', ['purchase' => $draft->id]))->assertRedirect($this->url('show', ['purchase' => $draft->id]));
    }

    public function test_confirming_a_nota_with_nothing_to_pay_turns_it_into_an_order_once_without_a_payment(): void
    {
        $draft = $this->freeDraft($this->sellableProduct());

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $draft->id]))->assertSessionHasNoErrors();

        $purchase = $this->onlyPurchase();
        $this->assertSame(PurchaseStatus::Ordered, $purchase->status);
        $this->assertSame($this->admin->id, $purchase->confirmed_by);
        $this->assertNotNull($purchase->confirmed_at);
        $this->assertFalse($purchase->isPaid());

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $draft->id]))->assertSessionHas('error', 'Hanya nota draft yang bisa dikonfirmasi.');
    }

    public function test_a_nota_with_a_bill_is_confirmed_without_paying_and_is_marked_as_awaiting_payment(): void
    {
        $draft = $this->draft($this->sellableProduct());

        $this->confirm($draft);

        $purchase = $this->onlyPurchase();
        $this->assertSame(PurchaseStatus::Ordered, $purchase->status);
        $this->assertFalse($purchase->isPaid());
        $this->assertTrue($purchase->isAwaitingPayment());

        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $draft->id]))->assertInertia(fn (Assert $page) => $page
            ->where('purchase.is_paid', false)
            ->where('purchase.is_awaiting_payment', true)
            ->where('purchase.can_pay', true));
        $this->actingAs($this->admin)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->where('purchases.data.0.is_awaiting_payment', true));
    }

    public function test_a_draft_a_free_nota_and_a_cancelled_one_are_not_awaiting_payment(): void
    {
        $product = $this->sellableProduct();
        $draft = $this->draft($product);
        $free = $this->freeDraft($product);
        $this->confirm($free);
        $cancelled = $this->draft($product, ['supplier_document_number' => 'INV-BATAL']);
        $this->actingAs($this->admin)->post($this->url('cancel', ['purchase' => $cancelled->id]), ['reason' => 'Salah input'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url('index', ['payment' => 'unpaid']))->assertInertia(fn (Assert $page) => $page->has('purchases.data', 0));
        $this->assertFalse($this->store->run(fn (): bool => Purchase::query()->findOrFail($draft->id)->isAwaitingPayment()));
    }

    public function test_the_list_can_be_narrowed_to_the_notas_still_unpaid_or_already_paid(): void
    {
        $product = $this->sellableProduct();
        $unpaid = $this->draft($product, ['supplier_document_number' => 'INV-BELUM']);
        $paid = $this->draft($product, ['supplier_document_number' => 'INV-LUNAS']);
        $this->confirm($unpaid);
        $this->confirm($paid);
        $this->markPaid($paid);

        $numbers = fn (array $expected) => fn (Assert $page) => $page->where('purchases.data', fn ($rows) => collect($rows)->pluck('number')->all() === $expected);

        $this->actingAs($this->admin)->get($this->url('index', ['payment' => 'unpaid']))->assertInertia($numbers([$unpaid->number]));
        $this->actingAs($this->admin)->get($this->url('index', ['payment' => 'paid']))->assertInertia($numbers([$paid->number]));
        $this->actingAs($this->admin)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->has('purchases.data', 2));
    }

    public function test_marking_a_confirmed_nota_paid_records_the_payment_in_full_and_leaves_the_order_as_it_is(): void
    {
        $draft = $this->draft($this->sellableProduct());
        $this->confirm($draft);

        $this->markPaid($draft, ['payment_method' => 'cash', 'paid_date' => today()->subDay()->toDateString(), 'payment_notes' => ' Lunas ']);

        $purchase = $this->onlyPurchase();
        $this->assertSame(PurchaseStatus::Ordered, $purchase->status);
        $this->assertTrue($purchase->isPaid());
        $this->assertFalse($purchase->isAwaitingPayment());
        $this->assertSame('350000.00', $purchase->paid_amount);
        $this->assertSame(PurchasePaymentMethod::Cash, $purchase->payment_method);
        $this->assertSame(today()->subDay()->toDateString(), $purchase->paid_date->toDateString());
        $this->assertSame('Lunas', $purchase->payment_notes);
        $this->assertSame($this->admin->id, $purchase->paid_by);
        $this->assertSame($this->admin->id, $purchase->confirmed_by);

        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $draft->id]))->assertInertia(fn (Assert $page) => $page
            ->where('purchase.is_paid', true)
            ->where('purchase.is_awaiting_payment', false)
            ->where('purchase.can_pay', false)
            ->where('purchase.payment_method_label', 'Tunai')
            ->where('purchase.paid_amount', '350000.00'));
        $this->actingAs($this->admin)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->where('purchases.data.0.is_paid', true));
    }

    public function test_a_nota_can_be_marked_paid_while_the_goods_are_on_the_way_or_after_they_arrived(): void
    {
        $product = $this->sellableProduct();

        foreach ([PurchaseStatus::Shipped, PurchaseStatus::Completed] as $status) {
            $purchase = $this->draft($product, ['supplier_document_number' => "INV-{$status->value}"]);
            $this->confirm($purchase);
            $this->store->run(fn () => Purchase::query()->findOrFail($purchase->id)->forceFill(['status' => $status])->save());

            $this->markPaid($purchase);

            $this->assertTrue($this->store->run(fn (): bool => Purchase::query()->findOrFail($purchase->id)->isPaid()));
        }
    }

    public function test_a_nota_can_be_confirmed_and_paid_in_one_step(): void
    {
        $draft = $this->draft($this->sellableProduct());

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $draft->id]), ['is_paid' => true, 'payment_method' => 'cash', 'paid_date' => today()->toDateString(), 'payment_notes' => ' Lunas '])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        $purchase = $this->onlyPurchase();
        $this->assertSame(PurchaseStatus::Ordered, $purchase->status);
        $this->assertSame($this->admin->id, $purchase->confirmed_by);
        $this->assertTrue($purchase->isPaid());
        $this->assertSame('350000.00', $purchase->paid_amount);
        $this->assertSame(PurchasePaymentMethod::Cash, $purchase->payment_method);
        $this->assertSame('Lunas', $purchase->payment_notes);
        $this->assertSame($this->admin->id, $purchase->paid_by);
    }

    public function test_confirming_with_a_refused_payment_leaves_the_nota_a_draft(): void
    {
        $draft = $this->draft($this->sellableProduct());

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $draft->id]), ['is_paid' => true, 'payment_method' => '', 'paid_date' => ''])
            ->assertSessionHasErrors(['payment_method' => 'Pilih cara bayar.', 'paid_date' => 'Isi tanggal bayar.']);
        $this->assertSame(PurchaseStatus::Draft, $this->statusOf($draft));

        $free = $this->freeDraft($this->sellableProduct());
        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $free->id]), ['is_paid' => true, 'payment_method' => 'transfer', 'paid_date' => today()->toDateString()])
            ->assertSessionHas('error', 'Nota ini tidak punya tagihan, jadi tidak ada yang dibayar.');
        $this->assertSame(PurchaseStatus::Draft, $this->statusOf($free));
    }

    public function test_confirming_a_nota_as_paid_needs_the_paying_permission(): void
    {
        $draft = $this->draft($this->sellableProduct());
        $central = DB::connection('mysql');
        $central->table('permission_user')->insert(['user_id' => $this->cashier->id, 'permission_id' => $central->table('permissions')->where('name', Permission::PurchasesManage->value)->value('id')]);

        $this->actingAs($this->cashier)->get($this->url('show', ['purchase' => $draft->id]))->assertInertia(fn (Assert $page) => $page->where('purchase.can_pay_on_confirm', false));
        $this->actingAs($this->cashier)->post($this->url('confirm', ['purchase' => $draft->id]), ['is_paid' => true, 'payment_method' => 'transfer', 'paid_date' => today()->toDateString()])->assertForbidden();
        $this->assertSame(PurchaseStatus::Draft, $this->statusOf($draft));

        $this->actingAs($this->cashier)->post($this->url('confirm', ['purchase' => $draft->id]))->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertFalse($this->onlyPurchase()->isPaid());
    }

    public function test_only_a_draft_with_a_bill_offers_paying_when_it_is_confirmed(): void
    {
        $product = $this->sellableProduct();
        $draft = $this->draft($product);
        $free = $this->freeDraft($product);

        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $draft->id]))->assertInertia(fn (Assert $page) => $page->where('purchase.can_pay_on_confirm', true));
        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $free->id]))->assertInertia(fn (Assert $page) => $page->where('purchase.can_pay_on_confirm', false));

        $this->confirm($draft);
        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $draft->id]))->assertInertia(fn (Assert $page) => $page->where('purchase.can_pay_on_confirm', false));
    }

    public function test_a_nota_that_is_not_confirmed_or_is_cancelled_cannot_be_paid(): void
    {
        $product = $this->sellableProduct();
        $draft = $this->draft($product);
        $cancelled = $this->draft($product, ['supplier_document_number' => 'INV-BATAL']);
        $this->actingAs($this->admin)->post($this->url('cancel', ['purchase' => $cancelled->id]), ['reason' => 'Salah input'])->assertSessionHasNoErrors();
        $message = 'Pembayaran hanya bisa dicatat untuk nota yang sudah dikonfirmasi dan belum dibatalkan.';

        foreach ([$draft, $cancelled] as $purchase) {
            $this->actingAs($this->admin)->post($this->url('pay', ['purchase' => $purchase->id]), ['payment_method' => 'transfer', 'paid_date' => today()->toDateString()])
                ->assertSessionHas('error', $message);
            $this->assertFalse($this->store->run(fn (): bool => Purchase::query()->findOrFail($purchase->id)->isPaid()));
        }
    }

    public function test_a_nota_with_nothing_to_pay_cannot_be_paid(): void
    {
        $draft = $this->freeDraft($this->sellableProduct());
        $this->confirm($draft);

        $this->actingAs($this->admin)->post($this->url('pay', ['purchase' => $draft->id]), ['payment_method' => 'transfer', 'paid_date' => today()->toDateString()])
            ->assertSessionHas('error', 'Nota ini tidak punya tagihan, jadi tidak ada yang dibayar.');

        $this->assertFalse($this->onlyPurchase()->isPaid());
    }

    public function test_a_nota_is_paid_only_once(): void
    {
        $draft = $this->draft($this->sellableProduct());
        $this->confirm($draft);
        $this->markPaid($draft);

        $this->actingAs($this->admin)->post($this->url('pay', ['purchase' => $draft->id]), ['payment_method' => 'cash', 'paid_date' => today()->toDateString()])
            ->assertSessionHas('error', 'Nota ini sudah ditandai dibayar.');

        $this->assertSame(PurchasePaymentMethod::Transfer, $this->onlyPurchase()->payment_method);
    }

    public function test_a_payment_needs_a_known_method_and_a_date_that_is_not_in_the_future(): void
    {
        $draft = $this->draft($this->sellableProduct());

        $this->actingAs($this->admin)->post($this->url('pay', ['purchase' => $draft->id]), ['payment_method' => '', 'paid_date' => ''])
            ->assertSessionHasErrors(['payment_method' => 'Pilih cara bayar.', 'paid_date' => 'Isi tanggal bayar.']);
        $this->actingAs($this->admin)->post($this->url('pay', ['purchase' => $draft->id]), ['payment_method' => 'barter', 'paid_date' => today()->addDay()->toDateString()])
            ->assertSessionHasErrors(['payment_method' => 'Cara bayar tidak dikenal.', 'paid_date' => 'Tanggal bayar tidak boleh di masa depan.']);

        $this->assertSame(PurchaseStatus::Draft, $this->statusOf($draft));
    }

    public function test_paying_needs_its_own_permission_on_top_of_managing_purchases(): void
    {
        $draft = $this->draft($this->sellableProduct());
        $central = DB::connection('mysql');
        $central->table('permission_user')->insert(['user_id' => $this->cashier->id, 'permission_id' => $central->table('permissions')->where('name', Permission::PurchasesManage->value)->value('id')]);

        $this->actingAs($this->cashier)->get($this->url('show', ['purchase' => $draft->id]))->assertOk();
        $this->actingAs($this->cashier)->post($this->url('pay', ['purchase' => $draft->id]), ['payment_method' => 'transfer', 'paid_date' => today()->toDateString()])->assertForbidden();

        $this->assertSame(PurchaseStatus::Draft, $this->statusOf($draft));
    }

    public function test_a_nota_without_lines_or_with_a_switched_off_supplier_is_not_confirmed(): void
    {
        $empty = $this->store->run(fn (): Purchase => Purchase::factory()->create(['supplier_id' => $this->supplier->id]));

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $empty->id]))->assertSessionHas('error', 'Nota belum punya barang. Tambahkan barang dulu.');

        $draft = $this->draft($this->sellableProduct());
        $this->store->run(fn () => $this->supplier->forceFill(['is_active' => false])->save());

        $this->actingAs($this->admin)->post($this->url('confirm', ['purchase' => $draft->id]))->assertSessionHas('error', 'Supplier ini sudah dinonaktifkan. Pilih supplier lain atau aktifkan kembali.');
        $this->assertSame(PurchaseStatus::Draft, $this->statusOf($draft));
    }

    public function test_a_draft_or_an_order_can_be_cancelled_with_a_reason_and_then_not_again(): void
    {
        $draft = $this->draft($this->sellableProduct());

        $this->actingAs($this->admin)->post($this->url('cancel', ['purchase' => $draft->id]), ['reason' => ''])->assertSessionHasErrors(['reason' => 'Isi alasan pembatalan.']);
        $this->assertSame(PurchaseStatus::Draft, $this->statusOf($draft));

        $this->confirm($draft);
        $this->actingAs($this->admin)->post($this->url('cancel', ['purchase' => $draft->id]), ['reason' => ' Supplier kehabisan '])->assertSessionHasNoErrors();

        $purchase = $this->onlyPurchase();
        $this->assertSame(PurchaseStatus::Cancelled, $purchase->status);
        $this->assertSame('Supplier kehabisan', $purchase->cancel_reason);
        $this->assertNotNull($purchase->cancelled_at);

        $this->actingAs($this->admin)->post($this->url('cancel', ['purchase' => $draft->id]), ['reason' => 'Lagi'])
            ->assertSessionHas('error', 'Nota ini tidak bisa dibatalkan lagi karena barangnya sudah dikirim atau notanya sudah selesai.');
    }

    public function test_a_nota_whose_goods_are_on_the_way_or_done_cannot_be_cancelled(): void
    {
        foreach ([PurchaseStatus::Shipped, PurchaseStatus::Completed] as $status) {
            $purchase = $this->store->run(fn (): Purchase => Purchase::factory()->create(['supplier_id' => $this->supplier->id, 'status' => $status]));

            $this->actingAs($this->admin)->post($this->url('cancel', ['purchase' => $purchase->id]), ['reason' => 'Salah'])->assertSessionHas('error');

            $this->assertSame($status, $this->statusOf($purchase));
        }
    }

    public function test_the_list_is_narrowed_by_search_supplier_status_and_day(): void
    {
        $product = $this->sellableProduct();
        $first = $this->draft($product, ['supplier_document_number' => 'INV-AAA', 'purchase_date' => '2026-11-01']);
        $otherSupplier = $this->store->run(fn (): Supplier => Supplier::factory()->create(['name' => 'CV Semen']));
        $second = $this->draft($product, ['supplier_id' => $otherSupplier->id, 'supplier_document_number' => 'INV-BBB', 'purchase_date' => '2026-11-15']);
        $this->confirm($second);

        $numbers = fn (array $expected) => fn (Assert $page) => $page->component('Tenant/Purchases/Index')->where('purchases.data', fn ($rows) => collect($rows)->pluck('number')->all() === $expected);

        $this->actingAs($this->admin)->get($this->url('index'))->assertInertia($numbers([$second->number, $first->number]));
        $this->actingAs($this->admin)->get($this->url('index', ['search' => 'AAA']))->assertInertia($numbers([$first->number]));
        $this->actingAs($this->admin)->get($this->url('index', ['search' => 'semen']))->assertInertia($numbers([$second->number]));
        $this->actingAs($this->admin)->get($this->url('index', ['supplier' => $this->supplier->id]))->assertInertia($numbers([$first->number]));
        $this->actingAs($this->admin)->get($this->url('index', ['status' => 'ordered']))->assertInertia($numbers([$second->number]));
        $this->actingAs($this->admin)->get($this->url('index', ['from' => '2026-11-10', 'to' => '2026-11-20']))->assertInertia($numbers([$second->number]));
    }

    public function test_the_detail_shows_the_lines_the_files_and_what_can_be_done(): void
    {
        $draft = $this->draft($this->sellableProduct());

        $this->actingAs($this->admin)->get($this->url('show', ['purchase' => $draft->id]))->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Purchases/Show')
            ->has('payment_methods')
            ->where('purchase.number', $draft->number)
            ->where('purchase.supplier_name', 'PT Cat Jaya')
            ->where('purchase.is_editable', true)
            ->where('purchase.is_cancellable', true)
            ->where('purchase.total_amount', '350000.00')
            ->where('purchase.items.0.product.name', 'Kuas')
            ->where('purchase.items.0.unit_code', 'DUS')
            ->where('purchase.items.0.base_quantity', '60.000')
            ->where('purchase.items.0.product.units', ['PCS', 'DUS']));
    }

    public function test_files_sent_with_a_nota_are_kept_on_the_private_disk_and_opened_through_the_route(): void
    {
        Storage::fake('local');
        $product = $this->sellableProduct();

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, [
            'attachments' => [UploadedFile::fake()->image('nota.jpg'), UploadedFile::fake()->create('nota.pdf', 100, 'application/pdf')],
        ]))->assertSessionHasNoErrors();

        $purchase = $this->onlyPurchase();
        $attachments = $this->store->run(fn () => $purchase->attachments()->orderBy('id')->get());

        $this->assertCount(2, $attachments);
        $this->assertSame(['nota.jpg', 'nota.pdf'], $attachments->pluck('original_name')->all());
        $this->assertStringStartsWith('purchases/test_purchases/'.$purchase->id.'/', $attachments[0]->path);
        Storage::disk('local')->assertExists($attachments[0]->path);

        $this->actingAs($this->admin)->get($this->url('attachments.show', ['purchase' => $purchase->id, 'attachment' => $attachments[0]->id]))->assertOk();
        $this->actingAs($this->cashier)->get($this->url('attachments.show', ['purchase' => $purchase->id, 'attachment' => $attachments[0]->id]))->assertForbidden();
    }

    public function test_only_photos_and_pdfs_up_to_five_megabytes_are_taken(): void
    {
        Storage::fake('local');
        $product = $this->sellableProduct();

        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['attachments' => [UploadedFile::fake()->create('nota.exe', 10, 'application/octet-stream')]]))
            ->assertSessionHasErrors(['attachments.0' => 'Lampiran harus berupa foto (JPG, PNG, WebP) atau PDF.']);
        $this->actingAs($this->admin)->post($this->url('store'), $this->body($product, ['attachments' => [UploadedFile::fake()->create('besar.pdf', 6000, 'application/pdf')]]))
            ->assertSessionHasErrors(['attachments.0' => 'Satu lampiran paling besar 5 MB.']);

        $this->assertSame(0, $this->store->run(fn (): int => Purchase::query()->count()));
    }

    public function test_files_can_be_added_later_and_removed_but_a_nota_has_at_most_ten(): void
    {
        Storage::fake('local');
        $draft = $this->draft($this->sellableProduct());

        $this->actingAs($this->admin)->post($this->url('attachments.store', ['purchase' => $draft->id]), ['attachments' => [UploadedFile::fake()->image('a.png')]])->assertSessionHasNoErrors();

        $attachment = $this->store->run(fn (): PurchaseAttachment => PurchaseAttachment::query()->sole());

        $this->actingAs($this->admin)->delete($this->url('attachments.destroy', ['purchase' => $draft->id, 'attachment' => $attachment->id]))->assertSessionHasNoErrors();

        $this->assertSame(0, $this->store->run(fn (): int => PurchaseAttachment::query()->count()));
        Storage::disk('local')->assertMissing($attachment->path);

        $files = fn (int $count) => array_map(fn (int $number) => UploadedFile::fake()->image("n{$number}.png"), range(1, $count));
        $this->actingAs($this->admin)->post($this->url('attachments.store', ['purchase' => $draft->id]), ['attachments' => $files(10)])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url('attachments.store', ['purchase' => $draft->id]), ['attachments' => $files(1)])
            ->assertSessionHas('error', 'Satu nota paling banyak punya 10 lampiran.');

        $this->assertSame(10, $this->store->run(fn (): int => PurchaseAttachment::query()->count()));
    }

    public function test_the_files_of_another_nota_cannot_be_opened_through_this_one(): void
    {
        Storage::fake('local');
        $product = $this->sellableProduct();
        $first = $this->draft($product, ['supplier_document_number' => 'A']);
        $second = $this->draft($product, ['supplier_document_number' => 'B']);

        $this->actingAs($this->admin)->post($this->url('attachments.store', ['purchase' => $first->id]), ['attachments' => [UploadedFile::fake()->image('a.png')]]);
        $attachment = $this->store->run(fn (): PurchaseAttachment => PurchaseAttachment::query()->sole());

        $this->actingAs($this->admin)->get($this->url('attachments.show', ['purchase' => $second->id, 'attachment' => $attachment->id]))->assertNotFound();
    }

    public function test_a_cancelled_nota_keeps_its_files_as_they_are(): void
    {
        Storage::fake('local');
        $draft = $this->draft($this->sellableProduct());
        $this->actingAs($this->admin)->post($this->url('attachments.store', ['purchase' => $draft->id]), ['attachments' => [UploadedFile::fake()->image('a.png')]]);
        $attachment = $this->store->run(fn (): PurchaseAttachment => PurchaseAttachment::query()->sole());
        $this->actingAs($this->admin)->post($this->url('cancel', ['purchase' => $draft->id]), ['reason' => 'Salah']);

        $this->actingAs($this->admin)->post($this->url('attachments.store', ['purchase' => $draft->id]), ['attachments' => [UploadedFile::fake()->image('b.png')]])
            ->assertSessionHas('error', 'Nota yang dibatalkan tidak bisa diubah lampirannya.');
        $this->actingAs($this->admin)->delete($this->url('attachments.destroy', ['purchase' => $draft->id, 'attachment' => $attachment->id]))
            ->assertSessionHas('error', 'Nota yang dibatalkan tidak bisa diubah lampirannya.');

        $this->assertSame(1, $this->store->run(fn (): int => PurchaseAttachment::query()->count()));
    }
}
