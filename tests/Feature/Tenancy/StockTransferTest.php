<?php

namespace Tests\Feature\Tenancy;

use App\Enums\StockMovementType;
use App\Enums\StockTransferStatus;
use App\Enums\StockTransferStep;
use App\Enums\StoreStatus;
use App\Enums\UserRole;
use App\Models\CashShift;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Register;
use App\Models\Role;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockTransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

/**
 * Goods sent from one store to another. Each store has its own database, so the test class prepares two, and every request
 * is made on the path of the store that acts: the sender sends and cancels, the receiver receives.
 */
class StockTransferTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_transfer_a';

    private const SECOND_STORE_DATABASE = 'store_test_transfer_b';

    private Store $sender;

    private Store $receiver;

    private User $senderAdmin;

    private User $receiverAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sender = $this->prepareStoreDatabase(['code' => 'test_transfer_a', 'name' => 'Toko Asal', 'receipt_prefix' => 'TA']);
        $this->receiver = $this->prepareStoreDatabase(['code' => 'test_transfer_b', 'name' => 'Toko Tujuan', 'receipt_prefix' => 'TB'], self::SECOND_STORE_DATABASE);

        $this->senderAdmin = $this->userIn($this->sender, UserRole::StoreAdmin);
        $this->receiverAdmin = $this->userIn($this->receiver, UserRole::StoreAdmin);
    }

    private function userIn(Store $store, UserRole $role): User
    {
        $user = User::factory()->create();
        $store->users()->attach($user->id, ['role_id' => Role::idOf($role)]);

        return $user;
    }

    /**
     * An item counted in PCS (price 10.000) and also sold by the DUS of 12, with its stock in the main warehouse.
     */
    private function productIn(Store $store, string $name, string $sku, string $pieces = '100'): Product
    {
        return $store->run(function () use ($store, $name, $sku, $pieces): Product {
            $pcs = Unit::query()->firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces']);
            $dus = Unit::query()->firstOrCreate(['code' => 'DUS'], ['name' => 'Dus']);

            $product = Product::factory()->create(['name' => $name, 'sku' => $sku, 'base_unit_code' => $pcs->code]);

            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => $pcs->code, 'conversion_factor' => 1, 'is_base' => true, 'selling_price' => 10000, 'sort_order' => 0]);
            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => $dus->code, 'conversion_factor' => 12, 'is_base' => false, 'is_default_sale' => false, 'selling_price' => 110000, 'sort_order' => 1]);

            Stock::query()->updateOrInsert(['product_id' => $product->id, 'warehouse_id' => $this->mainWarehouseOf($store)->id], ['quantity' => $pieces]);

            return $product;
        });
    }

    /**
     * Wire counted in MTR and sold by the ROL of 100 m, a sealed pack: 400 m of which 3 rolls are whole.
     */
    private function wireIn(Store $store, string $name, string $sku): Product
    {
        return $store->run(function () use ($store, $name, $sku): Product {
            $mtr = Unit::query()->firstOrCreate(['code' => 'MTR'], ['name' => 'Meter']);
            $rol = Unit::query()->firstOrCreate(['code' => 'ROL'], ['name' => 'Roll']);

            $product = Product::factory()->create(['name' => $name, 'sku' => $sku, 'base_unit_code' => $mtr->code]);

            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => $mtr->code, 'conversion_factor' => 1, 'is_base' => true, 'selling_price' => 1000, 'sort_order' => 0]);
            ProductUnit::factory()->create(['product_id' => $product->id, 'unit_code' => $rol->code, 'conversion_factor' => 100, 'is_base' => false, 'is_default_sale' => false, 'is_sealed_pack' => true, 'selling_price' => 90000, 'sort_order' => 1]);

            Stock::query()->updateOrInsert(['product_id' => $product->id, 'warehouse_id' => $this->mainWarehouseOf($store)->id], ['quantity' => '400', 'intact_packs' => 3]);

            return $product;
        });
    }

    private function mainWarehouseOf(Store $store): Warehouse
    {
        return $store->run(fn () => Warehouse::query()->where('code', 'MAIN')->firstOrFail());
    }

    /**
     * @return array{quantity: string, intact_packs: int}
     */
    private function shelf(Store $store, Product $product): array
    {
        return $store->run(function () use ($store, $product): array {
            $stock = Stock::query()->where('product_id', $product->id)->where('warehouse_id', $this->mainWarehouseOf($store)->id)->firstOrFail();

            return ['quantity' => (string) $stock->quantity, 'intact_packs' => $stock->intact_packs];
        });
    }

    private function unitOf(Store $store, Product $product, string $code): ProductUnit
    {
        return $store->run(fn () => ProductUnit::query()->where('product_id', $product->id)->where('unit_code', $code)->firstOrFail());
    }

    /**
     * @param  list<array{product: Product, unit: string, quantity: string}>  $lines
     * @return array<string, mixed>
     */
    private function sendPayload(array $lines, ?Store $to = null, ?string $clientUuid = null): array
    {
        return [
            'client_uuid' => $clientUuid ?? Str::uuid()->toString(),
            'to_store_id' => ($to ?? $this->receiver)->id,
            'notes' => 'Diambil sopir toko',
            'lines' => array_map(fn (array $line): array => [
                'product_id' => $line['product']->id,
                'product_unit_id' => $this->unitOf($this->sender, $line['product'], $line['unit'])->id,
                'quantity' => $line['quantity'],
            ], $lines),
        ];
    }

    private function sendFromSender(array $lines, ?Store $to = null): StockTransfer
    {
        $this->actingAs($this->senderAdmin)->post($this->senderUrl('store'), $this->sendPayload($lines, $to))->assertSessionHasNoErrors();

        return StockTransfer::query()->latest('id')->firstOrFail();
    }

    private function senderUrl(string $route, array $parameters = []): string
    {
        return route("tenant.stock-transfers.{$route}", ['tenant' => $this->sender->code, ...$parameters]);
    }

    private function receiverUrl(string $route, array $parameters = []): string
    {
        return route("tenant.stock-transfers.{$route}", ['tenant' => $this->receiver->code, ...$parameters]);
    }

    /**
     * What the receiver types for the first line of a transfer: the product of its own store, the unit and how many came.
     *
     * @return array{lines: list<array<string, mixed>>}
     */
    private function receivePayload(StockTransfer $transfer, Product $receiverProduct, string $unit, string $quantity, ?string $note = null): array
    {
        return ['lines' => [[
            'item_id' => $transfer->items()->firstOrFail()->id,
            'product_id' => $receiverProduct->id,
            'product_unit_id' => $this->unitOf($this->receiver, $receiverProduct, $unit)->id,
            'quantity' => $quantity,
            'note' => $note,
        ]]];
    }

    public function test_sending_takes_the_goods_off_the_shelf_and_records_the_transfer(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');

        $transfer = $this->sendFromSender([['product' => $paint, 'unit' => 'DUS', 'quantity' => '2']]);

        $this->assertSame('76.000', $this->shelf($this->sender, $paint)['quantity']);
        $this->assertSame(StockTransferStatus::Sent, $transfer->status);
        $this->assertNull($transfer->pending_action);
        $this->assertSame($this->sender->id, $transfer->from_store_id);
        $this->assertSame($this->receiver->id, $transfer->to_store_id);
        $this->assertStringStartsWith('TRF/TA/', $transfer->number);

        $item = $transfer->items()->firstOrFail();
        $this->assertSame(['TA-001', 'Cat Tembok', 'PCS', 'DUS', '2.000', '24.000'], [$item->from_sku, $item->from_name, $item->base_unit_code, $item->entered_unit_code, $item->entered_quantity, $item->sent_quantity]);
        $this->assertSame(['10000.00', 'PCS'], [$item->selling_price, $item->selling_price_unit_code]);

        $movement = $this->sender->run(fn () => StockMovement::query()->where('type', StockMovementType::TransferOut)->firstOrFail());
        $this->assertSame('-24.000', (string) $movement->quantity);
        $this->assertSame('Transfer ke Toko Tujuan', $movement->note);
        $this->assertSame($transfer->id, $movement->reference_id);
    }

    public function test_sending_more_than_the_shelf_holds_is_refused_and_leaves_no_document(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001', '10');

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('store'), $this->sendPayload([['product' => $paint, 'unit' => 'DUS', 'quantity' => '1']]))
            ->assertSessionHas('error');

        $this->assertSame('10.000', $this->shelf($this->sender, $paint)['quantity']);
        $this->assertSame(0, StockTransfer::query()->count());
    }

    public function test_a_transfer_goes_only_to_another_active_store(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('store'), $this->sendPayload([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']], $this->sender))
            ->assertSessionHas('error');

        $this->receiver->forceFill(['status' => StoreStatus::Inactive])->save();

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('store'), $this->sendPayload([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]))
            ->assertSessionHas('error');

        $this->assertSame('100.000', $this->shelf($this->sender, $paint)['quantity']);
        $this->assertSame(0, StockTransfer::query()->count());
    }

    public function test_sending_the_same_client_uuid_twice_makes_one_transfer(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $payload = $this->sendPayload([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('store'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($this->senderAdmin)->post($this->senderUrl('store'), $payload)->assertSessionHasNoErrors();

        $this->assertSame(1, StockTransfer::query()->count());
        $this->assertSame('95.000', $this->shelf($this->sender, $paint)['quantity']);
    }

    public function test_a_unit_that_is_not_the_products_is_refused(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $other = $this->productIn($this->sender, 'Cat Besi', 'TA-002');
        $payload = $this->sendPayload([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);
        $payload['lines'][0]['product_unit_id'] = $this->unitOf($this->sender, $other, 'PCS')->id;

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('store'), $payload)->assertSessionHas('error');

        $this->assertSame('100.000', $this->shelf($this->sender, $paint)['quantity']);
    }

    /**
     * Sets the given quantity of a product aside for a customer order that is ready to be collected.
     */
    private function reserveForReadyOrder(Store $store, Product $product, string $baseQuantity): void
    {
        $store->run(function () use ($store, $product, $baseQuantity): void {
            $register = Register::query()->where('code', 'K1')->firstOrFail();
            $shift = CashShift::factory()->create(['register_id' => $register->id]);
            $unit = ProductUnit::query()->where('product_id', $product->id)->where('is_base', true)->firstOrFail();

            $orderId = DB::table('customer_orders')->insertGetId([
                'client_uuid' => Str::uuid()->toString(), 'number' => 'PS/TEST/0001', 'register_id' => $register->id, 'cash_shift_id' => $shift->id,
                'warehouse_id' => $this->mainWarehouseOf($store)->id, 'status' => 'ready', 'customer_name' => 'Budi', 'customer_phone' => '0812',
                'total' => 100000, 'ordered_at' => now(), 'business_date' => today(), 'ready_at' => now(), 'created_by' => 1, 'created_by_name' => 'Kasir',
                'created_at' => now(), 'updated_at' => now(),
            ]);

            DB::table('customer_order_items')->insert([
                'customer_order_id' => $orderId, 'product_id' => $product->id, 'product_unit_id' => $unit->id, 'product_name' => $product->name, 'unit_name' => 'PCS',
                'quantity' => $baseQuantity, 'conversion_snapshot' => 1, 'base_quantity' => $baseQuantity, 'unit_price' => 10000, 'subtotal' => 100000,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });
    }

    public function test_goods_set_aside_for_a_customer_order_are_not_sent(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $this->reserveForReadyOrder($this->sender, $paint, '30');

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('store'), $this->sendPayload([['product' => $paint, 'unit' => 'PCS', 'quantity' => '71']]))
            ->assertSessionHas('error');

        $this->assertSame(0, StockTransfer::query()->count());

        $this->sendFromSender([['product' => $paint, 'unit' => 'PCS', 'quantity' => '70']]);

        $this->assertSame('30.000', $this->shelf($this->sender, $paint)['quantity']);
    }

    public function test_a_whole_roll_sent_by_the_roll_takes_a_whole_pack(): void
    {
        $wire = $this->wireIn($this->sender, 'Kawat', 'TA-W');

        $transfer = $this->sendFromSender([['product' => $wire, 'unit' => 'ROL', 'quantity' => '1']]);

        $this->assertSame(['300.000', 2], array_values($this->shelf($this->sender, $wire)));
        $this->assertSame(1, $transfer->items()->firstOrFail()->sent_packs);
    }

    public function test_metres_that_outrun_the_loose_wire_open_a_pack(): void
    {
        $wire = $this->wireIn($this->sender, 'Kawat', 'TA-W');

        $transfer = $this->sendFromSender([['product' => $wire, 'unit' => 'MTR', 'quantity' => '150']]);

        $this->assertSame(['250.000', 2], array_values($this->shelf($this->sender, $wire)));
        $this->assertSame(1, $transfer->items()->firstOrFail()->sent_packs);
    }

    public function test_part_of_a_roll_cannot_be_sent_by_the_roll(): void
    {
        $wire = $this->wireIn($this->sender, 'Kawat', 'TA-W');

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('store'), $this->sendPayload([['product' => $wire, 'unit' => 'ROL', 'quantity' => '1.5']]))
            ->assertSessionHas('error');

        $this->assertSame('400.000', $this->shelf($this->sender, $wire)['quantity']);
    }

    public function test_receiving_puts_the_goods_in_the_product_the_receiver_picks(): void
    {
        $senderPaint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $receiverPaint = $this->productIn($this->receiver, 'Tembok Cat 5kg', 'TB-777', '10');
        $transfer = $this->sendFromSender([['product' => $senderPaint, 'unit' => 'DUS', 'quantity' => '2']]);

        $this->actingAs($this->receiverAdmin)->post($this->receiverUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $receiverPaint, 'DUS', '2'))
            ->assertSessionHas('success');

        $this->assertSame('34.000', $this->shelf($this->receiver, $receiverPaint)['quantity']);

        $transfer->refresh();
        $this->assertSame(StockTransferStatus::Received, $transfer->status);
        $this->assertFalse($transfer->has_variance);
        $this->assertSame($this->receiverAdmin->id, $transfer->received_by);

        $item = $transfer->items()->firstOrFail();
        $this->assertSame(['TB-777', 'Tembok Cat 5kg', '24.000'], [$item->to_sku, $item->to_name, $item->received_quantity]);

        $movement = $this->receiver->run(fn () => StockMovement::query()->where('type', StockMovementType::TransferIn)->firstOrFail());
        $this->assertSame(['24.000', 'Transfer dari Toko Asal'], [(string) $movement->quantity, $movement->note]);
    }

    public function test_receiving_fewer_than_sent_needs_a_note_and_marks_the_variance(): void
    {
        $senderPaint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $receiverPaint = $this->productIn($this->receiver, 'Tembok Cat 5kg', 'TB-777', '10');
        $transfer = $this->sendFromSender([['product' => $senderPaint, 'unit' => 'PCS', 'quantity' => '24']]);

        $this->actingAs($this->receiverAdmin)->post($this->receiverUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $receiverPaint, 'PCS', '20'))
            ->assertSessionHas('error');

        $this->assertSame('10.000', $this->shelf($this->receiver, $receiverPaint)['quantity']);
        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);

        $this->actingAs($this->receiverAdmin)->post($this->receiverUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $receiverPaint, 'PCS', '20', 'Empat pecah di jalan'))
            ->assertSessionHas('success');

        $this->assertSame('30.000', $this->shelf($this->receiver, $receiverPaint)['quantity']);
        $this->assertTrue($transfer->refresh()->has_variance);
        $this->assertSame('Empat pecah di jalan', $transfer->items()->firstOrFail()->variance_note);
    }

    public function test_receiving_into_a_product_with_another_base_unit_is_refused(): void
    {
        $senderPaint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $receiverWire = $this->wireIn($this->receiver, 'Kawat', 'TB-W');
        $transfer = $this->sendFromSender([['product' => $senderPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->receiverAdmin)->post($this->receiverUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $receiverWire, 'MTR', '5'))
            ->assertSessionHas('error');

        $this->assertSame('400.000', $this->shelf($this->receiver, $receiverWire)['quantity']);
        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);
    }

    public function test_received_packs_follow_what_the_product_can_hold(): void
    {
        $senderWire = $this->wireIn($this->sender, 'Kawat', 'TA-W');
        $receiverWire = $this->wireIn($this->receiver, 'Kawat 100m', 'TB-W');
        $transfer = $this->sendFromSender([['product' => $senderWire, 'unit' => 'ROL', 'quantity' => '2']]);

        $this->actingAs($this->receiverAdmin)->post($this->receiverUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $receiverWire, 'MTR', '150', 'Satu rol terpotong'))
            ->assertSessionHas('success');

        $this->assertSame(['550.000', 4], array_values($this->shelf($this->receiver, $receiverWire)));
        $this->assertSame(1, $transfer->items()->firstOrFail()->received_packs);
    }

    public function test_the_sender_cannot_receive_and_the_receiver_cannot_cancel(): void
    {
        $senderPaint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $receiverPaint = $this->productIn($this->receiver, 'Tembok Cat 5kg', 'TB-777', '10');
        $transfer = $this->sendFromSender([['product' => $senderPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $senderPaint, 'PCS', '5'))
            ->assertSessionHas('error');
        $this->actingAs($this->receiverAdmin)->post($this->receiverUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => 'Salah kirim'])
            ->assertSessionHas('error');

        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);
        $this->assertSame('95.000', $this->shelf($this->sender, $senderPaint)['quantity']);
        $this->assertSame('10.000', $this->shelf($this->receiver, $receiverPaint)['quantity']);
    }

    public function test_cancelling_a_sent_transfer_puts_the_goods_back(): void
    {
        $wire = $this->wireIn($this->sender, 'Kawat', 'TA-W');
        $transfer = $this->sendFromSender([['product' => $wire, 'unit' => 'ROL', 'quantity' => '1']]);

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => 'Toko tujuan tutup'])
            ->assertSessionHas('success');

        $this->assertSame(['400.000', 3], array_values($this->shelf($this->sender, $wire)));

        $transfer->refresh();
        $this->assertSame(StockTransferStatus::Cancelled, $transfer->status);
        $this->assertSame('Toko tujuan tutup', $transfer->cancel_reason);
        $this->assertSame($this->senderAdmin->id, $transfer->cancelled_by);
    }

    public function test_a_cancel_needs_a_reason(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $transfer = $this->sendFromSender([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);
    }

    public function test_a_received_transfer_can_no_longer_be_cancelled_or_received_again(): void
    {
        $senderPaint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $receiverPaint = $this->productIn($this->receiver, 'Tembok Cat 5kg', 'TB-777', '10');
        $transfer = $this->sendFromSender([['product' => $senderPaint, 'unit' => 'PCS', 'quantity' => '5']]);
        $receiveUrl = $this->receiverUrl('receive', ['stock_transfer' => $transfer->id]);

        $this->actingAs($this->receiverAdmin)->post($receiveUrl, $this->receivePayload($transfer, $receiverPaint, 'PCS', '5'))->assertSessionHas('success');
        $this->actingAs($this->receiverAdmin)->post($receiveUrl, $this->receivePayload($transfer, $receiverPaint, 'PCS', '5'))->assertSessionHas('error');
        $this->actingAs($this->senderAdmin)->post($this->senderUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => 'Salah kirim'])->assertSessionHas('error');

        $this->assertSame('15.000', $this->shelf($this->receiver, $receiverPaint)['quantity']);
        $this->assertSame('95.000', $this->shelf($this->sender, $senderPaint)['quantity']);
    }

    public function test_a_send_that_stopped_after_the_stock_moved_is_finished_without_taking_the_goods_twice(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $transfer = $this->sendFromSender([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        // As if closing the central document had failed after the store's stock was written.
        $transfer->forceFill(['status' => StockTransferStatus::Draft, 'pending_action' => StockTransferStep::Send, 'sent_at' => null])->save();

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('resume', ['stock_transfer' => $transfer->id]))->assertSessionHas('success');

        $this->assertSame('95.000', $this->shelf($this->sender, $paint)['quantity']);
        $this->assertSame(1, $this->sender->run(fn () => StockMovement::query()->where('type', StockMovementType::TransferOut)->count()));

        $transfer->refresh();
        $this->assertSame(StockTransferStatus::Sent, $transfer->status);
        $this->assertNull($transfer->pending_action);
    }

    public function test_a_receive_that_stopped_after_the_stock_moved_is_finished_with_what_was_picked(): void
    {
        $senderPaint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $receiverPaint = $this->productIn($this->receiver, 'Tembok Cat 5kg', 'TB-777', '10');
        $transfer = $this->sendFromSender([['product' => $senderPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->receiverAdmin)->post($this->receiverUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $receiverPaint, 'PCS', '5'))->assertSessionHas('success');

        $transfer->forceFill(['status' => StockTransferStatus::Sent, 'pending_action' => StockTransferStep::Receive, 'received_at' => null, 'received_by' => null])->save();

        $this->actingAs($this->receiverAdmin)->post($this->receiverUrl('resume', ['stock_transfer' => $transfer->id]))->assertSessionHas('success');

        $this->assertSame('15.000', $this->shelf($this->receiver, $receiverPaint)['quantity']);
        $this->assertSame(StockTransferStatus::Received, $transfer->refresh()->status);
    }

    public function test_a_step_that_is_running_blocks_a_different_one(): void
    {
        $senderPaint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $transfer = $this->sendFromSender([['product' => $senderPaint, 'unit' => 'PCS', 'quantity' => '5']]);
        $transfer->forceFill(['pending_action' => StockTransferStep::Receive])->save();

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => 'Salah kirim'])
            ->assertSessionHas('error');

        $this->assertSame('95.000', $this->shelf($this->sender, $senderPaint)['quantity']);
    }

    public function test_a_transfer_with_nothing_stopped_has_nothing_to_continue(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $transfer = $this->sendFromSender([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->senderAdmin)->post($this->senderUrl('resume', ['stock_transfer' => $transfer->id]))->assertSessionHas('error');
    }

    public function test_the_transfer_numbers_run_on_per_sending_store(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');

        $first = $this->sendFromSender([['product' => $paint, 'unit' => 'PCS', 'quantity' => '1']]);
        $second = $this->sendFromSender([['product' => $paint, 'unit' => 'PCS', 'quantity' => '1']]);

        $period = now()->format('ym');
        $this->assertSame(["TRF/TA/{$period}/0001", "TRF/TA/{$period}/0002"], [$first->number, $second->number]);
    }

    public function test_the_receiver_sees_the_transfer_waiting_and_the_sender_sees_it_leave(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $transfer = $this->sendFromSender([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->receiverAdmin)->get($this->receiverUrl('index', ['tab' => 'in']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tenant/StockTransfers/Index')
                ->where('tab', 'in')
                ->where('waiting_count', 1)
                ->where('transfers.data.0.number', $transfer->number)
                ->where('transfers.data.0.from_store_name', 'Toko Asal')
                ->where('menu_badges.stock_transfers', 1));

        $this->actingAs($this->senderAdmin)->get($this->senderUrl('index', ['tab' => 'out']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tab', 'out')->where('transfers.data.0.to_store_name', 'Toko Tujuan')->where('transfers.data.0.status', 'sent'));
    }

    public function test_an_unfinished_transfer_is_not_listed_or_shown_to_the_receiver(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $transfer = $this->sendFromSender([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);
        $transfer->forceFill(['status' => StockTransferStatus::Draft, 'pending_action' => StockTransferStep::Send])->save();

        $this->actingAs($this->receiverAdmin)->get($this->receiverUrl('index', ['tab' => 'in']))
            ->assertInertia(fn (Assert $page) => $page->where('transfers.total', 0));
        $this->actingAs($this->receiverAdmin)->get($this->receiverUrl('show', ['stock_transfer' => $transfer->id]))->assertNotFound();
        $this->actingAs($this->senderAdmin)->get($this->senderUrl('show', ['stock_transfer' => $transfer->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('transfer.can_resume', true)->where('transfer.can_cancel', false));
    }

    public function test_the_detail_offers_to_each_store_only_what_it_may_do(): void
    {
        $senderPaint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $transfer = $this->sendFromSender([['product' => $senderPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->senderAdmin)->get($this->senderUrl('show', ['stock_transfer' => $transfer->id]))
            ->assertInertia(fn (Assert $page) => $page->where('transfer.is_sender', true)->where('transfer.can_cancel', true)->where('transfer.can_receive', false));

        $this->actingAs($this->receiverAdmin)->get($this->receiverUrl('show', ['stock_transfer' => $transfer->id]))
            ->assertInertia(fn (Assert $page) => $page->where('transfer.is_receiver', true)->where('transfer.can_receive', true)->where('transfer.can_cancel', false));
    }

    public function test_the_permissions_decide_who_may_send_and_who_may_receive(): void
    {
        $cashier = $this->userIn($this->sender, UserRole::Cashier);
        $clerk = $this->userIn($this->receiver, UserRole::WarehouseStaff);

        $this->actingAs($cashier)->get($this->senderUrl('index'))->assertForbidden();
        $this->actingAs($clerk)->get($this->receiverUrl('create'))->assertForbidden();
        $this->actingAs($clerk)->get($this->receiverUrl('index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tab', 'in')->where('can_send', false)->where('can_receive', true));
    }

    public function test_the_product_picker_offers_the_units_to_send_in(): void
    {
        $this->productIn($this->sender, 'Cat Tembok', 'TA-001');

        $this->actingAs($this->senderAdmin)->getJson(route('tenant.products.search', ['tenant' => $this->sender->code, 'q' => 'Tembok']))
            ->assertOk()
            ->assertJsonPath('data.0.unit_options.0.code', 'PCS')
            ->assertJsonPath('data.0.unit_options.1.code', 'DUS');
    }

    public function test_the_stock_history_of_both_stores_names_the_transfer_document(): void
    {
        $senderPaint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $receiverPaint = $this->productIn($this->receiver, 'Tembok Cat 5kg', 'TB-777', '10');
        $transfer = $this->sendFromSender([['product' => $senderPaint, 'unit' => 'PCS', 'quantity' => '5']]);
        $this->actingAs($this->receiverAdmin)->post($this->receiverUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $receiverPaint, 'PCS', '5'));

        $this->actingAs($this->senderAdmin)->get(route('tenant.stock-history.index', ['tenant' => $this->sender->code, 'product' => $senderPaint->id]))
            ->assertInertia(fn (Assert $page) => $page->where('movements.data.0.document_number', $transfer->number)->where('movements.data.0.type_label', 'Transfer keluar'));

        $this->actingAs($this->receiverAdmin)->get(route('tenant.stock-history.index', ['tenant' => $this->receiver->code, 'product' => $receiverPaint->id]))
            ->assertInertia(fn (Assert $page) => $page->where('movements.data.0.document_number', $transfer->number)->where('movements.data.0.type_label', 'Transfer masuk'));
    }

    public function test_the_picker_of_goods_to_send_puts_what_is_out_of_stock_last_and_gives_the_stock(): void
    {
        $this->productIn($this->sender, 'Semen A', 'TA-A', '0');
        $this->productIn($this->sender, 'Semen B', 'TA-B', '30');
        $this->productIn($this->sender, 'Semen C', 'TA-C', '5');
        $search = fn (array $query) => $this->actingAs($this->senderAdmin)->getJson(route('tenant.products.search', ['tenant' => $this->sender->code, 'q' => 'Semen', ...$query]))->assertOk();

        $inStockFirst = $search(['with_stock' => 1]);
        $this->assertSame(['Semen B', 'Semen C', 'Semen A'], $inStockFirst->json('data.*.name'));
        $this->assertSame([30.0, 5.0, 0.0], array_map('floatval', $inStockFirst->json('data.*.stock')));
        $this->assertSame([null, null, null], $inStockFirst->json('data.*.intact_packs'));

        $byName = $search([]);
        $this->assertSame(['Semen A', 'Semen B', 'Semen C'], $byName->json('data.*.name'));
        $this->assertArrayNotHasKey('stock', $byName->json('data.0'));
    }

    public function test_the_picker_gives_the_whole_rolls_of_a_product_with_a_sealed_pack(): void
    {
        $this->wireIn($this->sender, 'Kawat Bendrat', 'TA-W');

        $this->actingAs($this->senderAdmin)->getJson(route('tenant.products.search', ['tenant' => $this->sender->code, 'q' => 'Kawat', 'with_stock' => 1]))
            ->assertOk()
            ->assertJsonPath('data.0.intact_packs', 3)
            ->assertJsonPath('data.0.unit_options.1.is_sealed_pack', true);
    }

    public function test_the_service_takes_the_transfer_of_the_store_that_acts_only(): void
    {
        $paint = $this->productIn($this->sender, 'Cat Tembok', 'TA-001');
        $transfer = $this->sendFromSender([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->expectExceptionMessage('Transfer ini bukan milik toko ini.');

        $this->sender->run(fn () => app(StockTransferService::class)->receive($this->senderAdmin, $this->sender, $transfer, []));
    }
}
