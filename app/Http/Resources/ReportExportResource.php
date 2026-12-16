<?php

namespace App\Http\Resources;

use App\Models\ReportExport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One file of the notification list: what it is, how far it is and, once ready, where to download it.
 *
 * @mixin ReportExport
 */
class ReportExportResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $routeParameters = ['tenant' => tenant('code'), 'reportExport' => $this->id];

        return [
            'id' => $this->id,
            'title' => $this->title,
            'file_name' => $this->file_name,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'is_active' => $this->status->isActive(),
            'sheet_name' => $this->sheet_name,
            'rows_written' => $this->rows_written,
            'error_message' => $this->error_message,
            'created_at' => $this->created_at->toIso8601String(),
            'finished_at' => $this->finished_at?->toIso8601String(),
            'download_url' => $this->status->value === 'completed' ? route('tenant.report-exports.download', $routeParameters) : null,
            'delete_url' => route('tenant.report-exports.destroy', $routeParameters),
        ];
    }

    /**
     * The answer to a request that started a file. The file is written once it is sent, and a web server that keeps the
     * connection open until the script ends would make the browser wait for the whole file: a known length and "close" let it
     * finish the answer at once.
     */
    public function startedResponse(): JsonResponse
    {
        $response = $this->response()->setStatusCode(JsonResponse::HTTP_ACCEPTED);
        $response->headers->set('Content-Length', (string) strlen((string) $response->getContent()));
        $response->headers->set('Connection', 'close');

        return $response;
    }
}
