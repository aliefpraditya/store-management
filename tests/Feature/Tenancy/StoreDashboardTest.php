<?php

namespace Tests\Feature\Tenancy;

use App\Enums\DailyClosingStatus;
use App\Enums\DeliveryNoteStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\ShipmentStatus;
use App\Enums\UserRole;
use App\Models\CashShift;
use App\Models\DailyClosing;
use App\Models\DeliveryNote;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Register;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Shipment;
use App\Models\ShipmentContainer;
use App\Models\Stock;
use App\Models\Store;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StoreDashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class StoreDashboardTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_dashboard';

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_dashboard', 'name' => 'Toko Uji', 'receipt_prefix' => 'TU']);
    }

    private function userWithRole(UserRole $role): User
    {
        $user = User::factory()->create();
        $this->store->users()->attach($user->id, ['role_id' => Role::idOf($role)]);

        return $user;
    }

    private function dashboardAs(User $user): TestResponse
    {
        return $this->actingAs($user)->get(route('tenant.dashboard', ['tenant' => $this->store->code]));
    }

    private function adminDashboard(): TestResponse
    {
        return $this->dashboardAs($this->userWithRole(UserRole::StoreAdmin));
    }

    public function test_guest_is_sent_to_the_login_page(): void
    {
        $this->get(route('tenant.dashboard', ['tenant' => $this->store->code]))->assertRedirect(route('login'));
    }

    public function test_store_admin_sees_the_store_and_an_empty_summary(): void
    {
        $this->adminDashboard()
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Tenant/Dashboard')
                ->where('store.code', 'test_dashboard')
                ->where('store.name', 'Toko Uji')
                ->where('store.receipt_prefix', 'TU')
                ->where('store.dashboard_url', route('tenant.dashboard', ['tenant' => 'test_dashboard']))
                ->where('summary.sales', ['gross_total' => '0.00', 'returns_total' => '0.00', 'net_total' => '0.00', 'receipt_count' => 0])
                ->where('summary.low_stock_count', 0)
                ->where('summary.pending', ['returns' => 0, 'cash_differences' => 0, 'cod_approvals' => 0, 'delivery_notes' => 0, 'unclosed_days' => 0, 'returns_to_inspect' => 0, 'overdue_containers' => 0, 'total' => 0])
                ->has('summary.approvals', 0)
                ->has('summary.unclosed_days', 0)
                ->has('summary.unfinished_delivery_notes', 0)
                ->has('summary.open_shifts', 0)
            );
    }

    public function test_super_admin_sees_the_dashboard_of_any_store(): void
    {
        $this->dashboardAs(User::factory()->create(['is_super_admin' => true]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Tenant/Dashboard')->has('summary'));
    }

    public function test_cashier_is_sent_to_the_cashier_screen_and_never_sees_dashboard_numbers(): void
    {
        $this->dashboardAs($this->userWithRole(UserRole::Cashier))
            ->assertRedirect(route('tenant.cashier.index', ['tenant' => $this->store->code]));
    }

    public function test_net_sales_are_todays_completed_receipts_minus_completed_returns(): void
    {
        $this->store->run(function (): void {
            Sale::factory()->create(['total' => 100000]);
            Sale::factory()->create(['total' => 250000]);
            Sale::factory()->voided()->create(['total' => 999999]);
            $earlier = Sale::factory()->create(['total' => 777777, 'business_date' => today()->subDay()]);

            $returnOf = fn (array $attributes) => SaleReturn::factory()->create([
                'sale_id' => $earlier->id,
                'register_id' => $earlier->register_id,
                'cash_shift_id' => $earlier->cash_shift_id,
                ...$attributes,
            ]);

            $returnOf(['credit_amount' => 50000])->forceFill(['status' => 'completed'])->save();
            $returnOf(['credit_amount' => 70000]);
            $returnOf(['credit_amount' => 30000, 'returned_at' => now()->subDay(), 'cash_shift_id' => CashShift::factory()->create(['business_date' => today()->subDay()])->id])->forceFill(['status' => 'completed'])->save();
        });

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page
            ->where('summary.sales', [
                'gross_total' => '350000.00',
                'returns_total' => '50000.00',
                'net_total' => '300000.00',
                'receipt_count' => 2,
            ])
        );
    }

    public function test_low_stock_counts_active_products_under_their_minimum_in_sellable_warehouses(): void
    {
        $this->store->run(function (): void {
            $sellable = Warehouse::factory()->create();
            $deadStock = Warehouse::factory()->deadStock()->create();

            $stockOf = function (Product $product, Warehouse $warehouse, float $quantity): void {
                Stock::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'quantity' => $quantity]);
            };

            $low = Product::factory()->create(['min_stock' => 10]);
            $stockOf($low, $sellable, 4);

            $exactlyAtMinimum = Product::factory()->create(['min_stock' => 10]);
            $stockOf($exactlyAtMinimum, $sellable, 10);

            $onlyDeadStockIsPlentiful = Product::factory()->create(['min_stock' => 10]);
            $stockOf($onlyDeadStockIsPlentiful, $sellable, 4);
            $stockOf($onlyDeadStockIsPlentiful, $deadStock, 100);

            Product::factory()->create(['min_stock' => 5]);
            Product::factory()->create(['min_stock' => 10, 'is_active' => false]);
            Product::factory()->create(['min_stock' => 0]);
        });

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page->where('summary.low_stock_count', 3));
    }

    public function test_units_whose_conversion_is_not_confirmed_are_counted_with_their_items(): void
    {
        $this->store->run(function (): void {
            $twoUnits = Product::factory()->create();
            ProductUnit::factory()->unconfirmed()->count(2)->create(['product_id' => $twoUnits->id]);

            $oneUnit = Product::factory()->create();
            ProductUnit::factory()->unconfirmed()->create(['product_id' => $oneUnit->id]);

            ProductUnit::factory()->create(['product_id' => Product::factory()->create()->id]);
        });

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page
            ->where('summary.unconfirmed_units', ['units_count' => 3, 'products_count' => 2])
        );
    }

    public function test_pending_work_is_counted_and_listed(): void
    {
        $this->store->run(function (): void {
            $sale = Sale::factory()->voided()->create();

            $returnOf = fn (array $attributes = []) => SaleReturn::factory()->create([
                'sale_id' => $sale->id,
                'register_id' => $sale->register_id,
                'cash_shift_id' => $sale->cash_shift_id,
                ...$attributes,
            ]);

            $returnOf(['number' => 'RET/0001', 'credit_amount' => 450000]);
            $returnOf(['number' => 'RET/0002']);
            $returnOf(['number' => 'RET/0003'])->forceFill(['status' => 'completed'])->save();

            CashShift::factory()->closedWithPendingDifference(-10000)->create();
            CashShift::factory()->create(['difference_status' => 'approved']);
            CashShift::factory()->closedWithPendingDifference(-2500)->create(['difference_status' => 'rejected', 'cashier_name' => 'Budi']);

            foreach ([DeliveryNoteStatus::Draft, DeliveryNoteStatus::Shipped, DeliveryNoteStatus::Delivered, DeliveryNoteStatus::Cancelled] as $status) {
                DeliveryNote::factory()->withStatus($status)->create(['sale_id' => $sale->id]);
            }
        });

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page
            ->where('summary.pending', ['returns' => 2, 'cash_differences' => 1, 'cod_approvals' => 0, 'delivery_notes' => 2, 'unclosed_days' => 0, 'returns_to_inspect' => 0, 'overdue_containers' => 0, 'total' => 5])
            ->missing('summary.cash_difference_follow_ups')
            ->has('summary.approvals', 3)
            ->where('summary.approvals.0', ['kind' => 'return', 'reference' => 'RET/0002', 'amount' => '50000.00'])
            ->where('summary.approvals.1', ['kind' => 'return', 'reference' => 'RET/0001', 'amount' => '450000.00'])
            ->where('summary.approvals.2.kind', 'cash_difference')
            ->where('summary.approvals.2.amount', '-10000.00')
            ->where('summary.approvals.2.reference', fn (string $reference) => str_starts_with($reference, 'Shift #'))
            ->has('summary.unfinished_delivery_notes', 2)
            ->where('summary.unfinished_delivery_notes.0.status_label', 'Draft')
            ->where('summary.unfinished_delivery_notes.1.status_label', 'Dikirim')
            ->where('summary.unfinished_delivery_notes.0.show_url', fn (string $url) => str_contains($url, "/{$this->store->code}/delivery-notes/"))
        );
    }

    public function test_shifts_waiting_for_a_decision_are_listed_oldest_first_with_cashier_and_register(): void
    {
        $this->store->run(function (): void {
            $register = Register::factory()->create(['name' => 'Kasir 1']);

            CashShift::factory()->closedWithPendingDifference(-10000)->create(['register_id' => $register->id, 'cashier_name' => 'Budi', 'counted_at' => now()]);
            CashShift::factory()->closedWithPendingDifference(-5000)->create(['cashier_name' => 'Sari']);
        });

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page
            ->has('summary.approvals', 2)
            ->where('summary.approvals.0.cashier_name', 'Budi')
            ->where('summary.approvals.0.register_name', 'Kasir 1')
            ->where('summary.approvals.0.counted_at', fn (?string $countedAt) => $countedAt !== null)
            ->where('summary.approvals.1.cashier_name', 'Sari')
        );
    }

    public function test_past_days_with_a_shift_that_are_not_closed_are_listed_oldest_first(): void
    {
        $this->store->run(function (): void {
            $shiftOn = fn (int $daysAgo) => CashShift::factory()->create(['business_date' => today()->subDays($daysAgo)]);
            $closeDay = fn (int $daysAgo, DailyClosingStatus $status) => DailyClosing::query()->create(['business_date' => today()->subDays($daysAgo), 'status' => $status, 'closed_by' => 1, 'closed_at' => now()]);

            $shiftOn(2);
            $shiftOn(2);
            $shiftOn(3);
            $shiftOn(4);
            $shiftOn(5);
            $closeDay(5, DailyClosingStatus::Closed);
            $shiftOn(6);
            $closeDay(6, DailyClosingStatus::Reopened);
            $shiftOn(0);
        });

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page
            ->where('summary.pending.unclosed_days', 4)
            ->where('summary.pending.total', 4)
            ->has('summary.unclosed_days', 4)
            ->where('summary.unclosed_days.0.date', today()->subDays(6)->toDateString())
            ->where('summary.unclosed_days.0.label', today()->subDays(6)->format('d/m/Y'))
            ->where('summary.unclosed_days.3.date', today()->subDays(2)->toDateString())
            ->where('summary.unclosed_days.3.show_url', route('tenant.daily-closings.show', ['tenant' => $this->store->code, 'date' => today()->subDays(2)->toDateString()]))
        );
    }

    public function test_only_the_five_oldest_unclosed_days_are_listed_but_all_are_counted(): void
    {
        $this->store->run(function (): void {
            foreach (range(1, 7) as $daysAgo) {
                CashShift::factory()->create(['business_date' => today()->subDays($daysAgo)]);
            }
        });

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page
            ->where('summary.pending.unclosed_days', 7)
            ->has('summary.unclosed_days', 5)
            ->where('summary.unclosed_days.0.date', today()->subDays(7)->toDateString())
        );
    }

    public function test_someone_who_may_not_close_a_day_is_not_reminded_of_unclosed_days(): void
    {
        $unclosedDays = $this->store->run(function (): array {
            CashShift::factory()->create(['business_date' => today()->subDay()]);

            $summary = app(StoreDashboardService::class)->summary(today());

            return [$summary['unclosed_days'], $summary['pending']['unclosed_days']];
        });

        $this->assertSame([[], 0], $unclosedDays);
    }

    /**
     * @param  array<string, mixed>  $shipmentOverrides
     */
    private function shippedContainer(string $number, array $shipmentOverrides = []): ShipmentContainer
    {
        return $this->store->run(function () use ($number, $shipmentOverrides): ShipmentContainer {
            $shipment = Shipment::factory()->create([
                'status' => ShipmentStatus::Shipped,
                'departure_date' => today()->subDays(10),
                'estimated_arrival_date' => today()->subDays(3),
                ...$shipmentOverrides,
            ]);

            return $shipment->containers()->create(['number' => $number]);
        });
    }

    public function test_containers_past_their_expected_arrival_without_a_receipt_are_listed_and_counted(): void
    {
        $late = $this->shippedContainer('LATE 1');
        $this->shippedContainer('TODAY 1', ['estimated_arrival_date' => today()]);
        $this->shippedContainer('UNKNOWN 1', ['estimated_arrival_date' => null]);
        $this->shippedContainer('DRAFT 1', ['status' => ShipmentStatus::Draft]);

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page
            ->where('summary.pending.overdue_containers', 1)
            ->where('summary.pending.total', 1)
            ->has('summary.overdue_containers', 1)
            ->where('summary.overdue_containers.0.reference', 'LATE 1')
            ->where('summary.overdue_containers.0.days_late', 3)
            ->where('summary.overdue_containers.0.expected_arrival_date', today()->subDays(3)->toDateString())
            ->where('summary.overdue_containers.0.create_url', route('tenant.goods-receipts.create', ['tenant' => $this->store->code, 'container' => $late->id]))
        );
    }

    public function test_a_container_with_a_receipt_is_no_longer_overdue(): void
    {
        $container = $this->shippedContainer('LATE 1');
        $this->store->run(fn (): GoodsReceipt => GoodsReceipt::query()->create([
            'client_uuid' => (string) Str::uuid(),
            'number' => 'PN/TU/0001',
            'shipment_container_id' => $container->id,
            'warehouse_id' => Warehouse::factory()->create()->id,
            'arrival_date' => today(),
            'status' => GoodsReceiptStatus::Draft,
            'created_by' => 1,
            'created_by_name' => 'Tes',
        ]));

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page
            ->where('summary.pending.overdue_containers', 0)
            ->has('summary.overdue_containers', 0)
        );
    }

    public function test_someone_who_may_not_receive_goods_is_not_told_about_overdue_containers(): void
    {
        $this->shippedContainer('LATE 1');

        $summary = $this->store->run(fn (): array => app(StoreDashboardService::class)->summary(today()));

        $this->assertSame(0, $summary['pending']['overdue_containers']);
        $this->assertSame([], $summary['overdue_containers']);
    }

    public function test_only_running_shifts_are_listed_with_their_register(): void
    {
        $this->store->run(function (): void {
            $register = Register::factory()->create(['name' => 'Kasir 1']);

            CashShift::factory()->create(['register_id' => $register->id, 'cashier_name' => 'Sari']);
            CashShift::factory()->closedWithPendingDifference()->create(['cashier_name' => 'Budi']);
        });

        $this->adminDashboard()->assertInertia(fn (Assert $page) => $page
            ->has('summary.open_shifts', 1)
            ->where('summary.open_shifts.0.cashier_name', 'Sari')
            ->where('summary.open_shifts.0.register_name', 'Kasir 1')
        );
    }
}
