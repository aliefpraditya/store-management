<?php

namespace Tests\Feature\Tenancy;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PriceHistorySource;
use App\Enums\PurchaseStatus;
use App\Enums\ShipmentStatus;
use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Models\Carrier;
use App\Models\GoodsReceipt;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Purchase;
use App\Models\Shipment;
use App\Models\ShipmentContainer;
use App\Models\ShipmentLine;
use App\Models\Stock;
use App\Models\StockLayer;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Services\StockLayers\LayerCost;
use App\Services\StockLayers\StockLayerHint;
use App\Services\StockService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class GoodsReceiptTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_goods_receipts';

    private Store $store;

    private User $admin;

    private User $clerk;

    private User $cashier;

    private Supplier $supplier;

    private Carrier $carrier;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_goods_receipts', 'receipt_prefix' => 'TSR']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->clerk = $this->storeUser(UserRole::WarehouseStaff);
        $this->cashier = $this->storeUser();
        $this->supplier = $this->store->run(fn (): Supplier => Supplier::factory()->create(['name' => 'PT Semen Kuat']));
        $this->carrier = $this->store->run(fn (): Carrier => Carrier::factory()->create(['name' => 'PT Lintas Papua Jaya', 'transit_days' => 10]));
        $this->product = $this->sellableProduct('Semen', '0');
    }

    private function url(string $name, array $parameters = []): string
    {
        return route("tenant.goods-receipts.{$name}", ['tenant' => $this->store->code, ...$parameters]);
    }

    /**
     * A purchase of `$quantity` of `$product` (6.000 each in PCS, or 45.000 each in ROL for the wire), confirmed.
     */
    private function orderedPurchase(string $quantity, ?Product $product = null, string $unitCode = 'PCS', int $unitCost = 6000, bool $isDeliveredByStore = false): Purchase
    {
        $purchasesUrl = fn (string $name, array $parameters = []) => route("tenant.purchases.{$name}", ['tenant' => $this->store->code, ...$parameters]);

        $this->actingAs($this->admin)->post($purchasesUrl('store'), [
            'client_uuid' => (string) Str::uuid(),
            'supplier_id' => $this->supplier->id,
            'purchase_date' => today()->toDateString(),
            'warehouse_id' => $this->mainWarehouse()->id,
            'is_delivered_by_store' => $isDeliveredByStore,
            'items' => [['product_id' => ($product ?? $this->product)->id, 'unit_code' => $unitCode, 'quantity' => $quantity, 'unit_cost' => $unitCost]],
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $purchase = $this->store->run(fn (): Purchase => Purchase::query()->latest('id')->firstOrFail());

        $this->actingAs($this->admin)->post($purchasesUrl('confirm', ['purchase' => $purchase->id]))
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        return $purchase->fresh();
    }

    /**
     * A shipment that has departed with the given containers, each `[number, quantity, freight cost]` of the purchase's only line.
     *
     * @param  list<array{0: string, 1: string, 2: string}>  $containers
     */
    private function shippedShipment(Purchase $purchase, array $containers): Shipment
    {
        $itemId = $this->store->run(fn (): int => $purchase->items()->sole()->id);

        $this->actingAs($this->admin)->post(route('tenant.shipments.store', ['tenant' => $this->store->code]), [
            'client_uuid' => (string) Str::uuid(),
            'carrier_id' => $this->carrier->id,
            'departure_date' => today()->toDateString(),
            'purchase_ids' => [$purchase->id],
            'allocations' => array_map(fn (array $container): array => ['purchase_item_id' => $itemId, 'container_number' => $container[0], 'quantity' => $container[1], 'freight_cost' => $container[2]], $containers),
            'containers' => array_map(fn (array $container): array => ['number' => $container[0], 'freight_total' => $container[2]], $containers),
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        return $this->store->run(fn (): Shipment => Shipment::query()->latest('id')->firstOrFail());
    }

    private function containerNumbered(string $number): ShipmentContainer
    {
        return $this->store->run(fn (): ShipmentContainer => ShipmentContainer::query()->where('number', $number)->firstOrFail());
    }

    private function lineIdOf(ShipmentContainer $container): int
    {
        return $this->store->run(fn (): int => ShipmentLine::query()->where('shipment_container_id', $container->id)->sole()->id);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function body(ShipmentContainer $container, ?string $received = null, string $damaged = '0', array $overrides = []): array
    {
        return [
            'client_uuid' => (string) Str::uuid(),
            'shipment_container_id' => $container->id,
            'warehouse_id' => $this->mainWarehouse()->id,
            'arrival_date' => today()->toDateString(),
            'lines' => $received === null ? [] : [['shipment_line_id' => $this->lineIdOf($container), 'received_quantity' => $received, 'damaged_quantity' => $damaged]],
            ...$overrides,
        ];
    }

    private function draft(ShipmentContainer $container, ?string $received = null, string $damaged = '0'): GoodsReceipt
    {
        $this->actingAs($this->clerk)->post($this->url('store'), $this->body($container, $received, $damaged))->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');

        return $this->store->run(fn (): GoodsReceipt => GoodsReceipt::query()->latest('id')->firstOrFail());
    }

    private function submitted(ShipmentContainer $container, ?string $received = null, string $damaged = '0'): GoodsReceipt
    {
        $receipt = $this->draft($container, $received, $damaged);

        $this->actingAs($this->clerk)->post($this->url('submit', ['goodsReceipt' => $receipt->id]))->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');

        return $receipt->fresh();
    }

    private function received(ShipmentContainer $container, ?string $received = null, string $damaged = '0'): GoodsReceipt
    {
        $receipt = $this->submitted($container, $received, $damaged);

        $this->actingAs($this->admin)->post($this->url('approve', ['goodsReceipt' => $receipt->id]))->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('error');

        return $receipt->fresh();
    }

    private function statusOf(Purchase $purchase): PurchaseStatus
    {
        return $this->store->run(fn (): PurchaseStatus => Purchase::query()->findOrFail($purchase->id)->status);
    }

    private function stockOnMainShelf(?Product $product = null): string
    {
        return $this->store->run(fn (): string => (string) Stock::query()->where('product_id', ($product ?? $this->product)->id)->where('warehouse_id', $this->mainWarehouse()->id)->value('quantity'));
    }

    public function test_only_users_who_may_manage_receiving_can_open_it(): void
    {
        $this->actingAs($this->cashier)->get($this->url('index'))->assertForbidden();
        $this->actingAs($this->clerk)->get($this->url('index'))->assertOk();
        $this->actingAs($this->admin)->get($this->url('index'))->assertOk();
    }

    public function test_only_the_approver_may_approve_send_back_or_take_back_a_receipt(): void
    {
        $receipt = $this->submitted($this->containerNumbered($this->shippedContainer()));

        foreach (['approve', 'reopen', 'reverse'] as $name) {
            $this->actingAs($this->clerk)->post($this->url($name, ['goodsReceipt' => $receipt->id]), ['reason' => 'salah'])->assertForbidden();
        }

        $this->assertSame(GoodsReceiptStatus::Submitted, $this->store->run(fn (): GoodsReceiptStatus => $receipt->fresh()->status));
        $this->assertSame('0.000', $this->stockOnMainShelf());
    }

    /** One purchase of 1000 pieces shipped in one container; returns the container's number. */
    private function shippedContainer(string $quantity = '1000', string $freightCost = '1000000'): string
    {
        $this->shippedShipment($this->orderedPurchase($quantity), [['SPNU 1', $quantity, $freightCost]]);

        return 'SPNU 1';
    }

    public function test_containers_of_a_shipment_that_has_departed_wait_to_be_received(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $this->shippedShipment($purchase, [['SPNU 1', '600', '600000'], ['SPNU 2', '400', '100000']]);

        $this->actingAs($this->clerk)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->has('waiting_containers', 2)
            ->where('waiting_containers.0.number', 'SPNU 1')
            ->where('waiting_containers.0.lines.0.product_name', 'Semen')
            ->where('waiting_containers.0.lines.0.quantity', '600.000')
            ->has('receipts.data', 0));

        $this->draft($this->containerNumbered('SPNU 1'));

        $this->actingAs($this->clerk)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->has('waiting_containers', 1)
            ->where('waiting_containers.0.number', 'SPNU 2')
            ->has('receipts.data', 1));
    }

    public function test_a_waiting_container_is_overdue_only_after_the_day_it_was_expected(): void
    {
        $shipment = $this->shippedShipment($this->orderedPurchase('1000'), [['SPNU 1', '1000', '1000000']]);
        $setExpectedDate = fn (?Carbon $date) => $this->store->run(fn () => $shipment->forceFill(['estimated_arrival_date' => $date])->save());

        $this->actingAs($this->clerk)->get($this->url('index'))
            ->assertInertia(fn (Assert $page) => $page->where('waiting_containers.0.is_overdue', false));

        $setExpectedDate(today());
        $this->actingAs($this->clerk)->get($this->url('index'))
            ->assertInertia(fn (Assert $page) => $page->where('waiting_containers.0.is_overdue', false));

        $setExpectedDate(today()->subDay());
        $this->actingAs($this->clerk)->get($this->url('index'))
            ->assertInertia(fn (Assert $page) => $page->where('waiting_containers.0.is_overdue', true));
    }

    public function test_a_load_without_a_number_waits_and_is_received_like_any_other_and_is_named_as_unnumbered(): void
    {
        $this->shippedShipment($this->orderedPurchase('100'), [['', '100', '50000']]);
        $container = $this->store->run(fn (): ShipmentContainer => ShipmentContainer::query()->whereNull('number')->firstOrFail());

        $this->actingAs($this->clerk)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->where('waiting_containers.0.number', '(tanpa nomor)')
            ->where('waiting_containers.0.carrier_type.load_name', 'Kontainer'));

        $this->received($container, '100');

        $this->assertSame('100.000', $this->stockOnMainShelf());
        $this->assertSame('Penerimaan kontainer (tanpa nomor)', $this->store->run(fn (): string => StockMovement::query()->where('type', StockMovementType::GoodsReceipt)->sole()->note));
    }

    public function test_a_purchase_delivered_by_the_store_is_received_like_any_other_and_then_completed(): void
    {
        $purchase = $this->orderedPurchase('100', isDeliveredByStore: true);
        $this->assertSame(PurchaseStatus::Shipped, $this->statusOf($purchase));
        $container = $this->store->run(fn (): ShipmentContainer => ShipmentContainer::query()->whereNull('number')->firstOrFail());

        $this->received($container, '95', '5');

        $this->assertSame('95.000', $this->stockOnMainShelf());
        $this->assertSame(PurchaseStatus::Completed, $this->statusOf($purchase));
        $this->assertSame('6000.0000', $this->store->run(fn (): string => (string) StockLayer::query()->sole()->unit_cost));
    }

    public function test_a_container_of_a_shipment_that_has_not_departed_cannot_be_received(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $itemId = $this->store->run(fn (): int => $purchase->items()->sole()->id);

        $this->actingAs($this->admin)->post(route('tenant.shipments.store', ['tenant' => $this->store->code]), [
            'client_uuid' => (string) Str::uuid(),
            'carrier_id' => $this->carrier->id,
            'purchase_ids' => [$purchase->id],
            'allocations' => [['purchase_item_id' => $itemId, 'container_number' => 'SPNU 9', 'quantity' => '1000', 'freight_cost' => '0']],
            'containers' => [['number' => 'SPNU 9', 'freight_total' => '0']],
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->clerk)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->has('waiting_containers', 0));
        $this->actingAs($this->clerk)->post($this->url('store'), $this->body($this->containerNumbered('SPNU 9')))
            ->assertSessionHas('error', 'Muatan ini belum berangkat atau pengirimannya sudah dibatalkan, jadi belum bisa diterima.');
    }

    public function test_a_draft_takes_every_line_as_fully_received_unless_told_otherwise(): void
    {
        $container = $this->containerNumbered($this->shippedContainer());

        $receipt = $this->draft($container);

        $this->assertSame(GoodsReceiptStatus::Draft, $receipt->status);
        $this->assertMatchesRegularExpression('#^PN/TSR/\d{4}/0001$#', $receipt->number);

        $line = $this->store->run(fn () => $receipt->lines()->sole());
        $this->assertSame(['1000.000', '0.000'], [$line->received_quantity, $line->damaged_quantity]);
        $this->assertSame('0.000', $this->stockOnMainShelf());
    }

    public function test_what_was_counted_is_kept_and_what_is_in_neither_count_is_short_on_the_carrier(): void
    {
        $container = $this->containerNumbered($this->shippedContainer('600', '600000'));
        $receipt = $this->draft($container, '590', '5');

        $this->actingAs($this->clerk)->get($this->url('show', ['goodsReceipt' => $receipt->id]))->assertInertia(fn (Assert $page) => $page
            ->where('receipt.lines.0.shipped_quantity', '600.000')
            ->where('receipt.lines.0.received_quantity', '590.000')
            ->where('receipt.lines.0.damaged_quantity', '5.000')
            ->where('receipt.lines.0.carrier_shortage_quantity', '5.000')
            ->where('receipt.lines.0.unit_cost', '7000.0000')
            ->where('receipt.lines.0.good_value', '4130000.00')
            ->where('receipt.lines.0.carrier_refund_amount', '70000.00')
            ->where('receipt.lines.0.is_cost_changed', true)
            ->where('receipt.totals.cost_changes_count', 1)
            ->where('receipt.can_approve', false));
    }

    public function test_a_rise_of_the_cost_tells_the_margin_it_leaves_on_the_selling_price_before_the_receipt_is_approved(): void
    {
        $receipt = $this->submitted($this->containerNumbered($this->shippedContainer()));

        $this->actingAs($this->admin)->get($this->url('show', ['goodsReceipt' => $receipt->id]))->assertInertia(fn (Assert $page) => $page
            ->where('receipt.lines.0.selling_price_alert.unit_code', 'DUS')
            ->where('receipt.lines.0.selling_price_alert.unit_cost', '84000.00')
            ->where('receipt.lines.0.selling_price_alert.margin_before', '34.5')
            ->where('receipt.lines.0.selling_price_alert.margin_after', '23.6')
            ->where('receipt.lines.0.selling_price_alert.is_below_cost', false)
            ->where('receipt.lines.0.product_url', route('tenant.products.edit', ['tenant' => $this->store->code, 'product' => $this->product->id]))
            ->where('receipt.totals.margin_drops_count', 1)
            ->where('receipt.totals.below_cost_count', 0));
    }

    public function test_a_selling_price_left_under_the_new_cost_is_told_as_below_cost(): void
    {
        $this->store->run(fn () => ProductUnit::query()->where('product_id', $this->product->id)->where('unit_code', 'PCS')->update(['selling_price' => 6500]));
        $receipt = $this->submitted($this->containerNumbered($this->shippedContainer()));

        $this->actingAs($this->admin)->get($this->url('show', ['goodsReceipt' => $receipt->id]))->assertInertia(fn (Assert $page) => $page
            ->where('receipt.lines.0.selling_price_alert.unit_code', 'PCS')
            ->where('receipt.lines.0.selling_price_alert.is_below_cost', true)
            ->where('receipt.totals.margin_drops_count', 1)
            ->where('receipt.totals.below_cost_count', 1));
    }

    public function test_the_alert_stays_on_an_approved_receipt_from_the_move_its_history_wrote(): void
    {
        $receipt = $this->received($this->containerNumbered($this->shippedContainer()));

        $this->actingAs($this->admin)->get($this->url('show', ['goodsReceipt' => $receipt->id]))->assertInertia(fn (Assert $page) => $page
            ->where('receipt.lines.0.is_cost_changed', false)
            ->where('receipt.lines.0.selling_price_alert.unit_code', 'DUS')
            ->where('receipt.lines.0.selling_price_alert.margin_before', '34.5')
            ->where('receipt.lines.0.selling_price_alert.margin_after', '23.6')
            ->where('receipt.totals.margin_drops_count', 1));
    }

    public function test_a_cost_that_falls_leaves_no_selling_price_alert(): void
    {
        $this->shippedShipment($this->orderedPurchase('1000', unitCost: 5000), [['SPNU 1', '1000', '0']]);
        $receipt = $this->submitted($this->containerNumbered('SPNU 1'));

        $this->actingAs($this->admin)->get($this->url('show', ['goodsReceipt' => $receipt->id]))->assertInertia(fn (Assert $page) => $page
            ->where('receipt.lines.0.is_cost_changed', true)
            ->where('receipt.lines.0.selling_price_alert', null)
            ->where('receipt.totals.margin_drops_count', 0)
            ->where('receipt.totals.below_cost_count', 0));
    }

    public function test_a_draft_opens_in_the_edit_form_with_its_lines(): void
    {
        $receipt = $this->draft($this->containerNumbered($this->shippedContainer()));

        $this->actingAs($this->clerk)->get($this->url('edit', ['goodsReceipt' => $receipt->id]))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/GoodsReceipts/Form')
            ->has('receipt.lines', 1)
            ->where('receipt.lines.0.selling_price_alert.unit_code', 'DUS'));
    }

    public function test_a_user_who_may_not_manage_products_gets_no_link_to_the_product_form(): void
    {
        $receipt = $this->submitted($this->containerNumbered($this->shippedContainer()));

        $this->actingAs($this->clerk)->get($this->url('show', ['goodsReceipt' => $receipt->id]))->assertInertia(fn (Assert $page) => $page
            ->where('receipt.lines.0.product_url', null)
            ->where('receipt.lines.0.selling_price_alert.unit_code', 'DUS'));
    }

    public function test_a_line_cannot_hold_more_than_the_packing_list_says(): void
    {
        $container = $this->containerNumbered($this->shippedContainer('600', '600000'));

        $this->actingAs($this->clerk)->post($this->url('store'), $this->body($container, '598', '3'))
            ->assertSessionHas('error', 'Diterima ditambah rusak untuk Semen melebihi jumlah di packing list (600.000).');

        $this->assertSame(0, $this->store->run(fn (): int => GoodsReceipt::query()->count()));
    }

    public function test_the_arrival_cannot_be_before_the_departure_nor_in_the_future(): void
    {
        $container = $this->containerNumbered($this->shippedContainer());

        $this->actingAs($this->clerk)->post($this->url('store'), $this->body($container, overrides: ['arrival_date' => today()->subDay()->toDateString()]))
            ->assertSessionHas('error', 'Tanggal sampai tidak boleh sebelum tanggal berangkat pengiriman ('.today()->toDateString().').');
        $this->actingAs($this->clerk)->post($this->url('store'), $this->body($container, overrides: ['arrival_date' => today()->addDay()->toDateString()]))
            ->assertSessionHasErrors('arrival_date');
    }

    public function test_only_an_active_selling_warehouse_can_receive(): void
    {
        $container = $this->containerNumbered($this->shippedContainer());

        $this->actingAs($this->clerk)->post($this->url('store'), $this->body($container, overrides: ['warehouse_id' => $this->returnsWarehouse()->id]))
            ->assertSessionHas('error', 'Pilih gudang jual yang aktif sebagai gudang tujuan.');
    }

    public function test_a_container_with_a_receipt_cannot_be_received_a_second_time(): void
    {
        $container = $this->containerNumbered($this->shippedContainer());
        $receipt = $this->draft($container);

        $this->actingAs($this->clerk)->post($this->url('store'), $this->body($container))
            ->assertSessionHas('error', "Muatan ini sudah punya penerimaan {$receipt->number}. Batalkan penerimaan itu dulu bila perlu diulang.");
        $this->actingAs($this->clerk)->get($this->url('create', ['container' => $container->id]))
            ->assertRedirect($this->url('show', ['goodsReceipt' => $receipt->id]));
    }

    public function test_a_double_submit_returns_the_first_receipt(): void
    {
        $container = $this->containerNumbered($this->shippedContainer());
        $body = $this->body($container);

        $this->actingAs($this->clerk)->post($this->url('store'), $body)->assertSessionHasNoErrors();
        $this->actingAs($this->clerk)->post($this->url('store'), $body)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->store->run(fn (): int => GoodsReceipt::query()->count()));
    }

    public function test_a_draft_can_be_changed_but_a_submitted_receipt_cannot(): void
    {
        $container = $this->containerNumbered($this->shippedContainer('600', '600000'));
        $receipt = $this->draft($container, '600');
        $changes = $this->body($container, '580', '10');
        unset($changes['client_uuid'], $changes['shipment_container_id']);

        $this->actingAs($this->clerk)->put($this->url('update', ['goodsReceipt' => $receipt->id]), $changes)->assertSessionHasNoErrors();

        $line = $this->store->run(fn () => $receipt->lines()->sole());
        $this->assertSame(['580.000', '10.000'], [$line->received_quantity, $line->damaged_quantity]);

        $this->actingAs($this->clerk)->post($this->url('submit', ['goodsReceipt' => $receipt->id]))->assertSessionHasNoErrors();
        $this->actingAs($this->clerk)->put($this->url('update', ['goodsReceipt' => $receipt->id]), $changes)
            ->assertSessionHas('error', 'Penerimaan ini sudah diajukan atau selesai, jadi jumlahnya tidak bisa diubah lagi.');
        $this->actingAs($this->clerk)->get($this->url('edit', ['goodsReceipt' => $receipt->id]))->assertRedirect($this->url('show', ['goodsReceipt' => $receipt->id]));
    }

    public function test_nothing_counted_cannot_be_submitted(): void
    {
        $receipt = $this->draft($this->containerNumbered($this->shippedContainer()), '0', '0');

        $this->actingAs($this->clerk)->post($this->url('submit', ['goodsReceipt' => $receipt->id]))
            ->assertSessionHas('error', 'Belum ada barang yang diterima atau rusak. Isi hasil pengecekan dulu, atau batalkan penerimaan ini bila muatan tidak datang.');
    }

    public function test_approving_puts_the_good_goods_on_the_shelf_in_a_layer_costed_with_the_freight(): void
    {
        $container = $this->containerNumbered($this->shippedContainer('600', '600000'));

        $receipt = $this->received($container, '590', '5');

        $this->assertSame(GoodsReceiptStatus::Received, $receipt->status);
        $this->assertNotNull($receipt->received_at);
        $this->assertSame('590.000', $this->stockOnMainShelf());

        $this->store->run(function () use ($receipt): void {
            $layer = StockLayer::query()->sole();
            $this->assertSame(['590.000', '590.000', '6000.0000', '1000.0000', '7000.0000', false], [$layer->original_quantity, $layer->remaining_quantity, $layer->purchase_cost, $layer->freight_cost, $layer->unit_cost, $layer->is_cost_estimated]);

            $movement = StockMovement::query()->where('type', StockMovementType::GoodsReceipt)->sole();
            $this->assertSame([$receipt->id, 'goods_receipt', '4130000.00'], [$movement->reference_id, $movement->reference_type, $movement->cost_total]);

            $line = $receipt->lines()->sole();
            $this->assertSame(['6000.0000', '1000.0000', '70000.00', $movement->id], [$line->purchase_cost, $line->freight_cost, $line->carrier_refund_amount, $line->stock_movement_id]);
        });
    }

    public function test_the_purchase_price_follows_what_the_receipt_cost_and_the_change_is_written_to_the_history(): void
    {
        $container = $this->containerNumbered($this->shippedContainer('600', '600000'));
        $versionBefore = $this->store->run(fn (): int => $this->product->fresh()->version);

        $receipt = $this->received($container, '590', '5');

        $this->store->run(function () use ($receipt, $versionBefore): void {
            $product = $this->product->fresh()->load('productUnits');
            $this->assertSame('7000.00', $product->cost_price);
            $this->assertSame($versionBefore + 1, $product->version);
            $this->assertSame(['7000.00', '84000.00'], $product->productUnits->pluck('cost_price')->all());

            $history = PriceHistory::query()->sole();
            $this->assertSame([PriceHistorySource::GoodsReceipt, '6000.00', '7000.00', $receipt->id, $this->admin->id], [$history->source, $history->old_value, $history->new_value, $history->reference_id, $history->user_id]);
        });
    }

    public function test_a_receipt_that_costs_the_same_writes_no_history(): void
    {
        $container = $this->containerNumbered($this->shippedContainer('1000', '0'));

        $this->received($container);

        $this->assertSame(0, $this->store->run(fn (): int => PriceHistory::query()->count()));
        $this->assertSame('6000.00', $this->store->run(fn (): string => $this->product->fresh()->cost_price));
    }

    public function test_a_purchase_is_completed_only_when_its_last_container_is_received(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $this->shippedShipment($purchase, [['SPNU 1', '600', '600000'], ['SPNU 2', '400', '100000']]);

        $this->received($this->containerNumbered('SPNU 1'));
        $this->assertSame(PurchaseStatus::Shipped, $this->statusOf($purchase));

        $this->received($this->containerNumbered('SPNU 2'));
        $this->assertSame(PurchaseStatus::Completed, $this->statusOf($purchase));
        $this->assertSame('1000.000', $this->stockOnMainShelf());

        $this->store->run(fn () => $this->assertSame(['7000.0000', '6250.0000'], StockLayer::query()->orderBy('id')->pluck('unit_cost')->all()));
        $this->assertSame('6250.00', $this->store->run(fn (): string => $this->product->fresh()->cost_price));
    }

    public function test_what_is_short_on_the_supplier_is_refunded_at_the_price_of_the_goods_when_the_last_container_is_received(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $this->shippedShipment($purchase, [['SPNU 1', '500', '500000'], ['SPNU 2', '400', '100000']]);

        $first = $this->received($this->containerNumbered('SPNU 1'));
        $last = $this->received($this->containerNumbered('SPNU 2'));

        $this->store->run(function () use ($first, $last): void {
            $this->assertNull($first->lines()->sole()->supplier_shortage_quantity);

            $line = $last->lines()->sole();
            $this->assertSame(['100.000', '600000.00'], [$line->supplier_shortage_quantity, $line->supplier_refund_amount]);
        });
        $this->assertSame(PurchaseStatus::Completed, $this->statusOf($purchase));
    }

    public function test_a_submitted_receipt_can_be_sent_back_to_the_clerk(): void
    {
        $receipt = $this->submitted($this->containerNumbered($this->shippedContainer()));

        $this->actingAs($this->admin)->post($this->url('reopen', ['goodsReceipt' => $receipt->id]))->assertSessionHasNoErrors();

        $this->assertSame(GoodsReceiptStatus::Draft, $this->store->run(fn (): GoodsReceiptStatus => $receipt->fresh()->status));
        $this->assertSame('0.000', $this->stockOnMainShelf());
    }

    public function test_the_receipt_page_looks_ahead_for_orders_only_until_the_receipt_is_approved(): void
    {
        $receipt = $this->submitted($this->containerNumbered($this->shippedContainer()));
        $page = fn (bool $isExpected) => fn (Assert $page) => $page
            ->where('is_served_orders_expected', $isExpected)
            ->has('served_orders', 0);

        $this->actingAs($this->admin)->get($this->url('show', ['goodsReceipt' => $receipt->id]))->assertInertia($page(true));

        $this->actingAs($this->admin)->post($this->url('approve', ['goodsReceipt' => $receipt->id]))->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get($this->url('show', ['goodsReceipt' => $receipt->id]))->assertInertia($page(false));
    }

    public function test_only_a_submitted_receipt_can_be_approved(): void
    {
        $receipt = $this->draft($this->containerNumbered($this->shippedContainer()));

        $this->actingAs($this->admin)->post($this->url('approve', ['goodsReceipt' => $receipt->id]))
            ->assertSessionHas('error', 'Hanya penerimaan yang sudah diajukan yang bisa disetujui.');
    }

    public function test_a_receipt_that_was_not_approved_is_cancelled_with_a_reason_and_frees_its_container(): void
    {
        $container = $this->containerNumbered($this->shippedContainer());
        $receipt = $this->submitted($container);

        $this->actingAs($this->clerk)->post($this->url('cancel', ['goodsReceipt' => $receipt->id]), [])->assertSessionHasErrors('reason');
        $this->actingAs($this->clerk)->post($this->url('cancel', ['goodsReceipt' => $receipt->id]), ['reason' => 'Container tidak jadi datang'])->assertSessionHasNoErrors();

        $cancelled = $this->store->run(fn (): GoodsReceipt => $receipt->fresh());
        $this->assertSame([GoodsReceiptStatus::Cancelled, 'Container tidak jadi datang'], [$cancelled->status, $cancelled->cancel_reason]);

        $this->actingAs($this->clerk)->post($this->url('store'), $this->body($container))->assertSessionHasNoErrors();
        $this->assertSame(2, $this->store->run(fn (): int => GoodsReceipt::query()->count()));
    }

    public function test_an_approved_receipt_cannot_be_cancelled_the_plain_way(): void
    {
        $receipt = $this->received($this->containerNumbered($this->shippedContainer()));

        $this->actingAs($this->admin)->post($this->url('cancel', ['goodsReceipt' => $receipt->id]), ['reason' => 'salah'])
            ->assertSessionHas('error', 'Penerimaan ini sudah dibatalkan.');
        $this->assertSame('1000.000', $this->stockOnMainShelf());
    }

    public function test_taking_back_an_approved_receipt_removes_its_goods_and_reopens_the_purchase(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $this->shippedShipment($purchase, [['SPNU 1', '1000', '1000000']]);
        $container = $this->containerNumbered('SPNU 1');
        $receipt = $this->received($container);
        $this->assertSame(PurchaseStatus::Completed, $this->statusOf($purchase));

        $this->actingAs($this->admin)->post($this->url('reverse', ['goodsReceipt' => $receipt->id]), ['reason' => 'Salah hitung'])->assertSessionHasNoErrors();

        $this->assertSame('0.000', $this->stockOnMainShelf());
        $this->assertSame(PurchaseStatus::Shipped, $this->statusOf($purchase));
        $this->store->run(function () use ($receipt): void {
            $this->assertSame(GoodsReceiptStatus::Cancelled, $receipt->fresh()->status);
            $this->assertSame('0.000', StockLayer::query()->sole()->remaining_quantity);
            $this->assertSame(['1000.000', '-1000.000'], StockMovement::query()->orderBy('id')->pluck('quantity')->all());
            $this->assertSame(StockMovementType::GoodsReceiptCancel, StockMovement::query()->latest('id')->firstOrFail()->type);
        });

        $this->actingAs($this->clerk)->post($this->url('store'), $this->body($container))->assertSessionHasNoErrors();
    }

    public function test_a_shipment_is_received_once_all_its_containers_are_and_goes_back_to_shipped_when_one_is_taken_back(): void
    {
        $shipment = $this->shippedShipment($this->orderedPurchase('1000'), [['SPNU 1', '600', '600000'], ['SPNU 2', '400', '100000']]);
        $statusOfShipment = fn (): ShipmentStatus => $this->store->run(fn (): ShipmentStatus => $shipment->fresh()->status);
        $this->assertSame(ShipmentStatus::Shipped, $statusOfShipment());

        $first = $this->received($this->containerNumbered('SPNU 1'));
        $this->assertSame(ShipmentStatus::Shipped, $statusOfShipment());

        $this->received($this->containerNumbered('SPNU 2'));
        $this->assertSame(ShipmentStatus::Received, $statusOfShipment());

        $this->actingAs($this->admin)->post($this->url('reverse', ['goodsReceipt' => $first->id]), ['reason' => 'Salah hitung'])->assertSessionHasNoErrors();
        $this->assertSame(ShipmentStatus::Shipped, $statusOfShipment());
    }

    public function test_a_shipment_whose_receipt_is_only_submitted_is_still_shipped(): void
    {
        $shipment = $this->shippedShipment($this->orderedPurchase('1000'), [['SPNU 1', '1000', '1000000']]);

        $this->submitted($this->containerNumbered('SPNU 1'));

        $this->assertSame(ShipmentStatus::Shipped, $this->store->run(fn (): ShipmentStatus => $shipment->fresh()->status));
    }

    public function test_a_receipt_cannot_be_taken_back_once_some_of_its_goods_were_sold(): void
    {
        $receipt = $this->received($this->containerNumbered($this->shippedContainer()));

        $this->store->run(fn () => app(StockService::class)->record($this->product->id, $this->mainWarehouse()->id, StockMovementType::Sale, '-1'));

        $this->actingAs($this->admin)->post($this->url('reverse', ['goodsReceipt' => $receipt->id]), ['reason' => 'salah'])
            ->assertSessionHas('error', 'Penerimaan tidak bisa dibatalkan: sebagian Semen dari penerimaan ini sudah terjual atau berpindah. Koreksi lewat opname.');

        $this->assertSame('999.000', $this->stockOnMainShelf());
        $this->assertSame(GoodsReceiptStatus::Received, $this->store->run(fn (): GoodsReceiptStatus => $receipt->fresh()->status));
    }

    public function test_taking_back_a_receipt_takes_the_goods_from_its_own_layer_not_the_oldest_one(): void
    {
        $this->store->run(fn () => app(StockService::class)->record($this->product->id, $this->mainWarehouse()->id, StockMovementType::OpeningBalance, '50', layerHint: StockLayerHint::cost(new LayerCost('5000'))));
        $receipt = $this->received($this->containerNumbered($this->shippedContainer('100', '0')));

        $this->actingAs($this->admin)->post($this->url('reverse', ['goodsReceipt' => $receipt->id]), ['reason' => 'salah'])->assertSessionHasNoErrors();

        $this->assertSame('50.000', $this->stockOnMainShelf());
        $this->store->run(fn () => $this->assertSame(['50.000', '0.000'], StockLayer::query()->orderBy('id')->pluck('remaining_quantity')->all()));
    }

    public function test_whole_rolls_received_are_counted_as_whole_packs(): void
    {
        $wire = $this->wireProduct('Kawat', '0', 0);
        $purchase = $this->orderedPurchase('4', $wire, 'ROL', 45000);
        $this->shippedShipment($purchase, [['SPNU 5', '4', '40000']]);

        $receipt = $this->received($this->containerNumbered('SPNU 5'), '3', '1');

        $this->assertSame('300.000', $this->stockOnMainShelf($wire));
        $this->store->run(function () use ($wire): void {
            $this->assertSame(3, Stock::query()->where('product_id', $wire->id)->where('warehouse_id', $this->mainWarehouse()->id)->value('intact_packs'));
            $movement = StockMovement::query()->where('type', StockMovementType::GoodsReceipt)->sole();
            $this->assertSame(['300.000', 3], [$movement->quantity, $movement->pack_change]);
        });

        $this->actingAs($this->admin)->post($this->url('reverse', ['goodsReceipt' => $receipt->id]), ['reason' => 'salah'])->assertSessionHasNoErrors();

        $this->assertSame('0.000', $this->stockOnMainShelf($wire));
        $this->assertSame(0, $this->store->run(fn (): int => Stock::query()->where('product_id', $wire->id)->where('warehouse_id', $this->mainWarehouse()->id)->value('intact_packs')));
    }

    public function test_the_shipment_shows_where_each_container_stands_at_the_warehouse(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $shipment = $this->shippedShipment($purchase, [['SPNU 1', '600', '600000'], ['SPNU 2', '400', '100000']]);
        $receipt = $this->draft($this->containerNumbered('SPNU 1'));

        $this->actingAs($this->admin)->get(route('tenant.shipments.show', ['tenant' => $this->store->code, 'shipment' => $shipment->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('shipment.containers.0.receipt.number', $receipt->number)
                ->where('shipment.containers.0.receipt.status', 'draft')
                ->where('shipment.containers.1.receipt', null));

        $this->actingAs($this->clerk)->post($this->url('cancel', ['goodsReceipt' => $receipt->id]), ['reason' => 'salah container'])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->get(route('tenant.shipments.show', ['tenant' => $this->store->code, 'shipment' => $shipment->id]))
            ->assertInertia(fn (Assert $page) => $page->where('shipment.containers.0.receipt', null));
    }

    public function test_the_stock_history_shows_the_receipt_number(): void
    {
        $receipt = $this->received($this->containerNumbered($this->shippedContainer()));

        $this->actingAs($this->admin)->get(route('tenant.stock-history.index', ['tenant' => $this->store->code, 'product' => $this->product->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('movements.data.0.type', 'goods_receipt')
                ->where('movements.data.0.type_label', 'Penerimaan')
                ->where('movements.data.0.document_number', $receipt->number));
    }
}
