<?php

namespace Tests\Concerns;

use App\Enums\ReportExportStatus;
use App\Models\ReportExport;
use App\Models\Store;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * An Excel file is made in the background: the screen asks for it (a POST), the file is written once the answer is sent
 * (which a feature test runs before the call returns) and then it is downloaded from the list. These steps in one call, for
 * tests of what is in the file.
 */
trait DownloadsReportExports
{
    /**
     * @param  string  $startUrl  The address of the export with its filters, as the screen asks for it.
     */
    protected function downloadExport(User $user, string $startUrl, Store $store): TestResponse
    {
        Storage::fake('local');

        $this->actingAs($user)->postJson($startUrl)->assertAccepted();

        $export = $store->run(fn (): ReportExport => ReportExport::query()->latest('id')->firstOrFail());

        $this->assertSame(ReportExportStatus::Completed, $export->status, (string) $export->error_message);

        return $this->actingAs($user)->get(route('tenant.report-exports.download', ['tenant' => $store->code, 'reportExport' => $export->id]))->assertOk();
    }

    /** The bytes of the stored file a download served. */
    protected function exportedFileContent(TestResponse $response): string
    {
        return (string) file_get_contents($response->baseResponse->getFile()->getPathname());
    }
}
