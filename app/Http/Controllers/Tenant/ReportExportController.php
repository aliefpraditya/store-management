<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\ReportExportResource;
use App\Services\ReportExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The notification list of the Excel files a user asked for: each is made in the background and kept a few days. A user only
 * sees and fetches their own files.
 */
class ReportExportController extends Controller
{
    public function __construct(private readonly ReportExportService $exports) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return ReportExportResource::collection($this->exports->listFor($request->user()));
    }

    public function download(Request $request, int $reportExport): BinaryFileResponse
    {
        $export = $this->exports->findFor($request->user(), $reportExport);
        $path = $this->exports->storedPath($export);

        abort_if($path === null, 404);

        // The file is handed over once: it is removed from the disk after it is sent and from the list right away.
        $this->exports->forget($export);

        return response()->download($path, $export->file_name)->deleteFileAfterSend();
    }

    public function destroy(Request $request, int $reportExport): JsonResponse
    {
        $this->exports->discard($this->exports->findFor($request->user(), $reportExport));

        return response()->json(['data' => null]);
    }
}
