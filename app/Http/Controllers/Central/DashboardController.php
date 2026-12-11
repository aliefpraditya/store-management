<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Http\Resources\StoreCardResource;
use App\Models\Store;
use App\Services\CentralDashboardService;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __invoke(CentralDashboardService $dashboard): Response
    {
        $stores = Store::query()->orderBy('name')->get();

        return Inertia::render('Central/Dashboard', [
            'stores' => $stores->map(fn (Store $store): array => [
                ...StoreCardResource::make($store)->resolve(),
                'pending_shift_differences' => $dashboard->pendingShiftDifferenceCount($store),
            ])->all(),
            'create_store_url' => route('central.stores.create'),
        ]);
    }
}
