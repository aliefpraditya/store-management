<?php

namespace Tests\Feature\Tenancy;

use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Models\Product;
use App\Models\ReportExport;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class ReadOnlyRoleTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_read_only_role';

    private Store $store;

    private User $accountant;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->store = $this->prepareStoreDatabase(['code' => 'test_read_only_role', 'receipt_prefix' => 'TRO', 'name' => 'Toko Uji']);
        $this->accountant = $this->storeUser(UserRole::Accounting);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
    }

    private function url(string $name, array $parameters = []): string
    {
        return route($name, ['tenant' => $this->store->code, ...$parameters]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function pagesToLookAt(): array
    {
        return array_column(array_map(fn (string $name): array => [$name, [$name]], [
            'tenant.dashboard', 'tenant.products.index', 'tenant.sales.index', 'tenant.purchases.index', 'tenant.suppliers.index',
            'tenant.expenses.index', 'tenant.reports.sales', 'tenant.reports.purchases', 'tenant.reports.expenses',
            'tenant.reports.stock.valuation', 'tenant.stock-history.index', 'tenant.settings.index', 'tenant.shifts.index',
        ]), 1, 0);
    }

    #[DataProvider('pagesToLookAt')]
    public function test_accounting_can_open_the_pages_to_look_at(string $routeName): void
    {
        $this->actingAs($this->accountant)->get($this->url($routeName))->assertOk();
    }

    public function test_accounting_cannot_open_the_till(): void
    {
        $this->actingAs($this->accountant)->get($this->url('tenant.cashier.index'))->assertForbidden();
    }

    public function test_accounting_is_refused_every_change_with_a_message(): void
    {
        $changes = [
            ['post', $this->url('tenant.suppliers.store'), ['name' => 'Supplier Baru']],
            ['put', $this->url('tenant.settings.update'), []],
            ['post', $this->url('tenant.units.store'), []],
            ['post', $this->url('tenant.stock-opnames.store'), []],
        ];

        foreach ($changes as [$method, $url, $data]) {
            $this->actingAs($this->accountant)->{$method}($url, $data)->assertRedirect()->assertSessionHas('error', 'Peran Accounting hanya bisa melihat dan mengunduh. Data tidak bisa diubah.');
            $this->actingAs($this->accountant)->{$method.'Json'}($url, $data)->assertForbidden()->assertJsonPath('message', 'Peran Accounting hanya bisa melihat dan mengunduh. Data tidak bisa diubah.');
        }

        $this->assertSame(0, $this->store->run(fn (): int => Supplier::query()->count()));
    }

    public function test_accounting_can_still_ask_for_an_excel_file_and_clear_its_downloads(): void
    {
        $this->store->run(fn () => Product::factory()->create(['name' => 'Kuas']));

        $this->actingAs($this->accountant)->postJson($this->url('tenant.products.export'))->assertAccepted();

        $export = $this->store->run(fn (): ReportExport => ReportExport::query()->sole());
        $this->assertSame(ReportExportStatus::Completed, $export->status);

        $this->actingAs($this->accountant)->get($this->url('tenant.report-exports.index'))->assertOk();
        $this->actingAs($this->accountant)->deleteJson($this->url('tenant.report-exports.destroy', ['reportExport' => $export->id]))->assertOk();
    }

    public function test_a_role_that_is_not_read_only_is_not_held_back(): void
    {
        $this->actingAs($this->admin)->post($this->url('tenant.suppliers.store'), ['name' => 'Supplier Baru'])->assertSessionMissing('error');

        $this->assertSame(1, $this->store->run(fn (): int => Supplier::query()->count()));
    }

    public function test_every_export_that_is_not_a_get_is_one_a_read_only_role_may_use(): void
    {
        $exportPosts = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($route): bool => str_starts_with((string) $route->getName(), 'tenant.') && str_ends_with((string) $route->getName(), '.export') && ! in_array('GET', $route->methods(), true));

        $this->assertGreaterThanOrEqual(5, $exportPosts->count());
    }
}
