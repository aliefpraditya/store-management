<?php

namespace Tests\Feature\Tenancy;

use App\Enums\DailyClosingStatus;
use App\Enums\ShiftDifferenceStatus;
use App\Enums\UserRole;
use App\Models\CashShift;
use App\Models\DailyClosing;
use App\Models\Store;
use App\Models\User;
use App\Services\DailyClosingService;
use App\Services\StoreSettingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class AutoDayCloseTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_auto_day_close';

    private Store $store;

    private User $admin;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_auto_day_close', 'receipt_prefix' => 'TAD']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->superAdmin = User::factory()->create(['is_super_admin' => true]);
    }

    private function runAutoClose(string $clockTime, int $daysAgo = 0): void
    {
        $this->travelTo(CarbonImmutable::today()->subDays($daysAgo)->setTimeFromTimeString($clockTime));

        $this->artisan('daily-closings:auto-close')->assertSuccessful();
    }

    private function closingOf(CarbonImmutable $date): ?DailyClosing
    {
        return $this->store->run(fn (): ?DailyClosing => DailyClosing::query()->where('business_date', $date->toDateString())->first());
    }

    private function saveSettings(array $settings): void
    {
        $this->store->run(fn () => app(StoreSettingService::class)->update(['paper_width' => 80, 'lock_sales_during_opname' => false, 'auto_print_receipt' => false, ...$settings]));
    }

    private function shiftOn(CarbonImmutable $date, string $status = 'closed'): void
    {
        $this->store->run(fn () => CashShift::factory()->create(['business_date' => $date->toDateString(), 'status' => $status]));
    }

    private function shiftWithPendingDifferenceOn(CarbonImmutable $date): CashShift
    {
        return $this->store->run(fn (): CashShift => CashShift::factory()->closedWithPendingDifference()->create(['business_date' => $date->toDateString()]));
    }

    public function test_a_day_without_a_shift_is_closed_by_the_system_after_ten_in_the_evening(): void
    {
        $this->runAutoClose('22:00');

        $closing = $this->closingOf(CarbonImmutable::today());
        $this->assertSame(DailyClosingStatus::Closed, $closing->status);
        $this->assertNull($closing->closed_by);
        $this->assertSame(DailyClosingService::AUTO_CLOSE_NO_SHIFT_NOTE, $closing->notes);
        $this->assertSame(0, $closing->shifts_count);
    }

    public function test_a_day_whose_shifts_are_all_closed_and_settled_is_closed_by_the_system(): void
    {
        $this->shiftOn(CarbonImmutable::today());

        $this->runAutoClose('22:00');

        $closing = $this->closingOf(CarbonImmutable::today());
        $this->assertSame(DailyClosingStatus::Closed, $closing->status);
        $this->assertNull($closing->closed_by);
        $this->assertSame(DailyClosingService::AUTO_CLOSE_READY_NOTE, $closing->notes);
        $this->assertSame(1, $closing->shifts_count);
    }

    public function test_the_day_is_left_open_before_the_closing_time(): void
    {
        $this->runAutoClose('21:59');

        $this->assertNull($this->closingOf(CarbonImmutable::today()));
    }

    public function test_the_store_can_choose_its_own_closing_time(): void
    {
        $this->saveSettings(['auto_close_day_time' => '20:30']);

        $this->runAutoClose('20:29');
        $this->assertNull($this->closingOf(CarbonImmutable::today()));

        $this->runAutoClose('20:30');
        $this->assertNotNull($this->closingOf(CarbonImmutable::today()));
    }

    public function test_a_day_with_a_shift_still_open_is_left_for_an_admin_to_close(): void
    {
        $this->shiftOn(CarbonImmutable::today(), 'open');

        $this->runAutoClose('23:30');

        $this->assertNull($this->closingOf(CarbonImmutable::today()));
    }

    public function test_a_day_with_an_undecided_cash_difference_waits_and_is_closed_once_it_is_decided(): void
    {
        $shift = $this->shiftWithPendingDifferenceOn(CarbonImmutable::today());

        $this->runAutoClose('22:30');
        $this->assertNull($this->closingOf(CarbonImmutable::today()));

        $this->store->run(fn () => $shift->forceFill(['difference_status' => ShiftDifferenceStatus::Approved])->save());

        $this->runAutoClose('22:35');
        $this->assertSame(DailyClosingStatus::Closed, $this->closingOf(CarbonImmutable::today())->status);
    }

    public function test_a_store_that_turned_it_off_is_left_alone(): void
    {
        $this->saveSettings(['is_auto_close_day_enabled' => false]);

        $this->runAutoClose('23:30');

        $this->assertNull($this->closingOf(CarbonImmutable::today()));
    }

    public function test_the_last_few_days_are_closed_when_a_run_was_missed_but_not_older_ones(): void
    {
        $today = CarbonImmutable::today();
        $this->shiftOn($today->subDays(2), 'open');

        $this->runAutoClose('08:00');

        $this->assertNull($this->closingOf($today), 'today has not reached its closing time');
        $this->assertNotNull($this->closingOf($today->subDay()));
        $this->assertNull($this->closingOf($today->subDays(2)), 'a day with a shift still open is for an admin');
        $this->assertNotNull($this->closingOf($today->subDays(3)));
        $this->assertNull($this->closingOf($today->subDays(4)));
    }

    public function test_a_day_a_super_admin_reopened_is_not_closed_again_by_the_system(): void
    {
        $this->runAutoClose('22:30');
        $today = CarbonImmutable::today();
        $this->store->run(fn () => app(DailyClosingService::class)->reopen($today, $this->superAdmin, 'Ada pengeluaran yang lupa dicatat'));

        $this->runAutoClose('23:00');

        $this->assertSame(DailyClosingStatus::Reopened, $this->closingOf($today)->status);
    }

    public function test_running_again_does_not_close_a_day_twice(): void
    {
        $this->runAutoClose('22:30');
        $closedAtText = fn (): string => $this->store->run(fn (): string => DailyClosing::query()->firstOrFail()->closed_at->toDateTimeString());
        $firstClosedAt = $closedAtText();

        $this->runAutoClose('22:35');

        $this->assertSame($firstClosedAt, $closedAtText());
        $this->assertSame(4, $this->store->run(fn (): int => DailyClosing::query()->count()), 'today and the three days before it, each once');
    }

    public function test_the_closed_day_says_the_system_closed_it(): void
    {
        $this->runAutoClose('22:30');

        $this->actingAs($this->admin)
            ->get(route('tenant.daily-closings.show', ['tenant' => $this->store->code, 'date' => today()->toDateString()]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('closing.status', 'closed')
                ->where('closing.closed_by_name', 'Sistem (otomatis)'));
    }

    public function test_the_settings_page_starts_on_for_ten_in_the_evening(): void
    {
        $this->actingAs($this->admin)
            ->get(route('tenant.settings.index', ['tenant' => $this->store->code]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('settings.is_auto_close_day_enabled', true)
                ->where('settings.auto_close_day_time', '22:00'));
    }

    public function test_the_closing_time_and_the_switch_are_saved_and_a_blank_time_goes_back_to_ten(): void
    {
        $put = fn (array $overrides) => $this->actingAs($this->admin)->put(route('tenant.settings.update', ['tenant' => $this->store->code]), [
            'paper_width' => 80,
            'is_qz_tray_enabled' => false,
            'lock_sales_during_opname' => false,
            'auto_print_receipt' => false,
            ...$overrides,
        ]);
        $storedTime = fn (): string => $this->store->run(fn (): string => app(StoreSettingService::class)->autoCloseDayTime());
        $isStoredOn = fn (): bool => $this->store->run(fn (): bool => app(StoreSettingService::class)->isDayClosedAutomatically());

        $put(['is_auto_close_day_enabled' => false, 'auto_close_day_time' => '21:15'])->assertSessionHasNoErrors();
        $this->assertFalse($isStoredOn());
        $this->assertSame('21:15', $storedTime());

        $put(['auto_close_day_time' => ''])->assertSessionHasNoErrors();
        $this->assertSame('22:00', $storedTime());
        $this->assertFalse($isStoredOn(), 'a save that leaves the switch out keeps it as it was');

        $put(['auto_close_day_time' => '25:00'])->assertSessionHasErrors('auto_close_day_time');
        $put(['auto_close_day_time' => 'malam'])->assertSessionHasErrors('auto_close_day_time');
    }
}
