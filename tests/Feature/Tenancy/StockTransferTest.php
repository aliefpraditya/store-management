<?php

namespace Tests\Feature\Tenancy;

use App\Enums\StockMovementType;
use App\Enums\StockTransferStatus;
use App\Enums\StockTransferStep;
use App\Enums\StoreStatus;
use App\Enums\UserRole;
use App\Models\CashShift;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Register;
use App\Models\Role;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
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
 * Goods asked of one store by another. Each store has its own database, so the test class prepares two, and every request
 * is made on the path of the store that acts: the requester asks, withdraws and receives; the giver prepares, rejects, sends
 * and takes a shipment back. Product names and skus differ per store on purpose.
 */
class StockTransferTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_transfer_a';

    private const SECOND_STORE_DATABASE = 'store_test_transfer_b';

    private Store $giver;

    private Store $requester;

    private User $giverAdmin;

    private User $requesterAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->giver = $this->prepareStoreDatabase(['code' => 'test_transfer_a', 'name' => 'Toko Asal', 'receipt_prefix' => 'TA']);
        $this->requester = $this->prepareStoreDatabase(['code' => 'test_transfer_b', 'name' => 'Toko Tujuan', 'receipt_prefix' => 'TB'], self::SECOND_STORE_DATABASE);

        $this->giverAdmin = $this->userIn($this->giver, UserRole::StoreAdmin);
        $this->requesterAdmin = $this->userIn($this->requester, UserRole::StoreAdmin);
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

    private function giverUrl(string $route, array $parameters = []): string
    {
        return route("tenant.stock-transfers.{$route}", ['tenant' => $this->giver->code, ...$parameters]);
    }

    private function requesterUrl(string $route, array $parameters = []): string
    {
        return route("tenant.stock-transfers.{$route}", ['tenant' => $this->requester->code, ...$parameters]);
    }

    /**
     * @param  list<array{product: Product, unit: string, quantity: string}>  $lines  products of the requester
     * @return array<string, mixed>
     */
    private function requestPayload(array $lines, ?Store $from = null, ?string $clientUuid = null): array
    {
        return [
            'client_uuid' => $clientUuid ?? Str::uuid()->toString(),
            'from_store_id' => ($from ?? $this->giver)->id,
            'notes' => 'Untuk proyek ruko',
            'lines' => array_map(fn (array $line): array => [
                'product_id' => $line['product']->id,
                'product_unit_id' => $this->unitOf($this->requester, $line['product'], $line['unit'])->id,
                'quantity' => $line['quantity'],
            ], $lines),
        ];
    }

    /**
     * @param  list<array{product: Product, unit: string, quantity: string}>  $lines
     */
    private function askFor(array $lines): StockTransfer
    {
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('store'), $this->requestPayload($lines))->assertSessionHasNoErrors();

        return StockTransfer::query()->latest('id')->firstOrFail();
    }

    private function prepared(StockTransfer $transfer): StockTransfer
    {
        $this->actingAs($this->giverAdmin)->post($this->giverUrl('prepare', ['stock_transfer' => $transfer->id]))->assertSessionHas('success');

        return $transfer->refresh();
    }

    /**
     * What the giver types: `$fills` has one entry per requested line (a product of the giver, or only a quantity of 0 for a
     * line it cannot fill), `$added` the substitutes.
     *
     * @param  list<array{product?: Product, unit?: string, quantity: string}>  $fills
     * @param  list<array{product: Product, unit: string, quantity: string}>  $added
     * @return array<string, mixed>
     */
    private function preparationPayload(StockTransfer $transfer, array $fills, array $added = []): array
    {
        $items = $transfer->items()->where('is_added', false)->orderBy('id')->get()->values();

        return [
            'lines' => $items->map(function (StockTransferItem $item, int $index) use ($fills): array {
                $product = $fills[$index]['product'] ?? null;

                return [
                    'item_id' => $item->id,
                    'product_id' => $product?->id,
                    'product_unit_id' => $product === null ? null : $this->unitOf($this->giver, $product, $fills[$index]['unit'])->id,
                    'quantity' => $fills[$index]['quantity'],
                ];
            })->all(),
            'added_lines' => array_map(fn (array $line): array => [
                'product_id' => $line['product']->id,
                'product_unit_id' => $this->unitOf($this->giver, $line['product'], $line['unit'])->id,
                'quantity' => $line['quantity'],
            ], $added),
        ];
    }

    /**
     * A request that was asked for, prepared and sent.
     *
     * @param  list<array{product: Product, unit: string, quantity: string}>  $requestLines
     * @param  list<array{product?: Product, unit?: string, quantity: string}>  $fills
     * @param  list<array{product: Product, unit: string, quantity: string}>  $added
     */
    private function sentTransfer(array $requestLines, array $fills, array $added = []): StockTransfer
    {
        $transfer = $this->prepared($this->askFor($requestLines));

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, $fills, $added))
            ->assertSessionHas('success');

        return $transfer->refresh();
    }

    /**
     * The usual case: the requester asks for one product and the giver sends the one it pairs with it.
     */
    private function sentPaint(Product $requesterPaint, Product $giverPaint, string $unit = 'PCS', string $quantity = '24'): StockTransfer
    {
        return $this->sentTransfer(
            [['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => $quantity]],
            [['product' => $giverPaint, 'unit' => $unit, 'quantity' => $quantity]],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function receiveLine(StockTransferItem $item, Product $product, string $unit, string $quantity, ?string $note = null): array
    {
        return [
            'item_id' => $item->id,
            'product_id' => $product->id,
            'product_unit_id' => $this->unitOf($this->requester, $product, $unit)->id,
            'quantity' => $quantity,
            'note' => $note,
        ];
    }

    /**
     * @return array{lines: list<array<string, mixed>>}
     */
    private function receivePayload(StockTransfer $transfer, Product $product, string $unit, string $quantity, ?string $note = null): array
    {
        return ['lines' => [$this->receiveLine($transfer->items()->orderBy('id')->firstOrFail(), $product, $unit, $quantity, $note)]];
    }

    private function receive(StockTransfer $transfer, array $payload): void
    {
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('receive', ['stock_transfer' => $transfer->id]), $payload)->assertSessionHas('success');
    }

    /* ---------- Asking ---------- */

    public function test_asking_records_the_request_and_moves_no_stock(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');

        $transfer = $this->askFor([['product' => $requesterPaint, 'unit' => 'DUS', 'quantity' => '2']]);

        $this->assertSame(StockTransferStatus::Requested, $transfer->status);
        $this->assertNull($transfer->pending_action);
        $this->assertSame($this->giver->id, $transfer->from_store_id);
        $this->assertSame($this->requester->id, $transfer->to_store_id);
        $this->assertSame($this->requesterAdmin->id, $transfer->requested_by);
        $this->assertNotNull($transfer->requested_at);
        $this->assertStringStartsWith('TRF/TB/', $transfer->number);

        $item = $transfer->items()->firstOrFail();
        $this->assertSame(['TB-777', 'Tembok Cat 5kg', 'PCS', 'DUS', '2.000', '24.000'], [$item->to_sku, $item->to_name, $item->base_unit_code, $item->requested_unit_code, $item->requested_quantity, $item->requested_base_quantity]);
        $this->assertNull($item->from_product_id);
        $this->assertFalse($item->is_added);
        $this->assertFalse($item->isShipped());

        $this->assertSame('10.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
        $this->assertSame('100.000', $this->shelf($this->giver, $giverPaint)['quantity']);
    }

    public function test_a_request_goes_only_to_another_active_store(): void
    {
        $paint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $lines = [['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']];

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('store'), $this->requestPayload($lines, $this->requester))->assertSessionHas('error');

        $this->giver->forceFill(['status' => StoreStatus::Inactive])->save();

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('store'), $this->requestPayload($lines))->assertSessionHas('error');

        $this->assertSame(0, StockTransfer::query()->count());
    }

    public function test_asking_with_the_same_client_uuid_twice_makes_one_request(): void
    {
        $paint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $payload = $this->requestPayload([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('store'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('store'), $payload)->assertSessionHasNoErrors();

        $this->assertSame(1, StockTransfer::query()->count());
    }

    public function test_a_request_needs_a_line_with_a_quantity_above_zero(): void
    {
        $paint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('store'), [...$this->requestPayload([]), 'lines' => []])->assertSessionHasErrors('lines');
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('store'), $this->requestPayload([['product' => $paint, 'unit' => 'PCS', 'quantity' => '0']]))->assertSessionHasErrors('lines.0.quantity');

        $this->assertSame(0, StockTransfer::query()->count());
    }

    public function test_a_unit_that_is_not_the_products_is_refused(): void
    {
        $paint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $other = $this->productIn($this->requester, 'Cat Besi', 'TB-002');
        $payload = $this->requestPayload([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);
        $payload['lines'][0]['product_unit_id'] = $this->unitOf($this->requester, $other, 'PCS')->id;

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('store'), $payload)->assertSessionHas('error');

        $this->assertSame(0, StockTransfer::query()->count());
    }

    public function test_the_transfer_numbers_run_on_per_requesting_store(): void
    {
        $paint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');

        $first = $this->askFor([['product' => $paint, 'unit' => 'PCS', 'quantity' => '1']]);
        $second = $this->askFor([['product' => $paint, 'unit' => 'PCS', 'quantity' => '1']]);

        $period = now()->format('ym');
        $this->assertSame(["TRF/TB/{$period}/0001", "TRF/TB/{$period}/0002"], [$first->number, $second->number]);
    }

    /* ---------- Taking the request on, rejecting and withdrawing ---------- */

    public function test_the_giver_takes_a_request_on_and_nobody_else_can(): void
    {
        $paint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $transfer = $this->askFor([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('prepare', ['stock_transfer' => $transfer->id]))->assertSessionHas('error');
        $this->assertSame(StockTransferStatus::Requested, $transfer->refresh()->status);

        $this->prepared($transfer);

        $this->assertSame(StockTransferStatus::Prepared, $transfer->status);
        $this->assertSame($this->giverAdmin->id, $transfer->prepared_by);
        $this->assertNotNull($transfer->prepared_at);

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('prepare', ['stock_transfer' => $transfer->id]))->assertSessionHas('error');
    }

    public function test_the_giver_may_reject_a_request_before_it_sends_with_a_reason(): void
    {
        $paint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $requested = $this->askFor([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('reject', ['stock_transfer' => $requested->id]), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('reject', ['stock_transfer' => $requested->id]), ['reason' => 'Tidak jadi'])->assertSessionHas('error');
        $this->actingAs($this->giverAdmin)->post($this->giverUrl('reject', ['stock_transfer' => $requested->id]), ['reason' => 'Stok habis'])->assertSessionHas('success');

        $requested->refresh();
        $this->assertSame([StockTransferStatus::Rejected, 'Stok habis', $this->giverAdmin->id], [$requested->status, $requested->reject_reason, $requested->rejected_by]);

        $prepared = $this->prepared($this->askFor([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]));
        $this->actingAs($this->giverAdmin)->post($this->giverUrl('reject', ['stock_transfer' => $prepared->id]), ['reason' => 'Barang dijual'])->assertSessionHas('success');
        $this->assertSame(StockTransferStatus::Rejected, $prepared->refresh()->status);
    }

    public function test_a_request_that_was_sent_can_no_longer_be_rejected(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint);

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('reject', ['stock_transfer' => $transfer->id]), ['reason' => 'Terlambat'])->assertSessionHas('error');

        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);
    }

    public function test_the_requester_may_withdraw_a_request_until_the_giver_takes_it_on(): void
    {
        $paint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $transfer = $this->askFor([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('withdraw', ['stock_transfer' => $transfer->id]), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->giverAdmin)->post($this->giverUrl('withdraw', ['stock_transfer' => $transfer->id]), ['reason' => 'Salah toko'])->assertSessionHas('error');
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('withdraw', ['stock_transfer' => $transfer->id]), ['reason' => 'Salah pilih barang'])->assertSessionHas('success');

        $transfer->refresh();
        $this->assertSame([StockTransferStatus::Cancelled, 'Salah pilih barang', $this->requesterAdmin->id], [$transfer->status, $transfer->cancel_reason, $transfer->cancelled_by]);

        $taken = $this->prepared($this->askFor([['product' => $paint, 'unit' => 'PCS', 'quantity' => '5']]));
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('withdraw', ['stock_transfer' => $taken->id]), ['reason' => 'Terlambat'])->assertSessionHas('error');
        $this->assertSame(StockTransferStatus::Prepared, $taken->refresh()->status);
    }

    /* ---------- Preparing: the giver pairs its own products ---------- */

    public function test_the_giver_pairs_each_line_with_its_own_product_and_may_save_again_until_it_sends(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'DUS', 'quantity' => '2']]));
        $save = fn (string $quantity) => $this->actingAs($this->giverAdmin)->put($this->giverUrl('preparation', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'DUS', 'quantity' => $quantity]]))->assertSessionHas('success');

        $save('2');

        $item = $transfer->items()->firstOrFail();
        $this->assertSame(['TA-001', 'Cat Tembok', 'DUS', '2.000', '24.000', '10000.00', 'PCS'], [$item->from_sku, $item->from_name, $item->entered_unit_code, $item->entered_quantity, $item->sent_quantity, $item->selling_price, $item->selling_price_unit_code]);
        $this->assertSame(['TB-777', '2.000'], [$item->to_sku, $item->requested_quantity]);

        $save('1');

        $this->assertSame('12.000', $item->refresh()->sent_quantity);
        $this->assertSame('100.000', $this->shelf($this->giver, $giverPaint)['quantity']);
        $this->assertSame(StockTransferStatus::Prepared, $transfer->refresh()->status);
    }

    public function test_a_line_the_giver_cannot_fill_is_kept_as_asked_and_sent_as_nothing(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $requesterWire = $this->wireIn($this->requester, 'Kawat', 'TB-W');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->prepared($this->askFor([
            ['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5'],
            ['product' => $requesterWire, 'unit' => 'MTR', 'quantity' => '50'],
        ]));

        $this->actingAs($this->giverAdmin)->put($this->giverUrl('preparation', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [
            ['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5'],
            ['quantity' => '0'],
        ]))->assertSessionHas('success');

        [$filled, $empty] = $transfer->items()->orderBy('id')->get()->all();
        $this->assertTrue($filled->isShipped());
        $this->assertFalse($empty->isShipped());
        $this->assertSame(['Kawat', '50.000', '0.000'], [$empty->to_name, $empty->requested_quantity, $empty->sent_quantity]);
        $this->assertNull($empty->from_product_id);
    }

    public function test_every_requested_line_must_be_filled_and_a_filled_line_needs_its_product(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]));
        $url = $this->giverUrl('preparation', ['stock_transfer' => $transfer->id]);
        $payload = $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->giverAdmin)->put($url, [...$payload, 'lines' => [['item_id' => $payload['lines'][0]['item_id'] + 999, 'quantity' => '1']]])->assertSessionHas('error');
        $this->actingAs($this->giverAdmin)->put($url, ['lines' => [[...$payload['lines'][0], 'product_id' => null, 'product_unit_id' => null]]])->assertSessionHas('error');

        $this->assertNull($transfer->items()->firstOrFail()->from_product_id);
    }

    public function test_a_product_with_another_base_unit_cannot_be_paired(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverWire = $this->wireIn($this->giver, 'Kawat', 'TA-W');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        $this->actingAs($this->giverAdmin)->put($this->giverUrl('preparation', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverWire, 'unit' => 'MTR', 'quantity' => '5']]))
            ->assertSessionHas('error');

        $this->assertNull($transfer->items()->firstOrFail()->from_product_id);
    }

    public function test_the_giver_adds_substitutes_and_each_save_replaces_the_earlier_ones(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $giverOther = $this->productIn($this->giver, 'Cat Besi', 'TA-002');
        $giverThird = $this->productIn($this->giver, 'Cat Kayu', 'TA-003');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]));
        $url = $this->giverUrl('preparation', ['stock_transfer' => $transfer->id]);
        $fills = [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '3']];

        $this->actingAs($this->giverAdmin)->put($url, $this->preparationPayload($transfer, $fills, [['product' => $giverOther, 'unit' => 'PCS', 'quantity' => '2']]))->assertSessionHas('success');

        $added = $transfer->items()->where('is_added', true)->get();
        $this->assertSame(['Cat Besi', 'TA-002', null, '2.000'], [$added[0]->from_name, $added[0]->from_sku, $added[0]->to_product_id, $added[0]->sent_quantity]);

        $this->actingAs($this->giverAdmin)->put($url, $this->preparationPayload($transfer, $fills, [['product' => $giverThird, 'unit' => 'PCS', 'quantity' => '4']]))->assertSessionHas('success');

        $this->assertSame(['Cat Kayu'], $transfer->items()->where('is_added', true)->pluck('from_name')->all());
        $this->assertSame(2, $transfer->items()->count());
    }

    public function test_one_product_cannot_be_used_on_two_lines(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        $this->actingAs($this->giverAdmin)->put($this->giverUrl('preparation', ['stock_transfer' => $transfer->id]), $this->preparationPayload(
            $transfer,
            [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '3']],
            [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '2']],
        ))->assertSessionHas('error');

        $this->assertSame(1, $transfer->items()->count());
    }

    public function test_the_lines_cannot_be_prepared_before_the_request_is_taken_on(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]);
        $payload = $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->giverAdmin)->put($this->giverUrl('preparation', ['stock_transfer' => $transfer->id]), $payload)->assertSessionHas('error');
        $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $payload)->assertSessionHas('error');

        $this->assertSame(StockTransferStatus::Requested, $transfer->refresh()->status);
        $this->assertSame('100.000', $this->shelf($this->giver, $giverPaint)['quantity']);
    }

    /* ---------- Sending ---------- */

    public function test_sending_takes_the_goods_off_the_giver_shelf_and_records_the_shipment(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');

        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'DUS', '2');

        $this->assertSame('76.000', $this->shelf($this->giver, $giverPaint)['quantity']);
        $this->assertSame('10.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
        $this->assertSame(StockTransferStatus::Sent, $transfer->status);
        $this->assertNull($transfer->pending_action);
        $this->assertSame($this->giverAdmin->id, $transfer->sent_by);
        $this->assertNotNull($transfer->sent_at);

        $item = $transfer->items()->firstOrFail();
        $this->assertSame(['TA-001', 'Cat Tembok', 'DUS', '2.000', '24.000'], [$item->from_sku, $item->from_name, $item->entered_unit_code, $item->entered_quantity, $item->sent_quantity]);

        $movement = $this->giver->run(fn () => StockMovement::query()->where('type', StockMovementType::TransferOut)->firstOrFail());
        $this->assertSame('-24.000', (string) $movement->quantity);
        $this->assertSame('Transfer ke Toko Tujuan', $movement->note);
        $this->assertSame($transfer->id, $movement->reference_id);
    }

    public function test_sending_more_than_the_shelf_holds_is_refused_and_the_giver_can_change_the_lines(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001', '10');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '12']]));
        $send = fn (string $quantity) => $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => $quantity]]));

        $send('12')->assertSessionHas('error');

        $this->assertSame('10.000', $this->shelf($this->giver, $giverPaint)['quantity']);
        $this->assertSame([StockTransferStatus::Prepared, null], [$transfer->refresh()->status, $transfer->pending_action]);

        $send('10')->assertSessionHas('success');

        $this->assertSame('0.000', $this->shelf($this->giver, $giverPaint)['quantity']);
        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);
    }

    public function test_goods_set_aside_for_a_customer_order_are_not_sent(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $this->reserveForReadyOrder($this->giver, $giverPaint, '30');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '71']]));
        $send = fn (string $quantity) => $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => $quantity]]));

        $send('71')->assertSessionHas('error');
        $send('70')->assertSessionHas('success');

        $this->assertSame('30.000', $this->shelf($this->giver, $giverPaint)['quantity']);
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

    public function test_a_whole_roll_sent_by_the_roll_takes_a_whole_pack(): void
    {
        $requesterWire = $this->wireIn($this->requester, 'Kawat Minta', 'TB-W');
        $giverWire = $this->wireIn($this->giver, 'Kawat', 'TA-W');
        $transfer = $this->sentTransfer(
            [['product' => $requesterWire, 'unit' => 'ROL', 'quantity' => '1']],
            [['product' => $giverWire, 'unit' => 'ROL', 'quantity' => '1']],
        );

        $this->assertSame(['300.000', 2], array_values($this->shelf($this->giver, $giverWire)));
        $this->assertSame(1, $transfer->items()->firstOrFail()->sent_packs);
    }

    public function test_metres_that_outrun_the_loose_wire_open_a_pack(): void
    {
        $requesterWire = $this->wireIn($this->requester, 'Kawat Minta', 'TB-W');
        $giverWire = $this->wireIn($this->giver, 'Kawat', 'TA-W');
        $transfer = $this->sentTransfer(
            [['product' => $requesterWire, 'unit' => 'MTR', 'quantity' => '150']],
            [['product' => $giverWire, 'unit' => 'MTR', 'quantity' => '150']],
        );

        $this->assertSame(['250.000', 2], array_values($this->shelf($this->giver, $giverWire)));
        $this->assertSame(1, $transfer->items()->firstOrFail()->sent_packs);
    }

    public function test_part_of_a_roll_cannot_be_sent_by_the_roll(): void
    {
        $requesterWire = $this->wireIn($this->requester, 'Kawat Minta', 'TB-W');
        $giverWire = $this->wireIn($this->giver, 'Kawat', 'TA-W');
        $transfer = $this->prepared($this->askFor([['product' => $requesterWire, 'unit' => 'MTR', 'quantity' => '150']]));

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverWire, 'unit' => 'ROL', 'quantity' => '1.5']]))
            ->assertSessionHas('error');

        $this->assertSame('400.000', $this->shelf($this->giver, $giverWire)['quantity']);
    }

    public function test_nothing_can_be_sent_when_every_line_is_zero(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['quantity' => '0']]))
            ->assertSessionHas('error');

        $this->assertSame(StockTransferStatus::Prepared, $transfer->refresh()->status);
    }

    public function test_only_the_lines_that_are_filled_leave_the_shelf(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $requesterWire = $this->wireIn($this->requester, 'Kawat Minta', 'TB-W');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $giverOther = $this->productIn($this->giver, 'Cat Besi', 'TA-002');

        $this->sentTransfer(
            [['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5'], ['product' => $requesterWire, 'unit' => 'MTR', 'quantity' => '50']],
            [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5'], ['quantity' => '0']],
            [['product' => $giverOther, 'unit' => 'PCS', 'quantity' => '7']],
        );

        $this->assertSame('95.000', $this->shelf($this->giver, $giverPaint)['quantity']);
        $this->assertSame('93.000', $this->shelf($this->giver, $giverOther)['quantity']);
        $this->assertSame(2, $this->giver->run(fn () => StockMovement::query()->where('type', StockMovementType::TransferOut)->count()));
    }

    public function test_sending_is_for_the_giver_with_the_send_permission(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]));
        $payload = $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]);
        $clerk = $this->userIn($this->giver, UserRole::WarehouseStaff);

        $this->actingAs($clerk)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $payload)->assertForbidden();
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('send', ['stock_transfer' => $transfer->id]), $payload);

        $this->assertSame(StockTransferStatus::Prepared, $transfer->refresh()->status);
        $this->assertSame('100.000', $this->shelf($this->giver, $giverPaint)['quantity']);
    }

    public function test_a_warehouse_clerk_of_the_giver_can_take_a_request_on_and_prepare_it(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]);
        $clerk = $this->userIn($this->giver, UserRole::WarehouseStaff);

        $this->actingAs($clerk)->post($this->giverUrl('prepare', ['stock_transfer' => $transfer->id]))->assertSessionHas('success');
        $this->actingAs($clerk)->put($this->giverUrl('preparation', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]))->assertSessionHas('success');

        $this->assertSame('5.000', $transfer->items()->firstOrFail()->sent_quantity);
    }

    /* ---------- Receiving ---------- */

    public function test_receiving_puts_the_goods_in_the_product_that_was_asked_for(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'DUS', '2');

        $this->receive($transfer, $this->receivePayload($transfer, $requesterPaint, 'DUS', '2'));

        $this->assertSame('34.000', $this->shelf($this->requester, $requesterPaint)['quantity']);

        $transfer->refresh();
        $this->assertSame(StockTransferStatus::Received, $transfer->status);
        $this->assertFalse($transfer->has_variance);
        $this->assertSame($this->requesterAdmin->id, $transfer->received_by);

        $item = $transfer->items()->firstOrFail();
        $this->assertSame(['TB-777', 'Tembok Cat 5kg', '24.000'], [$item->to_sku, $item->to_name, $item->received_quantity]);

        $movement = $this->requester->run(fn () => StockMovement::query()->where('type', StockMovementType::TransferIn)->firstOrFail());
        $this->assertSame(['24.000', 'Transfer dari Toko Asal'], [(string) $movement->quantity, $movement->note]);
    }

    public function test_a_line_that_was_asked_for_cannot_be_received_into_another_product(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $requesterOther = $this->productIn($this->requester, 'Cat Besi', 'TB-002', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'PCS', '5');

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $requesterOther, 'PCS', '5'))
            ->assertSessionHas('error');

        $this->assertSame('10.000', $this->shelf($this->requester, $requesterOther)['quantity']);
        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);
    }

    public function test_a_substitute_goes_in_the_product_the_receiver_picks(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $requesterOther = $this->productIn($this->requester, 'Besi Cat 1kg', 'TB-002', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $giverOther = $this->productIn($this->giver, 'Cat Besi', 'TA-002');
        $transfer = $this->sentTransfer(
            [['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']],
            [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']],
            [['product' => $giverOther, 'unit' => 'PCS', 'quantity' => '3']],
        );
        [$asked, $substitute] = $transfer->items()->orderBy('id')->get()->all();

        $this->receive($transfer, ['lines' => [
            $this->receiveLine($asked, $requesterPaint, 'PCS', '5'),
            $this->receiveLine($substitute, $requesterOther, 'PCS', '3'),
        ]]);

        $this->assertSame('15.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
        $this->assertSame('13.000', $this->shelf($this->requester, $requesterOther)['quantity']);
        $this->assertSame(['TB-002', 'Besi Cat 1kg', true], [$substitute->refresh()->to_sku, $substitute->to_name, $substitute->is_added]);
    }

    public function test_a_substitute_cannot_be_received_into_a_product_with_another_base_unit(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $requesterWire = $this->wireIn($this->requester, 'Kawat', 'TB-W');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $giverOther = $this->productIn($this->giver, 'Cat Besi', 'TA-002');
        $transfer = $this->sentTransfer(
            [['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']],
            [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']],
            [['product' => $giverOther, 'unit' => 'PCS', 'quantity' => '3']],
        );
        [$asked, $substitute] = $transfer->items()->orderBy('id')->get()->all();

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('receive', ['stock_transfer' => $transfer->id]), ['lines' => [
            $this->receiveLine($asked, $requesterPaint, 'PCS', '5'),
            $this->receiveLine($substitute, $requesterWire, 'MTR', '3'),
        ]])->assertSessionHas('error');

        $this->assertSame('400.000', $this->shelf($this->requester, $requesterWire)['quantity']);
        $this->assertSame('10.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);
    }

    /**
     * @return array<string, mixed>
     */
    private function newProductPayload(array $overrides = []): array
    {
        return [
            'name' => 'Cat Besi 1kg',
            'sku' => 'TB-900',
            'category' => ['id' => null, 'name' => 'Cat Baru'],
            'unit_code' => 'PCS',
            ...$overrides,
            'cost_price' => '8000',
            'selling_price' => '10000',
        ];
    }

    public function test_a_substitute_without_an_item_here_is_made_into_a_new_item_and_received(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $giverOther = $this->productIn($this->giver, 'Cat Besi', 'TA-002');
        $transfer = $this->sentTransfer(
            [['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']],
            [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']],
            [['product' => $giverOther, 'unit' => 'PCS', 'quantity' => '3']],
        );

        $response = $this->actingAs($this->requesterAdmin)->postJson($this->requesterUrl('new-product'), $this->newProductPayload())
            ->assertCreated()
            ->assertJsonPath('data.sku', 'TB-900')
            ->assertJsonPath('data.base_unit', 'PCS')
            ->assertJsonPath('data.unit_options.0.code', 'PCS');

        $newProduct = $this->requester->run(fn () => Product::query()->with(['productUnits', 'category'])->findOrFail($response->json('data.id')));
        $unit = $newProduct->productUnits->sole();

        $this->assertSame(['Cat Baru', 'PCS', 1.0, 10000.0, 8000.0], [$newProduct->category->name, $unit->unit_code, (float) $unit->conversion_factor, (float) $unit->selling_price, (float) $unit->cost_price]);
        $this->assertTrue($unit->is_default_sale && $unit->is_sellable && $newProduct->is_active);

        [$asked, $substitute] = $transfer->items()->orderBy('id')->get()->all();
        $this->receive($transfer, ['lines' => [
            $this->receiveLine($asked, $requesterPaint, 'PCS', '5'),
            $this->receiveLine($substitute, $newProduct, 'PCS', '3'),
        ]]);

        $this->assertSame('3.000', $this->shelf($this->requester, $newProduct)['quantity']);
        $this->assertSame(['TB-900', 'Cat Besi 1kg'], [$substitute->refresh()->to_sku, $substitute->to_name]);
    }

    public function test_a_new_item_from_a_transfer_is_refused_when_it_would_clash_or_cannot_be_made_here(): void
    {
        $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $post = fn (array $overrides) => $this->actingAs($this->requesterAdmin)->postJson($this->requesterUrl('new-product'), $this->newProductPayload($overrides));

        $post(['sku' => 'TB-777'])->assertUnprocessable()->assertJsonValidationErrors('sku');
        $post(['unit_code' => 'SAK'])->assertUnprocessable()->assertJsonValidationErrors('unit_code');
        $post(['category' => ['id' => null, 'name' => '']])->assertUnprocessable()->assertJsonValidationErrors('category.name');
        $post(['category' => ['id' => null, 'name' => Category::MIXED_PAINT_NAME]])->assertUnprocessable()->assertJsonValidationErrors('category.name');

        $this->assertSame(1, $this->requester->run(fn () => Product::query()->count()));
    }

    public function test_a_new_item_from_a_transfer_needs_the_permission_to_manage_items(): void
    {
        $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $clerk = $this->userIn($this->requester, UserRole::WarehouseStaff);

        $this->actingAs($clerk)->postJson($this->requesterUrl('new-product'), $this->newProductPayload())->assertForbidden();

        $this->assertSame(1, $this->requester->run(fn () => Product::query()->count()));
    }

    public function test_the_receive_form_offers_new_items_only_to_who_may_make_them(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'PCS', '5');
        $showUrl = fn (Store $store) => route('tenant.stock-transfers.show', ['tenant' => $store->code, 'stock_transfer' => $transfer->id]);
        $clerk = $this->userIn($this->requester, UserRole::WarehouseStaff);

        $this->actingAs($this->requesterAdmin)->get($showUrl($this->requester))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transfer.new_product.url', $this->requesterUrl('new-product'))
                ->where('transfer.new_product.suggested_sku', fn ($sku): bool => is_string($sku) && $sku !== '')
                ->has('transfer.new_product.categories'));
        $this->actingAs($clerk)->get($showUrl($this->requester))->assertInertia(fn (Assert $page) => $page->where('transfer.new_product', null));
        $this->actingAs($this->giverAdmin)->get($showUrl($this->giver))->assertInertia(fn (Assert $page) => $page->where('transfer.new_product', null));
    }

    public function test_a_line_that_was_not_sent_needs_no_receiving(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $requesterWire = $this->wireIn($this->requester, 'Kawat Minta', 'TB-W');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentTransfer(
            [['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5'], ['product' => $requesterWire, 'unit' => 'MTR', 'quantity' => '50']],
            [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5'], ['quantity' => '0']],
        );
        $skipped = $transfer->items()->orderBy('id')->get()->last();

        $this->receive($transfer, ['lines' => [$this->receiveLine($transfer->items()->orderBy('id')->firstOrFail(), $requesterPaint, 'PCS', '5')]]);

        $this->assertSame(StockTransferStatus::Received, $transfer->refresh()->status);
        $this->assertNull($skipped->refresh()->received_quantity);
        $this->assertSame('400.000', $this->shelf($this->requester, $requesterWire)['quantity']);
    }

    public function test_receiving_fewer_than_sent_needs_a_note_and_marks_the_variance(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint);

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $requesterPaint, 'PCS', '20'))
            ->assertSessionHas('error');

        $this->assertSame('10.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);

        $this->receive($transfer, $this->receivePayload($transfer, $requesterPaint, 'PCS', '20', 'Empat pecah di jalan'));

        $this->assertSame('30.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
        $this->assertTrue($transfer->refresh()->has_variance);
        $this->assertSame('Empat pecah di jalan', $transfer->items()->firstOrFail()->variance_note);
    }

    public function test_received_packs_follow_what_the_product_can_hold(): void
    {
        $requesterWire = $this->wireIn($this->requester, 'Kawat 100m', 'TB-W');
        $giverWire = $this->wireIn($this->giver, 'Kawat', 'TA-W');
        $transfer = $this->sentTransfer(
            [['product' => $requesterWire, 'unit' => 'ROL', 'quantity' => '2']],
            [['product' => $giverWire, 'unit' => 'ROL', 'quantity' => '2']],
        );

        $this->receive($transfer, $this->receivePayload($transfer, $requesterWire, 'MTR', '150', 'Satu rol terpotong'));

        $this->assertSame(['550.000', 4], array_values($this->shelf($this->requester, $requesterWire)));
        $this->assertSame(1, $transfer->items()->firstOrFail()->received_packs);
    }

    public function test_the_giver_cannot_receive_and_the_requester_cannot_take_a_shipment_back(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'PCS', '5');

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $giverPaint, 'PCS', '5'))
            ->assertSessionHas('error');
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => 'Salah kirim'])
            ->assertSessionHas('error');

        $this->assertSame(StockTransferStatus::Sent, $transfer->refresh()->status);
        $this->assertSame('95.000', $this->shelf($this->giver, $giverPaint)['quantity']);
        $this->assertSame('10.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
    }

    public function test_a_transfer_that_was_not_sent_cannot_be_received(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $requesterPaint, 'PCS', '5'))
            ->assertSessionHas('error');

        $this->assertSame('10.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
    }

    /* ---------- Taking a shipment back ---------- */

    public function test_cancelling_a_sent_transfer_puts_the_goods_back(): void
    {
        $requesterWire = $this->wireIn($this->requester, 'Kawat Minta', 'TB-W');
        $giverWire = $this->wireIn($this->giver, 'Kawat', 'TA-W');
        $transfer = $this->sentTransfer(
            [['product' => $requesterWire, 'unit' => 'ROL', 'quantity' => '1']],
            [['product' => $giverWire, 'unit' => 'ROL', 'quantity' => '1']],
        );

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->giverAdmin)->post($this->giverUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => 'Toko tujuan tutup'])->assertSessionHas('success');

        $this->assertSame(['400.000', 3], array_values($this->shelf($this->giver, $giverWire)));

        $transfer->refresh();
        $this->assertSame([StockTransferStatus::Cancelled, 'Toko tujuan tutup', $this->giverAdmin->id], [$transfer->status, $transfer->cancel_reason, $transfer->cancelled_by]);
    }

    public function test_a_received_transfer_can_no_longer_be_cancelled_or_received_again(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'PCS', '5');

        $this->receive($transfer, $this->receivePayload($transfer, $requesterPaint, 'PCS', '5'));
        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('receive', ['stock_transfer' => $transfer->id]), $this->receivePayload($transfer, $requesterPaint, 'PCS', '5'))->assertSessionHas('error');
        $this->actingAs($this->giverAdmin)->post($this->giverUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => 'Salah kirim'])->assertSessionHas('error');

        $this->assertSame('15.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
        $this->assertSame('95.000', $this->shelf($this->giver, $giverPaint)['quantity']);
    }

    /* ---------- Steps that stopped halfway ---------- */

    public function test_a_send_that_stopped_after_the_stock_moved_is_finished_without_taking_the_goods_twice(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'PCS', '5');

        // As if closing the central document had failed after the store's stock was written.
        $transfer->forceFill(['status' => StockTransferStatus::Prepared, 'pending_action' => StockTransferStep::Send, 'sent_at' => null])->save();

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('resume', ['stock_transfer' => $transfer->id]))->assertSessionHas('success');

        $this->assertSame('95.000', $this->shelf($this->giver, $giverPaint)['quantity']);
        $this->assertSame(1, $this->giver->run(fn () => StockMovement::query()->where('type', StockMovementType::TransferOut)->count()));

        $transfer->refresh();
        $this->assertSame(StockTransferStatus::Sent, $transfer->status);
        $this->assertNull($transfer->pending_action);
    }

    public function test_a_send_that_can_no_longer_be_covered_is_let_go_so_the_giver_can_change_it(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]));
        $this->actingAs($this->giverAdmin)->put($this->giverUrl('preparation', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        // The goods were sold between the claim and the shelf write.
        $this->giver->run(fn () => Stock::query()->where('product_id', $giverPaint->id)->update(['quantity' => '2']));
        $transfer->forceFill(['pending_action' => StockTransferStep::Send, 'sent_by' => $this->giverAdmin->id])->save();

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('resume', ['stock_transfer' => $transfer->id]))->assertSessionHas('error');

        $transfer->refresh();
        $this->assertSame([StockTransferStatus::Prepared, null], [$transfer->status, $transfer->pending_action]);
        $this->assertSame('2.000', $this->shelf($this->giver, $giverPaint)['quantity']);
    }

    public function test_a_receive_that_stopped_after_the_stock_moved_is_finished_with_what_was_picked(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'PCS', '5');

        $this->receive($transfer, $this->receivePayload($transfer, $requesterPaint, 'PCS', '5'));

        $transfer->forceFill(['status' => StockTransferStatus::Sent, 'pending_action' => StockTransferStep::Receive, 'received_at' => null, 'received_by' => null])->save();

        $this->actingAs($this->requesterAdmin)->post($this->requesterUrl('resume', ['stock_transfer' => $transfer->id]))->assertSessionHas('success');

        $this->assertSame('15.000', $this->shelf($this->requester, $requesterPaint)['quantity']);
        $this->assertSame(StockTransferStatus::Received, $transfer->refresh()->status);
    }

    public function test_a_step_that_is_running_blocks_a_different_one(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'PCS', '5');
        $transfer->forceFill(['pending_action' => StockTransferStep::Receive])->save();

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('cancel', ['stock_transfer' => $transfer->id]), ['reason' => 'Salah kirim'])->assertSessionHas('error');

        $this->assertSame('95.000', $this->shelf($this->giver, $giverPaint)['quantity']);
    }

    public function test_a_transfer_with_nothing_stopped_has_nothing_to_continue(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $transfer = $this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('resume', ['stock_transfer' => $transfer->id]))->assertSessionHas('error');
    }

    /* ---------- Lists, detail and paper ---------- */

    public function test_each_store_sees_the_request_on_its_own_tab_and_what_waits_for_it(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->giverAdmin)->get($this->giverUrl('index', ['tab' => 'incoming']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tenant/StockTransfers/Index')
                ->where('tab', 'incoming')
                ->where('waiting_counts.asked_of_us', 1)
                ->where('waiting_counts.asked_by_us', 0)
                ->where('transfers.data.0.number', $transfer->number)
                ->where('transfers.data.0.to_store_name', 'Toko Tujuan')
                ->where('menu_badges.stock_transfers', 1));

        $this->actingAs($this->requesterAdmin)->get($this->requesterUrl('index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('tab', 'mine')
                ->where('waiting_counts.asked_of_us', 0)
                ->where('waiting_counts.asked_by_us', 0)
                ->where('transfers.data.0.from_store_name', 'Toko Asal')
                ->where('transfers.data.0.status', 'requested')
                ->where('menu_badges.stock_transfers', 0));

        $this->actingAs($this->giverAdmin)->get($this->giverUrl('index'))->assertInertia(fn (Assert $page) => $page->where('tab', 'mine')->where('transfers.total', 0));

        $this->prepared($transfer);
        $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        $this->actingAs($this->requesterAdmin)->get($this->requesterUrl('index'))
            ->assertInertia(fn (Assert $page) => $page->where('waiting_counts.asked_by_us', 1)->where('transfers.data.0.status', 'sent')->where('menu_badges.stock_transfers', 1));
        $this->actingAs($this->giverAdmin)->get($this->giverUrl('index', ['tab' => 'incoming']))
            ->assertInertia(fn (Assert $page) => $page->where('waiting_counts.asked_of_us', 0)->where('menu_badges.stock_transfers', 0));
    }

    public function test_the_detail_offers_to_each_store_only_what_it_may_do_at_each_step(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->assertDetailOffers($transfer, $this->giverAdmin, $this->giver, ['can_prepare', 'can_reject']);
        $this->assertDetailOffers($transfer, $this->requesterAdmin, $this->requester, ['can_withdraw']);

        $this->prepared($transfer);

        $this->assertDetailOffers($transfer, $this->giverAdmin, $this->giver, ['can_edit_preparation', 'can_send', 'can_reject']);
        $this->assertDetailOffers($transfer, $this->requesterAdmin, $this->requester, []);

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        $this->assertDetailOffers($transfer, $this->giverAdmin, $this->giver, ['can_cancel']);
        $this->assertDetailOffers($transfer, $this->requesterAdmin, $this->requester, ['can_receive']);
    }

    /**
     * The detail page of a transfer offers exactly the given actions to this user, and none of the others.
     *
     * @param  list<string>  $offered
     */
    private function assertDetailOffers(StockTransfer $transfer, User $user, Store $store, array $offered): void
    {
        $actions = ['can_prepare', 'can_edit_preparation', 'can_send', 'can_reject', 'can_withdraw', 'can_receive', 'can_cancel'];

        $this->actingAs($user)->get(route('tenant.stock-transfers.show', ['tenant' => $store->code, 'stock_transfer' => $transfer->id]))
            ->assertOk()
            ->assertInertia(function (Assert $page) use ($actions, $offered): void {
                foreach ($actions as $action) {
                    $page->where("transfer.{$action}", in_array($action, $offered, true));
                }
            });
    }

    public function test_the_detail_hands_over_the_products_each_form_starts_from(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->prepared($this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]));
        $showUrl = fn (Store $store) => route('tenant.stock-transfers.show', ['tenant' => $store->code, 'stock_transfer' => $transfer->id]);

        $this->actingAs($this->giverAdmin)->get($showUrl($this->giver))->assertInertia(fn (Assert $page) => $page->where('transfer.chosen_products', []));

        $this->actingAs($this->giverAdmin)->put($this->giverUrl('preparation', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        $this->actingAs($this->giverAdmin)->get($showUrl($this->giver))
            ->assertInertia(fn (Assert $page) => $page->where("transfer.chosen_products.{$giverPaint->id}.name", 'Cat Tembok')->where("transfer.chosen_products.{$giverPaint->id}.stock", fn ($stock): bool => (float) $stock === 100.0));

        $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        $this->actingAs($this->requesterAdmin)->get($showUrl($this->requester))
            ->assertInertia(fn (Assert $page) => $page->where("transfer.chosen_products.{$requesterPaint->id}.name", 'Tembok Cat 5kg')->where("transfer.chosen_products.{$requesterPaint->id}.sku", 'TB-777')->where('transfer.items.0.to_product_id', $requesterPaint->id));
    }

    public function test_the_detail_names_who_did_each_step(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'PCS', '5');
        $this->receive($transfer, $this->receivePayload($transfer, $requesterPaint, 'PCS', '5'));

        $this->actingAs($this->giverAdmin)->get(route('tenant.stock-transfers.show', ['tenant' => $this->giver->code, 'stock_transfer' => $transfer->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('transfer.requested_by_name', $this->requesterAdmin->name)
                ->where('transfer.prepared_by_name', $this->giverAdmin->name)
                ->where('transfer.sent_by_name', $this->giverAdmin->name)
                ->where('transfer.received_by_name', $this->requesterAdmin->name)
                ->where('transfer.cancelled_by_name', null)
                ->where('transfer.rejected_by_name', null));
    }

    public function test_the_request_sheet_is_open_from_the_start_and_the_delivery_sheet_once_goods_have_left(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->actingAs($this->requesterAdmin)->get($this->requesterUrl('sheet', ['stock_transfer' => $transfer->id, 'kind' => 'request']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Tenant/Print/StockTransfer')->where('kind', 'request')->where('transfer.number', $transfer->number)->where('transfer.items.0.to_name', 'Tembok Cat 5kg'));
        $this->actingAs($this->giverAdmin)->get($this->giverUrl('sheet', ['stock_transfer' => $transfer->id, 'kind' => 'request']))->assertOk();
        $this->actingAs($this->giverAdmin)->get($this->giverUrl('sheet', ['stock_transfer' => $transfer->id, 'kind' => 'delivery']))->assertNotFound();

        $this->prepared($transfer);
        $this->actingAs($this->giverAdmin)->post($this->giverUrl('send', ['stock_transfer' => $transfer->id]), $this->preparationPayload($transfer, [['product' => $giverPaint, 'unit' => 'PCS', 'quantity' => '5']]));

        $this->actingAs($this->giverAdmin)->get($this->giverUrl('sheet', ['stock_transfer' => $transfer->id, 'kind' => 'delivery']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tenant/Print/StockTransfer')
                ->where('kind', 'delivery')
                ->where('transfer.items.0.from_name', 'Cat Tembok')
                ->where('transfer.to_store_name', 'Toko Tujuan')
                ->where('transfer.sent_at', fn ($sentAt): bool => $sentAt !== null));
        $this->actingAs($this->requesterAdmin)->get($this->requesterUrl('sheet', ['stock_transfer' => $transfer->id, 'kind' => 'delivery']))->assertOk();
    }

    public function test_the_permissions_decide_who_may_open_ask_and_prepare(): void
    {
        $cashier = $this->userIn($this->giver, UserRole::Cashier);
        $clerk = $this->userIn($this->requester, UserRole::WarehouseStaff);

        $this->actingAs($cashier)->get($this->giverUrl('index'))->assertForbidden();
        $this->actingAs($clerk)->get($this->requesterUrl('create'))->assertOk();
        $this->actingAs($clerk)->get($this->requesterUrl('index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('tab', 'mine')->where('can_request', true));
    }

    public function test_the_product_picker_offers_the_units_to_count_in(): void
    {
        $this->productIn($this->giver, 'Cat Tembok', 'TA-001');

        $this->actingAs($this->giverAdmin)->getJson(route('tenant.products.search', ['tenant' => $this->giver->code, 'q' => 'Tembok']))
            ->assertOk()
            ->assertJsonPath('data.0.unit_options.0.code', 'PCS')
            ->assertJsonPath('data.0.unit_options.1.code', 'DUS');
    }

    public function test_the_stock_history_of_both_stores_names_the_transfer_document(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777', '10');
        $giverPaint = $this->productIn($this->giver, 'Cat Tembok', 'TA-001');
        $transfer = $this->sentPaint($requesterPaint, $giverPaint, 'PCS', '5');
        $this->receive($transfer, $this->receivePayload($transfer, $requesterPaint, 'PCS', '5'));

        $this->actingAs($this->giverAdmin)->get(route('tenant.stock-history.index', ['tenant' => $this->giver->code, 'product' => $giverPaint->id]))
            ->assertInertia(fn (Assert $page) => $page->where('movements.data.0.document_number', $transfer->number)->where('movements.data.0.type_label', 'Transfer keluar'));

        $this->actingAs($this->requesterAdmin)->get(route('tenant.stock-history.index', ['tenant' => $this->requester->code, 'product' => $requesterPaint->id]))
            ->assertInertia(fn (Assert $page) => $page->where('movements.data.0.document_number', $transfer->number)->where('movements.data.0.type_label', 'Transfer masuk'));
    }

    public function test_the_picker_of_goods_to_send_puts_what_is_out_of_stock_last_and_gives_the_stock(): void
    {
        $this->productIn($this->giver, 'Semen A', 'TA-A', '0');
        $this->productIn($this->giver, 'Semen B', 'TA-B', '30');
        $this->productIn($this->giver, 'Semen C', 'TA-C', '5');
        $search = fn (array $query) => $this->actingAs($this->giverAdmin)->getJson(route('tenant.products.search', ['tenant' => $this->giver->code, 'q' => 'Semen', ...$query]))->assertOk();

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
        $this->wireIn($this->giver, 'Kawat Bendrat', 'TA-W');

        $this->actingAs($this->giverAdmin)->getJson(route('tenant.products.search', ['tenant' => $this->giver->code, 'q' => 'Kawat', 'with_stock' => 1]))
            ->assertOk()
            ->assertJsonPath('data.0.intact_packs', 3)
            ->assertJsonPath('data.0.unit_options.1.is_sealed_pack', true);
    }

    public function test_the_service_takes_the_transfer_of_the_store_that_acts_only(): void
    {
        $requesterPaint = $this->productIn($this->requester, 'Tembok Cat 5kg', 'TB-777');
        $transfer = $this->askFor([['product' => $requesterPaint, 'unit' => 'PCS', 'quantity' => '5']]);

        $this->expectExceptionMessage('Transfer ini bukan milik toko ini.');

        $this->giver->run(fn () => app(StockTransferService::class)->receive($this->giverAdmin, $this->giver, $transfer, []));
    }
}
