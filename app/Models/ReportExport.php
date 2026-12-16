<?php

namespace App\Models;

use App\Enums\ReportExportStatus;
use App\Services\ReportExportService;
use Database\Factories\ReportExportFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Lives in the store database. An Excel file a user asked for, made in the background: its progress while it is being
 * written and, once done, where the stored file is. Short-lived (see {@see ReportExportService::RETENTION_DAYS}),
 * so it is not audited. `user_id` is a central user id (no foreign key across databases).
 */
#[Fillable(['user_id', 'title', 'file_name', 'status', 'sheet_name', 'rows_written', 'stored_path', 'error_message', 'started_at', 'finished_at'])]
class ReportExport extends Model
{
    /** @use HasFactory<ReportExportFactory> */
    use HasFactory;

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'status' => ReportExportStatus::class,
            'rows_written' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
