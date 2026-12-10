<?php

namespace Tests\Feature\Tenancy;

use App\Enums\CashShiftStatus;
use App\Enums\ShiftDifferenceStatus;
use App\Enums\UserRole;
use App\Models\CashShift;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class SalesCashDifferenceReportTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_sales_cash_difference';

    private Store $store;

    private User $admin;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_sales_cash_difference', 'receipt_prefix' => 'TCD', 'name' => 'Toko Uji']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(array $query = []): string
    {
        return route('tenant.reports.sales.cash-differences', ['tenant' => $this->store->code, 'from' => today()->subDays(6)->toDateString(), 'to' => today()->toDateString(), ...$query]);
    }

    private function countedShift(int $cashierId, string $cashierName, int $daysAgo, string $difference, ShiftDifferenceStatus $decision): void
    {
        $this->store->run(fn () => CashShift::factory()->create([
            'register_id' => $this->register()->id,
            'cashier_id' => $cashierId,
            'cashier_name' => $cashierName,
            'business_date' => today()->subDays($daysAgo)->toDateString(),
            'status' => CashShiftStatus::Closed,
            'counted_at' => now(),
            'expected_cash' => 500000,
            'counted_cash' => 500000 + (float) $difference,
            'cash_difference' => $difference,
            'difference_status' => $decision,
            'closing_note' => $difference === '0.00' ? null : 'Catatan '.$cashierName,
        ]));
    }

    /**
     * Sari: -10.000 (waiting) and +2.000 (approved); Budi: a shift that came out right and -5.000 (rejected, so the cashier
     * bears it); and left out: a shift still open and a shift from before the period.
     */
    private function closeTheShifts(): void
    {
        $this->countedShift(101, 'Sari', 0, '-10000.00', ShiftDifferenceStatus::PendingApproval);
        $this->countedShift(101, 'Sari', 1, '2000.00', ShiftDifferenceStatus::Approved);
        $this->countedShift(102, 'Budi', 2, '0.00', ShiftDifferenceStatus::None);
        $this->countedShift(102, 'Budi', 3, '-5000.00', ShiftDifferenceStatus::Rejected);
        $this->countedShift(101, 'Sari', 30, '-99999.00', ShiftDifferenceStatus::Approved);
        $this->store->run(fn () => CashShift::factory()->create(['register_id' => $this->register()->id, 'cashier_id' => 103, 'cashier_name' => 'Open', 'business_date' => today()->toDateString()]));
    }

    /**
     * @param  callable(Assert): mixed  $assertions  Run once the deferred parts have loaded.
     * @param  array<string, string|int>  $query
     */
    private function assertReport(callable $assertions, array $query = []): void
    {
        $this->actingAs($this->admin)->get($this->url($query))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Reports/SalesCashDifferences')
            ->loadDeferredProps(fn (Assert $reload) => $assertions($reload)));
    }

    public function test_only_users_who_may_see_reports_may_open_the_cash_differences_tab(): void
    {
        $this->actingAs($this->cashier)->get($this->url())->assertForbidden();
    }

    public function test_the_figures_and_the_list_load_together_apart_from_the_page(): void
    {
        $response = $this->actingAs($this->admin)->get($this->url())->assertOk();

        $this->assertEquals(['cash' => ['summary', 'shifts']], $response->viewData('page')['deferredProps']);
        $response->assertInertia(fn (Assert $page) => $page->missing('summary')->missing('shifts'));
    }

    public function test_a_period_without_counted_shifts_is_all_zeroes(): void
    {
        $this->assertReport(fn (Assert $report) => $report
            ->where('summary.shift_count', 0)
            ->where('summary.shortage_total', '0.00')
            ->where('summary.net_difference', '0.00')
            ->where('summary.cashiers', [])
            ->where('shifts.total', 0));
    }

    public function test_the_cash_missing_and_the_cash_found_are_added_up_apart(): void
    {
        $this->closeTheShifts();

        $this->assertReport(fn (Assert $report) => $report
            ->where('summary.shift_count', 4)
            ->where('summary.difference_count', 3)
            ->where('summary.shortage_total', '15000.00')
            ->where('summary.surplus_total', '2000.00')
            ->where('summary.net_difference', '-13000.00')
            ->where('summary.pending_count', 1));
    }

    public function test_each_cashier_is_listed_with_the_one_who_is_most_short_first(): void
    {
        $this->closeTheShifts();

        $this->assertReport(fn (Assert $report) => $report
            ->where('summary.cashiers', [
                ['cashier_id' => 101, 'cashier_name' => 'Sari', 'shift_count' => 2, 'difference_count' => 2, 'shortage_total' => '10000.00', 'surplus_total' => '2000.00', 'net_difference' => '-8000.00'],
                ['cashier_id' => 102, 'cashier_name' => 'Budi', 'shift_count' => 2, 'difference_count' => 1, 'shortage_total' => '5000.00', 'surplus_total' => '0.00', 'net_difference' => '-5000.00'],
            ]));
    }

    public function test_the_list_holds_only_the_shifts_that_were_off_newest_first_with_what_was_decided(): void
    {
        $this->closeTheShifts();

        $this->assertReport(fn (Assert $report) => $report
            ->where('shifts.total', 3)
            ->where('shifts.data', fn ($rows): bool => collect($rows)->map(fn (array $row): array => [$row['cashier_name'], $row['cash_difference'], $row['difference_status'], $row['counted_cash']])->all() === [
                ['Sari', '-10000.00', 'pending_approval', '490000.00'],
                ['Sari', '2000.00', 'approved', '502000.00'],
                ['Budi', '-5000.00', 'rejected', '495000.00'],
            ])
            ->where('shifts.data.2.difference_status_label', 'Ditanggung kasir')
            ->where('shifts.data.0.closing_note', 'Catatan Sari'));
    }

    public function test_the_list_is_paged_and_a_page_past_the_last_gives_the_last(): void
    {
        foreach (range(0, 15) as $daysAgo) {
            $this->countedShift(200 + $daysAgo, "Kasir {$daysAgo}", 0, '-1000.00', ShiftDifferenceStatus::PendingApproval);
        }

        $this->assertReport(fn (Assert $report) => $report->has('shifts.data', 15)->where('shifts.last_page', 2)->where('shifts.total', 16));
        $this->assertReport(fn (Assert $report) => $report->has('shifts.data', 1)->where('shifts.current_page', 2), ['shifts_page' => 2]);
        $this->assertReport(fn (Assert $report) => $report->where('shifts.current_page', 2), ['shifts_page' => 9]);
    }
}
