<?php

namespace Tests\Feature\Tenancy;

use App\Enums\PaymentMethod;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Exceptions\SaleException;
use App\Models\CashShift;
use App\Models\ProductUnit;
use App\Models\Register;
use App\Models\Sale;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CheckoutService;
use App\Services\SaleService;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class CashierSaleTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_cashier_sale';

    private Store $store;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_cashier_sale', 'receipt_prefix' => 'TCS']);
        $this->cashier = $this->storeUser();
        $this->openShiftFor($this->cashier);
    }

    private function url(string $route, array $parameters = []): string
    {
        return route("tenant.cashier.{$route}", ['tenant' => $this->store->code, ...$parameters]);
    }

    /**
     * @param  list<array{0: ProductUnit, 1: string|int|float}>  $lines
     * @param  list<array{0: string, 1: string|int|float}>  $payments
     * @param  array<string, mixed>  $extra
     */
    private function sell(array $lines, array $payments, array $extra = [], ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->cashier)->post($this->url('sales.store'), [
            'client_uuid' => (string) Str::uuid(),
            'items' => array_map(fn (array $line): array => ['product_unit_id' => $line[0]->id, 'quantity' => $line[1]], $lines),
            'payments' => array_map(fn (array $payment): array => ['method' => $payment[0], 'amount' => $payment[1]], $payments),
            ...$extra,
        ]);
    }

    private function salesCount(): int
    {
        return $this->store->run(fn () => Sale::query()->count());
    }

    public function test_a_sale_without_a_customer_name_is_made_out_to_umum(): void
    {
        $piece = $this->unitOf($this->sellableProduct('Kuas', '100'), 'PCS');

        $this->sell([[$piece, 1]], [['cash', 10000]])->assertRedirect($this->url('index'));
        $this->sell([[$piece, 2]], [['cash', 20000]], ['customer_name' => '   '])->assertRedirect($this->url('index'));

        $names = $this->store->run(fn (): array => Sale::query()->orderBy('id')->pluck('customer_name')->all());

        $this->assertSame(['Umum', 'Umum'], $names);
    }

    public function test_a_sale_stores_the_receipt_its_lines_its_payments_and_takes_the_stock(): void
    {
        $brush = $this->sellableProduct('Kuas', '100');
        $piece = $this->unitOf($brush, 'PCS');
        $dozen = $this->unitOf($brush, 'DUS');

        $this->sell([[$piece, 2], [$dozen, 1]], [['cash', 200000]], ['customer_name' => ' Pak Budi '])
            ->assertRedirect($this->url('index'))
            ->assertSessionHas('last_sale', fn (array $receipt): bool => $receipt['total'] === '130000.00' && $receipt['change_amount'] === '70000.00');

        $this->store->run(function () use ($brush, $piece, $dozen): void {
            $sale = Sale::query()->with(['items', 'payments'])->sole();

            $this->assertSame(['INV/TCS/K1/'.now()->format('ym').'/0001', '130000.00', '130000.00', '200000.00', '70000.00', SaleStatus::Completed, 'Pak Budi'], [
                $sale->number, $sale->subtotal, $sale->total, $sale->paid_total, $sale->change_amount, $sale->status, $sale->customer_name,
            ]);
            $this->assertSame([$this->cashier->id, $this->cashier->name, $this->register()->id, $this->mainWarehouse()->id], [$sale->cashier_id, $sale->cashier_name, $sale->register_id, $sale->warehouse_id]);

            $lines = $sale->items->keyBy('product_unit_id');
            $this->assertSame(['Kuas', 'PCS', '2.000', '1.000', '2.000', '10000.00', '12000.00', '20000.00'], [
                $lines[$piece->id]->product_name, $lines[$piece->id]->unit_name, $lines[$piece->id]->quantity, $lines[$piece->id]->conversion_snapshot,
                $lines[$piece->id]->base_quantity, $lines[$piece->id]->unit_price, $lines[$piece->id]->cost_total, $lines[$piece->id]->subtotal,
            ]);
            $this->assertSame(['DUS', '12.000', '12.000', '110000.00', '70000.00', '110000.00'], [
                $lines[$dozen->id]->unit_name, $lines[$dozen->id]->conversion_snapshot, $lines[$dozen->id]->base_quantity,
                $lines[$dozen->id]->unit_price, $lines[$dozen->id]->cost_total, $lines[$dozen->id]->subtotal,
            ]);

            $this->assertSame([PaymentMethod::Cash], $sale->payments->pluck('method')->all());
            $this->assertSame('86.000', (string) Stock::query()->where('product_id', $brush->id)->value('quantity'));

            $movement = StockMovement::query()->where('type', StockMovementType::Sale)->orderBy('id')->get();
            $this->assertSame(['-2.000', '-12.000'], $movement->pluck('quantity')->all());
            $this->assertSame(['98.000', '86.000'], $movement->pluck('balance_after')->all());
            $this->assertSame(['sale', $sale->id, $this->cashier->id], [$movement[0]->reference_type, $movement[0]->reference_id, $movement[0]->user_id]);
        });
    }

    public function test_prices_come_from_the_database_not_from_the_screen(): void
    {
        $brush = $this->sellableProduct();

        $this->actingAs($this->cashier)->post($this->url('sales.store'), [
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $this->unitOf($brush, 'PCS')->id, 'quantity' => 1, 'unit_price' => 1, 'subtotal' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 10000]],
        ])->assertSessionHasNoErrors();

        $this->assertSame('10000.00', $this->store->run(fn () => Sale::query()->sole()->total));
    }

    public function test_receipt_numbers_run_on_per_register(): void
    {
        $unit = $this->unitOf($this->sellableProduct(), 'PCS');

        $this->sell([[$unit, 1]], [['cash', 10000]]);
        $this->sell([[$unit, 2]], [['cash', 20000]]);

        $this->assertSame(
            ['INV/TCS/K1/'.now()->format('ym').'/0001', 'INV/TCS/K1/'.now()->format('ym').'/0002'],
            $this->store->run(fn () => Sale::query()->orderBy('id')->pluck('number')->all()),
        );
    }

    public function test_a_sale_can_be_paid_with_several_methods(): void
    {
        $unit = $this->unitOf($this->sellableProduct(), 'PCS');

        $this->sell([[$unit, 13]], [['cash', 50000], ['qris', 80000, 'QR-1']]);

        $this->store->run(function (): void {
            $sale = Sale::query()->with('payments')->sole();
            $this->assertSame(['130000.00', '130000.00', '0.00'], [$sale->total, $sale->paid_total, $sale->change_amount]);
            $this->assertSame(['cash', 'qris'], $sale->payments->map(fn ($payment) => $payment->method->value)->all());
        });
    }

    public function test_a_decimal_quantity_is_sold_and_taken_from_the_stock(): void
    {
        $brush = $this->sellableProduct('Paku', '10');

        $this->sell([[$this->unitOf($brush, 'PCS'), '1.5']], [['cash', 15000]])->assertSessionHasNoErrors();

        $this->assertSame('8.500', $this->stockInPieces($brush));
        $this->assertSame('15000.00', $this->store->run(fn () => Sale::query()->sole()->total));
    }

    public function test_the_payment_must_cover_the_total(): void
    {
        $unit = $this->unitOf($this->sellableProduct(), 'PCS');

        $this->sell([[$unit, 2]], [['cash', 19999]])->assertSessionHas('error', 'Pembayaran kurang dari total belanja Rp 20.000. Harga di layar mungkin sudah berubah: cari ulang barangnya, lalu coba lagi.');
        $this->assertSame(0, $this->salesCount());
    }

    public function test_change_can_only_come_from_cash(): void
    {
        $brush = $this->sellableProduct();
        $unit = $this->unitOf($brush, 'PCS');

        $this->sell([[$unit, 1]], [['qris', 15000]])->assertSessionHas('error', 'Kembalian hanya bisa diberikan dari pembayaran tunai.');
        $this->sell([[$unit, 1]], [['cash', 1000], ['qris', 12000]])->assertSessionHas('error');
        $this->assertSame(0, $this->salesCount());
        $this->assertSame('100.000', $this->stockInPieces($brush));

        $this->sell([[$unit, 1]], [['cash', 5000], ['qris', 5000]])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $this->assertSame(1, $this->salesCount());
    }

    public function test_a_sale_is_refused_when_the_warehouse_does_not_have_enough(): void
    {
        $brush = $this->sellableProduct('Kuas', '5');
        $piece = $this->unitOf($brush, 'PCS');

        $this->sell([[$piece, 6]], [['cash', 60000]])->assertSessionHas('error', 'Stok Kuas tidak cukup, tersisa 5 PCS.');
        $this->assertSame(0, $this->salesCount());
        $this->assertSame('5.000', $this->stockInPieces($brush));

        $this->sell([[$piece, 5]], [['cash', 50000]])->assertSessionMissing('error');
        $this->assertSame('0.000', $this->stockInPieces($brush));
    }

    public function test_lines_of_one_product_in_different_units_count_together_against_the_stock(): void
    {
        $brush = $this->sellableProduct('Kuas', '20');

        $this->sell([[$this->unitOf($brush, 'DUS'), 1], [$this->unitOf($brush, 'PCS'), 9]], [['cash', 300000]])
            ->assertSessionHas('error', 'Stok Kuas tidak cukup, tersisa 20 PCS.');

        $this->assertSame(0, $this->salesCount());
        $this->assertSame('20.000', $this->stockInPieces($brush));
    }

    public function test_a_failed_sale_changes_nothing_even_when_a_later_line_is_refused(): void
    {
        $enough = $this->sellableProduct('Kuas', '50');
        $short = $this->sellableProduct('Cat', '1');

        $this->sell([[$this->unitOf($enough, 'PCS'), 5], [$this->unitOf($short, 'PCS'), 2]], [['cash', 100000]])->assertSessionHas('error');

        $this->assertSame(0, $this->salesCount());
        $this->assertSame(0, $this->store->run(fn () => StockMovement::query()->count()));
        $this->assertSame('50.000', $this->stockInPieces($enough));
    }

    public function test_an_inactive_item_or_a_unit_not_for_sale_is_refused(): void
    {
        $inactive = $this->sellableProduct('Lama', '10', ['is_active' => false]);
        $this->sell([[$this->unitOf($inactive, 'PCS'), 1]], [['cash', 10000]])->assertSessionHas('error', 'Lama sudah tidak aktif atau dihapus. Hapus dari keranjang.');

        $brush = $this->sellableProduct('Kuas', '10');
        $dozen = $this->unitOf($brush, 'DUS');
        $this->store->run(fn () => $dozen->update(['is_sellable' => false]));
        $this->sell([[$dozen, 1]], [['cash', 110000]])->assertSessionHas('error', 'Kuas tidak bisa dijual dengan satuan itu. Pilih satuan lain.');

        $this->assertSame(0, $this->salesCount());
    }

    public function test_a_unit_whose_conversion_is_not_confirmed_cannot_be_sold(): void
    {
        $brush = $this->sellableProduct('Kuas', '100');
        $dozen = $this->unitOf($brush, 'DUS');
        $this->store->run(fn () => $dozen->update(['is_conversion_confirmed' => false]));

        $this->sell([[$dozen, 1]], [['cash', 110000]])
            ->assertSessionHas('error', 'Satuan DUS untuk Kuas tidak valid (isinya belum dikonfirmasi), jadi belum bisa dijual. Minta admin memperbaikinya di data barang.');

        $this->assertSame(0, $this->salesCount());
        $this->assertSame('100.000', $this->stockInPieces($brush));
    }

    public function test_selling_needs_an_open_shift_of_your_own(): void
    {
        $unit = $this->unitOf($this->sellableProduct(), 'PCS');

        $this->sell([[$unit, 1]], [['cash', 10000]], as: $this->storeUser())->assertSessionHas('error', 'Buka shift dulu sebelum berjualan. Bila shift Anda sudah dihitung, tunggu keputusan Admin.');

        $this->assertSame(0, $this->salesCount());
    }

    public function test_sending_the_same_receipt_twice_sells_once(): void
    {
        $brush = $this->sellableProduct();
        $payload = [
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $this->unitOf($brush, 'PCS')->id, 'quantity' => 3]],
            'payments' => [['method' => 'cash', 'amount' => 30000]],
        ];

        $this->actingAs($this->cashier)->post($this->url('sales.store'), $payload)->assertSessionHas('last_sale');
        $this->actingAs($this->cashier)->post($this->url('sales.store'), $payload)->assertSessionHas('last_sale');

        $this->assertSame(1, $this->salesCount());
        $this->assertSame('97.000', $this->stockInPieces($brush));
        $this->assertSame(1, $this->store->run(fn () => StockMovement::query()->where('type', StockMovementType::Sale)->count()));
    }

    public function test_the_same_cart_rung_up_again_within_ten_seconds_is_asked_about_and_sold_only_when_confirmed(): void
    {
        $this->freezeTime();
        $piece = $this->unitOf($this->sellableProduct(), 'PCS');

        $this->sell([[$piece, 3]], [['cash', 30000]])->assertSessionHas('last_sale');

        $repeated = $this->sell([[$piece, 3]], [['cash', 30000]])->assertSessionHasErrors('repeated_sale')->assertSessionMissing('last_sale');
        $this->assertSame(
            'Nota INV/TCS/K1/'.now()->format('ym').'/0001 dengan isi yang sama baru dibuat 0 detik lalu. Kalau itu nota yang sama, jangan dibuat lagi: cek Riwayat Nota. Buat lagi hanya kalau pelanggan memang membeli dua kali.',
            $repeated->baseResponse->getSession()->get('errors')->first('repeated_sale'),
        );
        $this->assertSame(1, $this->salesCount());

        $this->sell([[$piece, 3]], [['cash', 30000]], ['is_repeat_confirmed' => true])->assertSessionHas('last_sale');
        $this->assertSame(2, $this->salesCount());
    }

    public function test_another_cart_or_the_same_cart_after_ten_seconds_is_not_asked_about(): void
    {
        $this->freezeTime();
        $piece = $this->unitOf($this->sellableProduct(), 'PCS');
        $paintPiece = $this->unitOf($this->sellableProduct('Cat', '100'), 'PCS');

        $this->sell([[$piece, 3]], [['cash', 30000]])->assertSessionHas('last_sale');
        $this->sell([[$paintPiece, 3]], [['cash', 30000]])->assertSessionHas('last_sale');
        $this->sell([[$piece, 2]], [['cash', 20000]])->assertSessionHas('last_sale');

        $this->travel(CheckoutService::REPEAT_WINDOW_SECONDS + 1)->seconds();
        $this->sell([[$piece, 3]], [['cash', 30000]])->assertSessionHas('last_sale');

        $this->assertSame(4, $this->salesCount());
    }

    public function test_the_till_tells_a_reloaded_screen_about_a_receipt_made_in_the_last_minutes(): void
    {
        $this->freezeTime();
        $piece = $this->unitOf($this->sellableProduct(), 'PCS');
        $screen = fn (): TestResponse => $this->actingAs($this->cashier)->get($this->url('index'));

        $screen()->assertInertia(fn (Assert $page) => $page->where('recent_sale', null));

        $this->sell([[$piece, 3]], [['cash', 30000]])->assertSessionHas('last_sale');
        $this->app['session']->forget('last_sale');

        $screen()->assertInertia(fn (Assert $page) => $page
            ->where('recent_sale.number', 'INV/TCS/K1/'.now()->format('ym').'/0001')
            ->where('recent_sale.total', '30000.00')
            ->where('recent_sale.sold_at', now()->toIso8601String()));

        $this->travel(6)->minutes();
        $screen()->assertInertia(fn (Assert $page) => $page->where('recent_sale', null));
    }

    public function test_sending_the_same_receipt_again_after_the_shift_closed_still_returns_the_first_receipt(): void
    {
        $brush = $this->sellableProduct();
        $payload = [
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $this->unitOf($brush, 'PCS')->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 10000]],
        ];
        $this->actingAs($this->cashier)->post($this->url('sales.store'), $payload)->assertSessionHas('last_sale');
        $shift = $this->store->run(fn () => CashShift::query()->where('cashier_id', $this->cashier->id)->firstOrFail());
        $this->actingAs($this->cashier)->post($this->url('shifts.close', ['shift' => $shift->id]), ['counted_cash' => '0', 'drawer_left_cash' => '0', 'closing_note' => 'Uji'])->assertSessionHas('success');

        $this->store->run(function () use ($shift, $payload): void {
            $service = app(SaleService::class);
            $first = Sale::query()->sole();

            $this->assertSame($first->id, $service->create($shift, $this->cashier, $payload)->id);
            $this->assertSame(1, Sale::query()->count());
        });
    }

    public function test_a_receipt_code_that_belongs_to_another_cashiers_sale_is_refused_not_returned(): void
    {
        $brush = $this->sellableProduct();
        $payload = [
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $this->unitOf($brush, 'PCS')->id, 'quantity' => 1]],
            'payments' => [['method' => 'cash', 'amount' => 10000]],
        ];
        $this->actingAs($this->cashier)->post($this->url('sales.store'), $payload)->assertSessionHas('last_sale');
        $otherCashier = $this->storeUser();
        $this->store->run(fn () => Register::factory()->create(['code' => 'K2', 'name' => 'Kasir 2', 'warehouse_id' => $this->mainWarehouse()->id]));
        $this->openShiftFor($otherCashier, $this->store->run(fn () => Register::query()->where('code', 'K2')->firstOrFail()));

        $this->actingAs($otherCashier)->post($this->url('sales.store'), $payload)
            ->assertSessionMissing('last_sale')
            ->assertSessionHas('error', 'Kode transaksi ini sudah dipakai transaksi lain. Muat ulang halaman lalu coba lagi.');

        $this->assertSame(1, $this->salesCount());
    }

    public function test_a_cart_line_whose_product_unit_vanished_is_refused_with_a_reload_hint(): void
    {
        $brush = $this->sellableProduct();
        $unit = $this->unitOf($brush, 'PCS');

        $this->store->run(function () use ($unit): void {
            $shift = CashShift::query()->where('cashier_id', $this->cashier->id)->firstOrFail();
            $saleInput = [
                'client_uuid' => (string) Str::uuid(),
                'items' => [['product_unit_id' => $unit->id + 9999, 'quantity' => 1]],
                'payments' => [['method' => 'cash', 'amount' => 10000]],
            ];

            $this->expectException(SaleException::class);
            $this->expectExceptionMessage('Ada barang di keranjang yang tidak ditemukan lagi.');

            app(SaleService::class)->create($shift, $this->cashier, $saleInput);
        });
    }

    public function test_a_product_without_a_stock_row_is_refused_as_out_of_stock(): void
    {
        $brush = $this->sellableProduct('Kuas', '1');
        $this->store->run(fn () => Stock::query()->where('product_id', $brush->id)->delete());

        $this->sell([[$this->unitOf($brush, 'PCS'), 1]], [['cash', 10000]])->assertSessionHas('error', 'Stok Kuas tidak cukup, tersisa 0 PCS.');

        $this->assertSame(0, $this->salesCount());
    }

    public function test_the_sale_input_is_validated(): void
    {
        $unit = $this->unitOf($this->sellableProduct(), 'PCS');
        $valid = ['client_uuid' => (string) Str::uuid(), 'items' => [['product_unit_id' => $unit->id, 'quantity' => 1]], 'payments' => [['method' => 'cash', 'amount' => 10000]]];
        $post = fn (array $overrides) => $this->actingAs($this->cashier)->post($this->url('sales.store'), [...$valid, ...$overrides]);

        $post(['client_uuid' => 'not-a-uuid'])->assertSessionHasErrors('client_uuid');
        $post(['items' => []])->assertSessionHasErrors(['items' => 'Keranjang masih kosong.']);
        $post(['items' => [['product_unit_id' => 9999, 'quantity' => 1]]])->assertSessionHasErrors('items.0.product_unit_id');
        $post(['items' => [['product_unit_id' => $unit->id, 'quantity' => 0]]])->assertSessionHasErrors('items.0.quantity');
        $post(['items' => [['product_unit_id' => $unit->id, 'quantity' => 1.2345]]])->assertSessionHasErrors('items.0.quantity');
        $post(['payments' => []])->assertSessionHasErrors('payments');
        $post(['payments' => [['method' => 'return_credit', 'amount' => 10000]]])->assertSessionHasErrors('payments.0.method');
        $post(['payments' => [['method' => 'cash', 'amount' => 0]]])->assertSessionHasErrors('payments.0.amount');
        $post(['payments' => [['method' => 'cash', 'amount' => 10.555]]])->assertSessionHasErrors('payments.0.amount');

        $this->assertSame(0, $this->salesCount());
    }

    public function test_a_store_admin_can_sell_from_their_own_shift(): void
    {
        $admin = $this->storeUser(UserRole::StoreAdmin);
        $this->store->run(fn () => Register::factory()->create(['code' => 'K2', 'name' => 'Kasir 2', 'warehouse_id' => $this->mainWarehouse()->id]));
        $this->openShiftFor($admin, $this->store->run(fn () => Register::query()->where('code', 'K2')->firstOrFail()));
        $unit = $this->unitOf($this->sellableProduct(), 'PCS');

        $this->sell([[$unit, 1]], [['cash', 10000]], as: $admin)->assertSessionHasNoErrors();

        $this->assertSame('INV/TCS/K2/'.now()->format('ym').'/0001', $this->store->run(fn () => Sale::query()->sole()->number));
    }

    public function test_the_shift_summary_counts_sales_by_method_and_expected_cash_and_the_cashier_sees_only_the_count(): void
    {
        $unit = $this->unitOf($this->sellableProduct(), 'PCS');
        $this->sell([[$unit, 13]], [['cash', 200000]]);
        $this->sell([[$unit, 5]], [['qris', 50000]]);

        $shift = $this->store->run(fn () => CashShift::query()->sole());
        $summary = $this->store->run(fn (): array => app(ShiftService::class)->summarize($shift));
        $this->assertSame(
            [2, '180000.00', '130000.00', '50000.00', '0.00', '130000.00'],
            [$summary['sale_count'], $summary['total_sales'], $summary['payments']['cash'], $summary['payments']['qris'], $summary['payments']['transfer'], $summary['expected_cash']],
        );

        $this->actingAs($this->cashier)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->where('summary.sale_count', 2)
            ->missing('summary.total_sales')
            ->missing('summary.payments')
            ->missing('summary.expected_cash'));
    }

    public function test_closing_a_shift_after_sales_compares_the_cash_with_what_the_receipts_say(): void
    {
        $unit = $this->unitOf($this->sellableProduct(), 'PCS');
        $this->sell([[$unit, 13]], [['cash', 200000]]);
        $shift = $this->store->run(fn () => CashShift::query()->sole());

        $this->actingAs($this->cashier)->post($this->url('shifts.close', ['shift' => $shift->id]), ['counted_cash' => '130000', 'drawer_left_cash' => '0'])
            ->assertSessionHas('closed_shift', ['counted_cash' => '130000.00', 'deposit_amount' => '130000.00', 'drawer_left_cash' => '0.00', 'report_url' => $this->url('shifts.report', ['shift' => $shift->id])]);
    }

    public function test_a_background_refresh_of_the_badges_does_not_eat_the_receipt_waiting_to_be_shown(): void
    {
        $receipt = ['number' => 'TCS/0001', 'items' => []];
        $version = $this->actingAs($this->cashier)->get($this->url('index'))->viewData('page')['version'];
        $partialReload = [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => (string) $version,
            'X-Inertia-Partial-Component' => 'Tenant/Cashier/Index',
            'X-Inertia-Partial-Data' => 'order_counts,pending_return_count',
        ];

        $this->actingAs($this->cashier)->withSession(['last_sale' => $receipt])->get($this->url('index'), $partialReload)->assertOk();

        $this->actingAs($this->cashier)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->where('last_sale.number', 'TCS/0001'));
        $this->actingAs($this->cashier)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page->where('last_sale', null));
    }

    public function test_a_closed_shift_can_no_longer_sell(): void
    {
        $unit = $this->unitOf($this->sellableProduct(), 'PCS');
        $shift = $this->store->run(fn () => CashShift::query()->sole());
        $this->actingAs($this->cashier)->post($this->url('shifts.close', ['shift' => $shift->id]), ['counted_cash' => '0', 'drawer_left_cash' => '0', 'closing_note' => 'kosong']);

        $this->sell([[$unit, 1]], [['cash', 10000]])->assertSessionHas('error', 'Buka shift dulu sebelum berjualan. Bila shift Anda sudah dihitung, tunggu keputusan Admin.');
    }

    public function test_the_item_lookup_finds_items_with_their_sellable_units_and_stock(): void
    {
        $this->sellableProduct('Kuas Cat', '30');
        $this->sellableProduct('Paku', '5', ['is_active' => false]);

        $this->actingAs($this->cashier)->getJson($this->url('products', ['q' => 'kuas']))->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Kuas Cat')
            ->assertJsonPath('data.0.stock', '30.000')
            ->assertJsonPath('data.0.base_unit', 'PCS')
            ->assertJsonPath('data.0.units.0.code', 'PCS')
            ->assertJsonPath('data.0.units.0.price', '10000.00')
            ->assertJsonPath('data.0.units.1.conversion_factor', '12.000');

        $this->actingAs($this->cashier)->getJson($this->url('products', ['q' => 'paku']))->assertJsonCount(0, 'data');
        $this->actingAs($this->cashier)->getJson($this->url('products', ['q' => '']))->assertJsonCount(0, 'data');
    }

    public function test_scanning_a_sku_barcode_finds_that_item(): void
    {
        $this->sellableProduct('Kuas Cat', '30', ['sku' => 'MU0496']);
        $this->sellableProduct('Kuas Lain', '30', ['sku' => 'MU0497']);

        $this->actingAs($this->cashier)->getJson($this->url('products', ['q' => 'MU0496']))
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Kuas Cat');
    }

    public function test_a_unit_not_for_sale_is_left_out_of_the_lookup(): void
    {
        $brush = $this->sellableProduct('Kuas Cat', '30');
        $this->store->run(fn () => $this->unitOf($brush, 'DUS')->update(['is_sellable' => false]));

        $this->actingAs($this->cashier)->getJson($this->url('products', ['q' => 'kuas']))
            ->assertJsonCount(1, 'data.0.units')
            ->assertJsonPath('data.0.units.0.code', 'PCS');
    }

    public function test_the_item_lookup_needs_an_open_shift(): void
    {
        $this->actingAs($this->storeUser())->getJson($this->url('products', ['q' => 'kuas']))->assertStatus(409);
    }

    public function test_the_lookup_reads_the_stock_of_the_register_warehouse_only(): void
    {
        $brush = $this->sellableProduct('Kuas Cat', '30');
        $this->store->run(fn () => Stock::query()->updateOrInsert(
            ['product_id' => $brush->id, 'warehouse_id' => Warehouse::query()->where('code', 'DEAD')->value('id')],
            ['quantity' => 99],
        ));

        $this->actingAs($this->cashier)->getJson($this->url('products', ['q' => 'kuas']))->assertJsonPath('data.0.stock', '30.000');
    }

    /**
     * @return list<string> the names the lookup returns for the term, in order
     */
    private function lookupNames(string $term): array
    {
        return $this->actingAs($this->cashier)->getJson($this->url('products', ['q' => $term]))->json('data.*.name');
    }

    public function test_items_in_stock_come_before_sold_out_ones_in_the_lookup(): void
    {
        $this->sellableProduct('Cat A', '0');
        $this->sellableProduct('Cat B', '5');
        $this->sellableProduct('Cat C', '0');
        $this->sellableProduct('Cat D', '3');

        $this->assertSame(['Cat B', 'Cat D', 'Cat A', 'Cat C'], $this->lookupNames('cat'));
    }

    public function test_sold_out_items_do_not_crowd_in_stock_ones_out_of_the_result_limit(): void
    {
        foreach (range(1, 22) as $number) {
            $this->sellableProduct(sprintf('Cat Habis %02d', $number), '0');
        }

        $this->sellableProduct('Cat Ada', '4');

        $names = $this->lookupNames('cat');

        $this->assertCount(20, $names);
        $this->assertSame('Cat Ada', $names[0]);
    }

    public function test_a_specific_search_still_shows_items_when_all_matches_are_sold_out(): void
    {
        $this->sellableProduct('Cat Avian 1', '0');
        $this->sellableProduct('Cat Avian 2', '0');
        $this->sellableProduct('Cat Lain', '9');

        $this->assertSame(['Cat Avian 1', 'Cat Avian 2'], $this->lookupNames('cat avian'));
        $this->assertSame('Cat Lain', $this->lookupNames('cat')[0]);
    }

    public function test_stock_in_another_warehouse_does_not_count_as_in_stock(): void
    {
        $elsewhere = $this->sellableProduct('Cat A', '0');
        $this->sellableProduct('Cat B', '2');
        $this->store->run(fn () => Stock::query()->updateOrInsert(
            ['product_id' => $elsewhere->id, 'warehouse_id' => Warehouse::query()->where('code', 'DEAD')->value('id')],
            ['quantity' => 50],
        ));

        $this->assertSame(['Cat B', 'Cat A'], $this->lookupNames('cat'));
    }
}
