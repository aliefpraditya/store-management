<?php

namespace App\Console\Commands;

use App\Enums\StoreStatus;
use App\Models\Store;
use App\Services\StockLayerConsistencyService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Checks, in every active store, that the stock of each product in each warehouse equals what its FIFO layers hold (see
 * {@see StockLayerConsistencyService}). It only reports, never corrects. The exit code is non-zero when any store has a mismatch, and
 * also when a store's database could not be reached, because a check that skipped a store has not shown that store is fine; one broken
 * store does not stop the others from being checked.
 */
#[Signature('stock:check-layers')]
#[Description('Periksa semua toko aktif: stok tiap barang per gudang harus sama dengan jumlah sisa layer FIFO-nya (hanya melaporkan)')]
class CheckStockLayers extends Command
{
    public function handle(StockLayerConsistencyService $consistency): int
    {
        $stores = Store::query()->where('status', StoreStatus::Active)->orderBy('name')->get();
        $mismatchedStoreCount = 0;
        $unreachableStoreCount = 0;

        foreach ($stores as $store) {
            try {
                $mismatches = $store->run(fn (): array => $consistency->mismatches());
            } catch (QueryException $exception) {
                tenancy()->end();
                Log::error('Stock layer check skipped a store: its database is unreachable.', ['store_code' => $store->code, 'exception' => $exception]);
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
            $this->table(
                ['SKU', 'Barang', 'Gudang', 'Stok', 'Layer', 'Selisih (layer - stok)'],
                array_map(fn (array $row): array => [$row['product_sku'], $row['product_name'], $row['warehouse_name'], $row['stock_quantity'], $row['layer_quantity'], $row['difference']], $mismatches),
            );
        }

        $this->line("{$stores->count()} toko diperiksa: {$mismatchedStoreCount} tidak cocok, {$unreachableStoreCount} tidak terjangkau. Tidak ada yang diperbaiki; samakan lewat stok opname.");

        return $mismatchedStoreCount + $unreachableStoreCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
