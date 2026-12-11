<?php

namespace App\Services;

use App\Enums\StoreStatus;
use App\Models\Store;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * What the central dashboard reads from inside the stores. Each store has its own database, so every figure costs a
 * connection to that store: ask only for what the page shows.
 */
class CentralDashboardService
{
    public function __construct(private readonly ShiftRecapService $shiftRecap) {}

    /**
     * How many shifts of the store are counted but wait for someone to decide their cash difference. Such a shift holds
     * its register shut, so it is worth seeing without opening the store. Null when the store has no database to ask
     * yet or its database cannot be reached: one broken store must not take the whole dashboard down.
     */
    public function pendingShiftDifferenceCount(Store $store): ?int
    {
        if ($store->status !== StoreStatus::Active) {
            return null;
        }

        try {
            return $store->run(fn (): int => $this->shiftRecap->pendingDifferenceCount());
        } catch (QueryException $exception) {
            tenancy()->end();
            Log::error('Pending shift differences skipped: store database unreachable.', ['store_code' => $store->code, 'exception' => $exception]);

            return null;
        }
    }
}
