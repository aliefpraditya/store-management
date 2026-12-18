<?php

namespace App\Console\Commands;

use App\Enums\StoreStatus;
use App\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * A check that is run in every active store and only reports, never corrects. The exit code is non-zero when any store has a
 * mismatch, and also when a store's database could not be reached, because a check that skipped a store has not shown that store
 * is fine; one broken store does not stop the others from being checked.
 *
 * @phpstan-type Mismatch array<string, mixed>
 */
abstract class ChecksEveryStore extends Command
{
    /**
     * What the check finds wrong in the store whose tenancy is initialized; empty when it is fine.
     *
     * @return list<Mismatch>
     */
    abstract protected function mismatches(): array;

    /**
     * @return list<string>
     */
    abstract protected function tableHeaders(): array;

    /**
     * @param  Mismatch  $mismatch
     * @return list<string|null>
     */
    abstract protected function tableRow(array $mismatch): array;

    /** How the mismatches are put right, said once at the end. */
    abstract protected function howToFix(): string;

    public function handle(): int
    {
        $stores = Store::query()->where('status', StoreStatus::Active)->orderBy('name')->get();
        $mismatchedStoreCount = 0;
        $unreachableStoreCount = 0;

        foreach ($stores as $store) {
            try {
                $mismatches = $store->run(fn (): array => $this->mismatches());
            } catch (QueryException $exception) {
                tenancy()->end();
                Log::error("{$this->getName()} skipped a store: its database is unreachable.", ['store_code' => $store->code, 'exception' => $exception]);
                $this->error("{$store->name} ({$store->code}): database tidak bisa dijangkau, belum diperiksa.");
                $unreachableStoreCount++;

                continue;
            }

            if ($mismatches === []) {
                $this->info("{$store->name} ({$store->code}): cocok.");

                continue;
            }

            $mismatchedStoreCount++;
            $this->error("{$store->name} ({$store->code}): ".count($mismatches).' barang-gudang tidak cocok.');
            $this->table($this->tableHeaders(), array_map($this->tableRow(...), $mismatches));
        }

        $this->line("{$stores->count()} toko diperiksa: {$mismatchedStoreCount} tidak cocok, {$unreachableStoreCount} tidak terjangkau. Tidak ada yang diperbaiki; {$this->howToFix()}");

        return $mismatchedStoreCount + $unreachableStoreCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
