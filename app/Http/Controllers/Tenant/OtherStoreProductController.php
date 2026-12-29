<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\StoreStatus;
use App\Exceptions\StockTransferException;
use App\Http\Controllers\Controller;
use App\Models\Store;
use App\Services\ProductCopyService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The items of another store, each of which can be copied into a new item of this one.
 */
class OtherStoreProductController extends Controller
{
    public function __invoke(Request $request, ProductCopyService $copies): Response
    {
        $stores = Store::query()->where('status', StoreStatus::Active->value)->whereKeyNot(tenant('id'))->orderBy('name')->get();
        $source = $stores->firstWhere('id', $request->integer('store')) ?? $stores->first();
        $search = $request->string('search')->trim()->limit(100, '')->toString();

        $products = null;
        $errorMessage = null;

        if ($source !== null) {
            try {
                $products = $copies->paginate($source, $search);
            } catch (StockTransferException $exception) {
                $errorMessage = $exception->getMessage();
            }
        }

        return Inertia::render('Tenant/Products/OtherStores', [
            'stores' => $stores->map->only(['id', 'name'])->values(),
            'filters' => ['store' => $source?->id, 'search' => $search],
            'products' => $products,
            'error_message' => $errorMessage,
            'urls' => [
                'index' => route('tenant.products.index', ['tenant' => tenant('code')]),
                'create' => route('tenant.products.create', ['tenant' => tenant('code')]),
            ],
        ]);
    }
}
