<?php

namespace App\Services;

use App\Enums\ReportExportStatus;
use App\Jobs\GenerateReportExport;
use App\Models\ReportExport;
use App\Models\User;
use Generator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Excel files made in the background: a request only registers the file ({@see self::start()}) and the file is written right
 * after the response has gone out (see {@see GenerateReportExport}), so the screen is free while a big report is built. The
 * row of {@see ReportExport} carries the progress and where the stored file is; a file is removed as soon as it is downloaded, and one never downloaded is kept {@see self::RETENTION_DAYS}
 * days and then removed ({@see self::pruneExpired()}). Must run while the store's tenancy is initialized.
 *
 * It runs inside the web process (a shared host has no queue worker), so a process that is killed halfway leaves a row that
 * says it is still running; {@see self::failStale()} turns such a row into a failure once it has gone quiet.
 */
class ReportExportService
{
    public const RETENTION_DAYS = 3;

    /** A file being made saves its progress at least this often, so a row quiet for longer belongs to a process that died. */
    public const STALE_AFTER_MINUTES = 5;

    private const LIST_LIMIT = 30;

    private const SAVE_PROGRESS_EVERY_ROWS = 500;

    private const SAVE_PROGRESS_EVERY_SECONDS = 1.0;

    private const STORAGE_DIRECTORY = 'report-exports';

    private const MAX_RUNNING_SECONDS = 600;

    public function __construct(private readonly ReportWorkbook $workbook) {}

    /**
     * Registers the file and has it written once the response is sent.
     *
     * @param  array<string, Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>  $sheets  See {@see ReportWorkbook::write()}.
     */
    public function start(User $user, string $title, string $fileName, array $sheets): ReportExport
    {
        $export = ReportExport::query()->create([
            'user_id' => $user->id,
            'title' => $title,
            'file_name' => $fileName,
            'status' => ReportExportStatus::Pending,
        ]);

        dispatch(new GenerateReportExport($export->id, $sheets))->afterResponse();

        return $export;
    }

    /**
     * Writes the file of an export and records how it went. A failure is reported and shown to the user in plain words; it is
     * not thrown, since there is no one left to catch it once the response has been sent.
     *
     * @param  array<string, Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>  $sheets
     */
    public function generate(int $exportId, array $sheets): void
    {
        $export = ReportExport::query()->find($exportId);

        if ($export === null || $export->status !== ReportExportStatus::Pending) {
            return;
        }

        // The visitor may have left: the file still has to be finished.
        ignore_user_abort(true);

        if (function_exists('set_time_limit')) {
            set_time_limit(self::MAX_RUNNING_SECONDS);
        }

        $export->update(['status' => ReportExportStatus::Running, 'started_at' => now()]);

        $storedPath = self::STORAGE_DIRECTORY.'/'.tenant('code').'/'.Str::uuid().'.xlsx';
        $disk = $this->disk();
        $disk->makeDirectory(dirname($storedPath));

        try {
            $this->workbook->write($sheets, $disk->path($storedPath), $this->progressSaver($export));

            $export->update([
                'status' => ReportExportStatus::Completed,
                'stored_path' => $storedPath,
                'sheet_name' => null,
                'finished_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);

            $disk->delete($storedPath);
            $export->update([
                'status' => ReportExportStatus::Failed,
                'error_message' => 'File gagal dibuat. Silakan coba lagi.',
                'finished_at' => now(),
            ]);
        }
    }

    /**
     * What a user asked for in the last {@see self::RETENTION_DAYS} days, newest first. Rows that stopped moving are settled
     * first, so a file that will never finish is not shown as still being made.
     *
     * @return Collection<int, ReportExport>
     */
    public function listFor(User $user): Collection
    {
        $this->failStale();

        return ReportExport::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', now()->subDays(self::RETENTION_DAYS))
            ->latest('id')
            ->limit(self::LIST_LIMIT)
            ->get();
    }

    public function findFor(User $user, int $exportId): ReportExport
    {
        return ReportExport::query()->where('user_id', $user->id)->findOrFail($exportId);
    }

    /**
     * The stored file of a finished export, or null when there is none (still being made, failed, or already removed).
     */
    public function storedPath(ReportExport $export): ?string
    {
        if ($export->status !== ReportExportStatus::Completed || $export->stored_path === null || ! $this->disk()->exists($export->stored_path)) {
            return null;
        }

        return $this->disk()->path($export->stored_path);
    }

    /** Takes the row off the list while leaving the stored file for the response that is sending it (see {@see ReportExportController::download()}). */
    public function forget(ReportExport $export): void
    {
        $export->delete();
    }

    public function discard(ReportExport $export): void
    {
        if ($export->stored_path !== null) {
            $this->disk()->delete($export->stored_path);
        }

        $export->delete();
    }

    /**
     * Removes the exports (rows and files) older than {@see self::RETENTION_DAYS} days.
     *
     * @return int How many were removed.
     */
    public function pruneExpired(): int
    {
        $expired = ReportExport::query()->where('created_at', '<', now()->subDays(self::RETENTION_DAYS))->get();

        $expired->each(fn (ReportExport $export) => $this->discard($export));

        return $expired->count();
    }

    /**
     * Marks the exports that have been quiet for {@see self::STALE_AFTER_MINUTES} minutes while "being made" as failed.
     */
    public function failStale(): void
    {
        ReportExport::query()
            ->whereIn('status', [ReportExportStatus::Pending, ReportExportStatus::Running])
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->update([
                'status' => ReportExportStatus::Failed,
                'error_message' => 'Proses terhenti sebelum selesai. Silakan coba lagi.',
                'finished_at' => now(),
            ]);
    }

    /**
     * A callback for {@see ReportWorkbook::write()} that saves the progress now and then, not on every row: a database write
     * per row would cost more than the row itself.
     *
     * @return callable(string, int): void
     */
    private function progressSaver(ReportExport $export): callable
    {
        $lastSavedRows = 0;
        $lastSavedAt = microtime(true);

        return function (string $sheetName, int $rowsWritten) use ($export, &$lastSavedRows, &$lastSavedAt): void {
            $isDue = $rowsWritten - $lastSavedRows >= self::SAVE_PROGRESS_EVERY_ROWS || microtime(true) - $lastSavedAt >= self::SAVE_PROGRESS_EVERY_SECONDS;

            if (! $isDue && $export->sheet_name === $sheetName) {
                return;
            }

            $export->update(['sheet_name' => $sheetName, 'rows_written' => $rowsWritten]);
            $lastSavedRows = $rowsWritten;
            $lastSavedAt = microtime(true);
        };
    }

    private function disk(): Filesystem
    {
        return Storage::disk('local');
    }
}
