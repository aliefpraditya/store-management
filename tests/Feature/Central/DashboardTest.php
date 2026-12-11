<?php

namespace Tests\Feature\Central;

use App\Enums\StoreStatus;
use App\Models\CashShift;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_central_dashboard';

    public function test_guest_is_sent_to_the_login_page(): void
    {
        $this->get(route('central.dashboard'))->assertRedirect(route('login'));
    }

    public function test_store_user_cannot_open_the_central_dashboard(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('central.dashboard'))
            ->assertForbidden();
    }

    public function test_inactive_super_admin_cannot_open_the_central_dashboard(): void
    {
        $this->actingAs(User::factory()->create(['is_super_admin' => true, 'is_active' => false]))
            ->get(route('central.dashboard'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    public function test_super_admin_sees_every_store_ordered_by_name(): void
    {
        Store::factory()->create(['name' => 'Zeta Jaya', 'code' => 'zeta_jaya', 'db_name' => 'store_zeta_jaya']);
        Store::factory()->create([
            'name' => 'Alfa Mandiri',
            'code' => 'alfa_mandiri',
            'db_name' => 'store_alfa_mandiri',
            'status' => StoreStatus::Provisioning,
        ]);

        $this->actingAs(User::factory()->create(['is_super_admin' => true]))
            ->get(route('central.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Central/Dashboard')
                ->has('stores', 2)
                ->where('stores.0.name', 'Alfa Mandiri')
                ->where('stores.0.status', ['value' => 'provisioning', 'label' => 'Disiapkan'])
                ->where('stores.0.is_enterable', false)
                ->where('stores.1.name', 'Zeta Jaya')
                ->where('stores.1.is_enterable', true)
                ->where('stores.1.url', route('tenant.dashboard', ['tenant' => 'zeta_jaya']))
                ->missing('stores.0.db_name')
                ->missing('stores.0.db_password')
            );
    }

    public function test_a_store_still_being_set_up_or_whose_database_is_unreachable_shows_no_shift_count(): void
    {
        Store::factory()->create(['name' => 'Alfa', 'code' => 'alfa', 'db_name' => 'store_alfa', 'status' => StoreStatus::Provisioning]);
        Store::factory()->create(['name' => 'Zeta', 'code' => 'zeta', 'db_name' => 'store_zeta_missing_database']);

        $this->actingAs(User::factory()->create(['is_super_admin' => true]))
            ->get(route('central.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stores.0.pending_shift_differences', null)
                ->where('stores.1.pending_shift_differences', null)
            );
    }

    public function test_each_store_shows_how_many_shift_differences_wait_for_a_decision(): void
    {
        $store = $this->prepareStoreDatabase(['name' => 'Alfa', 'code' => 'alfa_dashboard']);

        $store->run(function (): void {
            CashShift::factory()->closedWithPendingDifference(-10000)->create();
            CashShift::factory()->closedWithPendingDifference(-2500)->create();
            CashShift::factory()->closedWithPendingDifference(-500)->create(['difference_status' => 'approved']);
        });

        $this->actingAs(User::factory()->create(['is_super_admin' => true]))
            ->get(route('central.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stores.0.pending_shift_differences', 2)
                ->where('stores.0.pending_shifts_url', route('tenant.shifts.index', ['tenant' => 'alfa_dashboard', 'difference' => 'pending_approval']))
            );
    }
}
