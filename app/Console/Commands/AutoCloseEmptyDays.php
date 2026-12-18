<?php

namespace App\Console\Commands;

use App\Enums\StoreStatus;
use App\Models\Store;
use App\Services\AutoDayCloseService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Runs {@see AutoDayCloseService} for every active store. It runs every few minutes, because each store sets its own
 * closing time. One store whose database cannot be reached does not stop the others; the next run tries it again.
 */
#[Signature('daily-closings:auto-close')]
#[Description('Tutup otomatis hari yang semua pemeriksaannya sudah terpenuhi di semua toko aktif yang sudah lewat jam tutup hari-nya')]
class AutoCloseEmptyDays extends Command
{
    public function handle(): int
    {
        $stores = Store::query()->where('status', StoreStatus::Active)->orderBy('name')->get();
        $now = CarbonImmutable::now();
        $closedCount = 0;
        $unreachableStoreCount = 0;

        foreach ($stores as $store) {
            try {
                $closedCount += $store->run(fn (): int => app(AutoDayCloseService::class)->run($now));
            } catch (QueryException $exception) {
                tenancy()->end();
                Log::error('Automatic day closing skipped a store: its database is unreachable.', ['store_code' => $store->code, 'exception' => $exception]);
                $this->error("{$store->name} ({$store->code}): database tidak bisa dijangkau, dilewati.");
                $unreachableStoreCount++;
            }
        }

        $this->line("{$stores->count()} toko diperiksa, {$closedCount} hari ditutup, {$unreachableStoreCount} toko tidak terjangkau.");

        return $unreachableStoreCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
