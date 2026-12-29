<?php

namespace App\Http\Controllers\Tenant;

use App\Exceptions\ProductImportException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ProductImportRequest;
use App\Services\ProductImportService;
use App\Services\ProductImportTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bringing items in from an Excel file, for admins: download the template, preview what a filled file would do, then import
 * it. It has no page of its own; the item list opens a window for it.
 */
class ProductImportController extends Controller
{
    /** Saving a thousand items takes longer than a normal request is given. */
    private const IMPORT_TIME_LIMIT_SECONDS = 300;

    public function __construct(private readonly ProductImportService $imports) {}

    public function template(ProductImportTemplate $template): StreamedResponse
    {
        return response()->streamDownload(
            fn () => $template->write('php://output'),
            ProductImportTemplate::FILE_NAME,
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    public function preview(ProductImportRequest $request): JsonResponse
    {
        try {
            $preview = $this->imports->preview($request->filePath(), $request->isUpdatingExisting());
        } catch (ProductImportException $exception) {
            return response()->json(['message' => $exception->getMessage()], HttpResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json(['data' => $preview]);
    }

    public function store(ProductImportRequest $request): RedirectResponse
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(self::IMPORT_TIME_LIMIT_SECONDS);
        }

        try {
            $result = $this->imports->import($request->filePath(), $request->isUpdatingExisting());
        } catch (ProductImportException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $notes = array_filter([
            $result['updated_count'] > 0 ? "{$result['updated_count']} diperbarui" : null,
            $result['existing_count'] > 0 ? "{$result['existing_count']} sudah ada" : null,
            $result['invalid_count'] > 0 ? "{$result['invalid_count']} bermasalah" : null,
        ]);
        $message = "{$result['created_count']} barang masuk lewat Mass Insert".($notes === [] ? '.' : ', '.implode(', ', $notes).'.');

        return back()->with($result['created_count'] + $result['updated_count'] > 0 ? 'success' : 'error', $message);
    }
}
