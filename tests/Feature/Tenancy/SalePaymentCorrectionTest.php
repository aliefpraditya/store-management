<?php

namespace Tests\Feature\Tenancy;

use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\SaleStatus;
use App\Enums\UserRole;
use App\Models\CashShift;
use App\Models\Permission as PermissionRow;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SalePaymentCorrection;
use App\Models\Store;
use App\Models\User;
use App\Services\DailyClosingService;
use App\Services\SaleService;
use App\Services\ShiftService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class SalePaymentCorrectionTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_payment_correction';

    private Store $store;

    private User $superAdmin;

    private User $cashier;

    private Product $brush;

    private CashShift $shift;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_payment_correction', 'receipt_prefix' => 'TPC']);
        $this->superAdmin = User::factory()->create(['is_super_admin' => true]);
        $this->cashier = $this->storeUser();
        $this->brush = $this->sellableProduct('Kuas', '100');
        $this->shift = $this->openShiftFor($this->cashier);
    }

    private function indexUrl(array $query = []): string
    {
        return route('tenant.payment-corrections.index', ['tenant' => $this->store->code, ...$query]);
    }

    private function storeUrl(Sale $sale): string
    {
        return route('tenant.payment-corrections.store', ['tenant' => $this->store->code, 'sale' => $sale->id]);
    }

    /**
     * Ten brushes (100.000) paid as given; by default all of it in cash.
     *
     * @param  list<array{method: string, amount: int, reference?: string}>  $payments
     */
    private function sell(array $payments = [['method' => 'cash', 'amount' => 100000]]): Sale
    {
        $isCod = collect($payments)->contains('method', 'cod');

        return $this->store->run(fn (): Sale => app(SaleService::class)->create($this->shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $this->unitOf($this->brush, 'PCS')->id, 'quantity' => 10]],
            'payments' => $payments,
            ...($isCod ? ['delivery_note' => ['recipient_name' => 'Pak Budi', 'recipient_address' => 'Jl. Mawar 5']] : []),
        ]));
    }

    private function paymentOf(Sale $sale): SalePayment
    {
        return $this->store->run(fn (): SalePayment => SalePayment::query()->where('sale_id', $sale->id)->firstOrFail());
    }

    /**
     * @return array<string, string>
     */
    private function shiftPayments(): array
    {
        return $this->store->run(fn (): array => app(ShiftService::class)->summarize($this->shift)['payments']);
    }

    private function closeShift(): void
    {
        $expected = $this->store->run(fn (): string => app(ShiftService::class)->summarize($this->shift)['expected_cash']);
        $this->store->run(fn () => app(ShiftService::class)->close($this->shift, $expected, null));
    }

    /**
     * @return array<string, mixed>
     */
    private function change(Sale $sale, string $method, string $reason = 'Kasir salah pilih'): array
    {
        return ['payment_id' => $this->paymentOf($sale)->id, 'method' => $method, 'reason' => $reason];
    }

    public function test_a_super_admin_looks_a_receipt_up_by_its_number(): void
    {
        $sale = $this->sell([['method' => 'transfer', 'amount' => 100000]]);

        $this->actingAs($this->superAdmin)->get($this->indexUrl(['number' => $sale->number]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tenant/Tools/PaymentCorrections')
                ->where('sale.number', $sale->number)
                ->where('sale.blocker', null)
                ->where('sale.payments.0.method', 'transfer')
                ->where('sale.payments.0.options', fn ($options): bool => collect($options)->pluck('value')->sort()->values()->all() === ['cash', 'edc', 'qris'])
            );
    }

    public function test_part_of_a_number_suggests_the_receipts_that_contain_it_newest_first(): void
    {
        $first = $this->sell([['method' => 'transfer', 'amount' => 100000]]);
        $second = $this->sell([['method' => 'cash', 'amount' => 100000]]);
        $suffix = substr($first->number, -4);

        $this->actingAs($this->superAdmin)->getJson(route('tenant.payment-corrections.suggestions', ['tenant' => $this->store->code, 'q' => $suffix]))
            ->assertOk()
            ->assertJsonPath('data.0.number', $first->number)
            ->assertJsonPath('data.0.methods', ['Transfer'])
            ->assertJsonPath('data.0.total', '100000.00');

        $this->actingAs($this->superAdmin)->getJson(route('tenant.payment-corrections.suggestions', ['tenant' => $this->store->code, 'q' => 'TPC']))
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.number', $second->number);
    }

    public function test_a_blank_or_unmatched_search_suggests_nothing_and_needs_the_permission(): void
    {
        $this->sell();
        $url = fn (string $term): string => route('tenant.payment-corrections.suggestions', ['tenant' => $this->store->code, 'q' => $term]);

        $this->actingAs($this->superAdmin)->getJson($url('  '))->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->superAdmin)->getJson($url('TIDAK-ADA'))->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->getJson($url('TPC'))->assertForbidden();
    }

    public function test_a_number_that_matches_no_receipt_is_said_so(): void
    {
        $this->actingAs($this->superAdmin)->get($this->indexUrl(['number' => 'TPC-TIDAK-ADA']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('is_not_found', true)->where('sale', null));
    }

    public function test_only_who_holds_the_permission_may_open_the_tool(): void
    {
        $sale = $this->sell();
        $admin = $this->storeUser(UserRole::StoreAdmin);
        $granted = $this->storeUser(UserRole::StoreAdmin);
        $granted->permissions()->attach(PermissionRow::query()->where('name', Permission::PaymentCorrectionsManage->value)->value('id'));

        foreach ([$this->cashier, $admin] as $user) {
            $this->actingAs($user)->get($this->indexUrl())->assertForbidden();
            $this->actingAs($user)->post($this->storeUrl($sale), $this->change($sale, 'qris'))->assertForbidden();
        }

        $this->actingAs($granted)->get($this->indexUrl())->assertOk();
        $this->assertSame('cash', $this->paymentOf($sale)->method->value);
    }

    public function test_a_transfer_is_changed_to_qris_and_the_change_is_kept(): void
    {
        $sale = $this->sell([['method' => 'transfer', 'amount' => 100000, 'reference' => 'TRF-77']]);

        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($sale, 'qris', 'Pelanggan bayar pakai QRIS'))->assertRedirect()->assertSessionHas('success');

        $payment = $this->paymentOf($sale);
        $this->assertSame([PaymentMethod::Qris, '100000.00', 'TRF-77'], [$payment->method, $payment->amount, $payment->reference]);

        $correction = $this->store->run(fn (): SalePaymentCorrection => SalePaymentCorrection::query()->sole());
        $this->assertSame(
            [$sale->id, PaymentMethod::Transfer, PaymentMethod::Qris, '100000.00', null, 'Pelanggan bayar pakai QRIS', $this->superAdmin->id, $this->superAdmin->name],
            [$correction->sale_id, $correction->from_method, $correction->to_method, $correction->amount, $correction->reference_was, $correction->reason, $correction->corrected_by, $correction->corrected_by_name],
        );
        $this->assertSame(['0.00', '0.00', '100000.00'], [$this->shiftPayments()['cash'], $this->shiftPayments()['transfer'], $this->shiftPayments()['qris']]);
    }

    public function test_cash_moved_to_transfer_leaves_the_drawer_of_the_running_shift(): void
    {
        $sale = $this->sell();
        $this->assertSame('100000.00', $this->shiftPayments()['cash']);

        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($sale, 'transfer'))->assertSessionHas('success');

        $this->assertSame(['0.00', '100000.00'], [$this->shiftPayments()['cash'], $this->shiftPayments()['transfer']]);
    }

    public function test_a_payment_moved_to_cash_gives_up_its_reference_and_the_log_remembers_it(): void
    {
        $sale = $this->sell([['method' => 'edc', 'amount' => 100000, 'reference' => 'EDC-9']]);

        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($sale, 'cash'))->assertSessionHas('success');

        $this->assertSame([PaymentMethod::Cash, null], [$this->paymentOf($sale)->method, $this->paymentOf($sale)->reference]);
        $this->assertSame('EDC-9', $this->store->run(fn (): ?string => SalePaymentCorrection::query()->sole()->reference_was));
    }

    public function test_a_cash_payment_that_gave_change_cannot_leave_cash(): void
    {
        $sale = $this->sell([['method' => 'cash', 'amount' => 120000]]);

        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($sale, 'qris'))->assertSessionHas('error');

        $this->assertSame(PaymentMethod::Cash, $this->paymentOf($sale)->method);
        $this->assertSame(0, $this->store->run(fn (): int => SalePaymentCorrection::query()->count()));
    }

    public function test_cash_is_not_touched_once_its_shift_is_counted_but_other_methods_still_move(): void
    {
        $cashSale = $this->sell();
        $transferSale = $this->sell([['method' => 'transfer', 'amount' => 100000]]);
        $this->closeShift();

        $this->actingAs($this->superAdmin)->post($this->storeUrl($cashSale), $this->change($cashSale, 'qris'))->assertSessionHas('error');
        $this->actingAs($this->superAdmin)->post($this->storeUrl($transferSale), $this->change($transferSale, 'cash'))->assertSessionHas('error');
        $this->actingAs($this->superAdmin)->post($this->storeUrl($transferSale), $this->change($transferSale, 'qris'))->assertSessionHas('success');

        $this->assertSame(PaymentMethod::Cash, $this->paymentOf($cashSale)->method);
        $this->assertSame(PaymentMethod::Qris, $this->paymentOf($transferSale)->method);
    }

    public function test_a_closed_business_day_is_left_alone(): void
    {
        $sale = $this->sell([['method' => 'transfer', 'amount' => 100000]]);
        $this->closeShift();
        $this->store->run(fn () => app(DailyClosingService::class)->close(today(), $this->superAdmin, null));

        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($sale, 'qris'))->assertSessionHas('error');

        $this->assertSame(PaymentMethod::Transfer, $this->paymentOf($sale)->method);
        $this->actingAs($this->superAdmin)->get($this->indexUrl(['number' => $sale->number]))
            ->assertInertia(fn (Assert $page) => $page->where('sale.blocker', fn ($blocker): bool => str_contains($blocker, 'sudah ditutup')));
    }

    public function test_cod_and_voided_receipts_are_not_changed(): void
    {
        $codSale = $this->sell([['method' => 'cod', 'amount' => 60000], ['method' => 'transfer', 'amount' => 40000]]);
        $voidedSale = $this->sell([['method' => 'transfer', 'amount' => 100000]]);
        $this->store->run(fn () => Sale::query()->whereKey($voidedSale->id)->update(['status' => SaleStatus::Voided]));

        $this->actingAs($this->superAdmin)->post($this->storeUrl($codSale), ['payment_id' => $this->store->run(fn (): int => SalePayment::query()->where('sale_id', $codSale->id)->where('method', 'transfer')->value('id')), 'method' => 'qris', 'reason' => 'Salah'])->assertSessionHas('error');
        $this->actingAs($this->superAdmin)->post($this->storeUrl($voidedSale), $this->change($voidedSale, 'qris'))->assertSessionHas('error');

        $this->assertSame(0, $this->store->run(fn (): int => SalePaymentCorrection::query()->count()));
    }

    public function test_the_new_method_must_differ_and_be_a_money_method_with_a_reason(): void
    {
        $sale = $this->sell([['method' => 'transfer', 'amount' => 100000]]);

        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($sale, 'transfer'))->assertSessionHas('error');
        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($sale, 'cod'))->assertSessionHasErrors('method');
        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($sale, 'qris', ''))->assertSessionHasErrors('reason');

        $this->assertSame(PaymentMethod::Transfer, $this->paymentOf($sale)->method);
    }

    public function test_a_payment_of_another_receipt_is_refused(): void
    {
        $sale = $this->sell([['method' => 'transfer', 'amount' => 100000]]);
        $otherSale = $this->sell([['method' => 'transfer', 'amount' => 100000]]);

        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($otherSale, 'qris'))->assertSessionHas('error');

        $this->assertSame(PaymentMethod::Transfer, $this->paymentOf($otherSale)->method);
    }

    public function test_the_page_lists_the_changes_made_to_a_receipt_and_the_latest_of_the_store(): void
    {
        $sale = $this->sell([['method' => 'transfer', 'amount' => 100000]]);
        $this->actingAs($this->superAdmin)->post($this->storeUrl($sale), $this->change($sale, 'qris'));

        $this->actingAs($this->superAdmin)->get($this->indexUrl(['number' => $sale->number]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('sale.history.0.to_label', 'QRIS')
                ->where('recent.0.sale_number', $sale->number)
                ->where('recent.0.corrected_by_name', $this->superAdmin->name)
            );
    }
}
