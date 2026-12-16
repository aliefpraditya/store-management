<?php

namespace App\Console\Commands;

use App\Enums\StoreStatus;
use App\Models\Store;
use App\Services\ReportExportService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Removes, in every active store, the Excel files that were made for users more than {@see ReportExportService::RETENTION_DAYS}
 * days ago (the stored file and its row). One store whose database cannot be reached does not stop the others; the next
 * daily run tries it again.
 */
#[Signature('report-exports:prune')]
#[Description('Hapus file Excel laporan yang sudah lewat masa simpan (3 hari) di semua toko aktif')]
class PruneReportExports extends Command
{
    public function handle(ReportExportService $exports): int
    {
        $stores = Store::query()->where('status', StoreStatus::Active)->orderBy('name')->get();
        $removedCount = 0;
        $unreachableStoreCount = 0;

        foreach ($stores as $store) {
            try {
                $removedCount += $store->run(fn (): int => $exports->pruneExpired());
            } catch (QueryException $exception) {
                tenancy()->end();
                Log::error('Report export pruning skipped a store: its database is unreachable.', ['store_code' => $store->code, 'exception' => $exception]);
                $this->error("{$store->name} ({$store->code}): database tidak bisa dijangkau, dilewati.");
                $unreachableStoreCount++;
            }
        }

        $this->line("{$stores->count()} toko diperiksa, {$removedCount} file dihapus, {$unreachableStoreCount} toko tidak terjangkau.");

        return $unreachableStoreCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
