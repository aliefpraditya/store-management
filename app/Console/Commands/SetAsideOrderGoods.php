<?php

namespace App\Console\Commands;

use App\Enums\StoreStatus;
use App\Models\Store;
use App\Services\CustomerOrderArrivalService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * Runs {@see CustomerOrderArrivalService::allocateAllWaiting()} for every active store: sets aside, for the customer orders
 * that wait, whatever the stock can serve now. Goods are set aside by themselves as they come in, so this is the net under
 * that: it picks up orders whose goods were already in stock before orders were served automatically, and any arrival
 * whose serving failed after its document was posted. A store whose database cannot be reached does not stop the others.
 */
#[Signature('orders:set-aside')]
#[Description('Sisihkan barang yang sudah ada di stok untuk inden pelanggan yang masih menunggu di semua toko aktif')]
class SetAsideOrderGoods extends Command
{
    public function handle(): int
    {
        $stores = Store::query()->where('status', StoreStatus::Active)->orderBy('name')->get();
        $unreachableStoreCount = 0;

        foreach ($stores as $store) {
            try {
                $store->run(fn () => app(CustomerOrderArrivalService::class)->allocateAllWaiting());
            } catch (QueryException $exception) {
                tenancy()->end();
                Log::error('Setting aside order goods skipped a store: its database is unreachable.', ['store_code' => $store->code, 'exception' => $exception]);
                $this->error("{$store->name} ({$store->code}): database tidak bisa dijangkau, dilewati.");
                $unreachableStoreCount++;
            }
        }

        $this->line("{$stores->count()} toko diperiksa, {$unreachableStoreCount} toko tidak terjangkau.");

        return $unreachableStoreCount > 0 ? self::FAILURE : self::SUCCESS;
    }
}
