<?php

namespace Tests\Feature\Tenancy;

use App\Enums\ReportExportStatus;
use App\Enums\UserRole;
use App\Models\Product;
use App\Models\ReportExport;
use App\Models\Store;
use App\Models\User;
use App\Services\ReportExportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class ReportExportTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_report_export';

    private Store $store;

    private User $admin;

    private User $otherAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->store = $this->prepareStoreDatabase(['code' => 'test_report_export', 'receipt_prefix' => 'TRE', 'name' => 'Toko Uji']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->otherAdmin = $this->storeUser(UserRole::StoreAdmin);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function exportOf(User $user, array $attributes = []): ReportExport
    {
        return $this->store->run(fn (): ReportExport => ReportExport::factory()->create(['user_id' => $user->id, ...$attributes]));
    }

    private function route(string $name, array $parameters = []): string
    {
        return route("tenant.report-exports.{$name}", ['tenant' => $this->store->code, ...$parameters]);
    }

    public function test_asking_for_a_file_answers_at_once_and_the_file_is_written_after_the_answer(): void
    {
        $this->store->run(fn () => Product::factory()->create(['name' => 'Kuas']));

        $response = $this->actingAs($this->admin)->postJson(route('tenant.products.export', ['tenant' => $this->store->code]));

        $response->assertAccepted()->assertJsonPath('data.title', 'Daftar Barang');
        $this->assertSame('close', $response->headers->get('Connection'));
        $this->assertSame((string) strlen($response->getContent()), $response->headers->get('Content-Length'));

        $export = $this->store->run(fn (): ReportExport => ReportExport::query()->sole());

        $this->assertSame(ReportExportStatus::Completed, $export->status);
        $this->assertSame($this->admin->id, $export->user_id);
        $this->assertGreaterThanOrEqual(2, $export->rows_written);
        $this->assertNotNull($export->finished_at);
        Storage::disk('local')->assertExists($export->stored_path);
    }

    public function test_a_file_that_cannot_be_written_is_marked_failed_without_leaving_a_file_behind(): void
    {
        $export = $this->exportOf($this->admin);
        $brokenRows = (function () {
            yield ['Kolom'];

            throw new RuntimeException('disk penuh');
        })();

        $this->store->run(fn () => app(ReportExportService::class)->generate($export->id, ['Rusak' => $brokenRows]));

        $export = $this->store->run(fn (): ReportExport => $export->refresh());

        $this->assertSame(ReportExportStatus::Failed, $export->status);
        $this->assertSame('File gagal dibuat. Silakan coba lagi.', $export->error_message);
        $this->assertEmpty(Storage::disk('local')->allFiles());
    }

    public function test_the_list_holds_only_the_files_of_the_user_newest_first(): void
    {
        $older = $this->exportOf($this->admin, ['title' => 'Lama']);
        $newer = $this->exportOf($this->admin, ['title' => 'Baru']);
        $this->exportOf($this->otherAdmin, ['title' => 'Milik orang lain']);
        $this->exportOf($this->admin, ['title' => 'Terlalu lama', 'created_at' => now()->subDays(ReportExportService::RETENTION_DAYS + 1)]);

        $response = $this->actingAs($this->admin)->getJson($this->route('index'));

        $response->assertOk()->assertJsonCount(2, 'data');
        $this->assertSame([$newer->id, $older->id], array_column($response->json('data'), 'id'));
    }

    public function test_a_file_that_stopped_moving_is_shown_as_failed_instead_of_still_being_made(): void
    {
        $stalled = $this->exportOf($this->admin, ['status' => ReportExportStatus::Running, 'updated_at' => now()->subMinutes(ReportExportService::STALE_AFTER_MINUTES + 1)]);
        $working = $this->exportOf($this->admin, ['status' => ReportExportStatus::Running]);

        $data = collect($this->actingAs($this->admin)->getJson($this->route('index'))->json('data'))->keyBy('id');

        $this->assertSame('failed', $data[$stalled->id]['status']);
        $this->assertTrue($data[$working->id]['is_active']);
    }

    public function test_a_file_is_removed_from_the_list_and_the_disk_once_it_is_downloaded(): void
    {
        Storage::disk('local')->put('report-exports/x.xlsx', 'isi');
        $export = $this->exportOf($this->admin, ['status' => ReportExportStatus::Completed, 'stored_path' => 'report-exports/x.xlsx']);

        $response = $this->actingAs($this->admin)->get($this->route('download', ['reportExport' => $export->id]))->assertOk();

        $this->assertSame(0, $this->store->run(fn (): int => ReportExport::query()->count()));

        ob_start();
        $response->baseResponse->sendContent();
        ob_end_clean();

        Storage::disk('local')->assertMissing('report-exports/x.xlsx');
    }

    public function test_a_finished_file_is_downloaded_under_its_name_by_its_owner_only(): void
    {
        Storage::disk('local')->put('report-exports/x.xlsx', 'isi');
        $export = $this->exportOf($this->admin, ['status' => ReportExportStatus::Completed, 'stored_path' => 'report-exports/x.xlsx', 'file_name' => 'Laporan.xlsx']);

        $this->actingAs($this->admin)->get($this->route('download', ['reportExport' => $export->id]))->assertDownload('Laporan.xlsx');
        $this->actingAs($this->otherAdmin)->get($this->route('download', ['reportExport' => $export->id]))->assertNotFound();
    }

    public function test_a_file_still_being_made_cannot_be_downloaded(): void
    {
        $export = $this->exportOf($this->admin, ['status' => ReportExportStatus::Running]);

        $this->actingAs($this->admin)->get($this->route('download', ['reportExport' => $export->id]))->assertNotFound();
    }

    public function test_the_owner_can_delete_a_file_and_nobody_else_can(): void
    {
        Storage::disk('local')->put('report-exports/x.xlsx', 'isi');
        $export = $this->exportOf($this->admin, ['status' => ReportExportStatus::Completed, 'stored_path' => 'report-exports/x.xlsx']);

        $this->actingAs($this->otherAdmin)->deleteJson($this->route('destroy', ['reportExport' => $export->id]))->assertNotFound();
        Storage::disk('local')->assertExists('report-exports/x.xlsx');

        $this->actingAs($this->admin)->deleteJson($this->route('destroy', ['reportExport' => $export->id]))->assertOk();
        Storage::disk('local')->assertMissing('report-exports/x.xlsx');
        $this->assertSame(0, $this->store->run(fn (): int => ReportExport::query()->count()));
    }

    public function test_users_who_may_not_ask_for_any_file_have_no_list(): void
    {
        $this->actingAs($this->storeUser())->getJson($this->route('index'))->assertForbidden();
    }

    public function test_the_daily_clean_up_removes_the_files_older_than_three_days_and_keeps_the_rest(): void
    {
        Storage::disk('local')->put('report-exports/old.xlsx', 'lama');
        Storage::disk('local')->put('report-exports/new.xlsx', 'baru');
        $this->exportOf($this->admin, ['status' => ReportExportStatus::Completed, 'stored_path' => 'report-exports/old.xlsx', 'created_at' => now()->subDays(ReportExportService::RETENTION_DAYS)->subMinute()]);
        $recent = $this->exportOf($this->admin, ['status' => ReportExportStatus::Completed, 'stored_path' => 'report-exports/new.xlsx', 'created_at' => now()->subDays(ReportExportService::RETENTION_DAYS)->addHour()]);

        $this->artisan('report-exports:prune')->assertSuccessful();

        Storage::disk('local')->assertMissing('report-exports/old.xlsx');
        Storage::disk('local')->assertExists('report-exports/new.xlsx');
        $this->assertSame([$recent->id], $this->store->run(fn (): array => ReportExport::query()->pluck('id')->all()));
    }
}
