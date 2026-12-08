<?php

namespace App\Http\Controllers\Tenant;

use App\Exceptions\StockTransferException;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductPickerResource;
use App\Models\Product;
use App\Models\Store;
use App\Services\StockTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Type-ahead lookup of the items of the store that is being asked for goods, for the request form: the requester picks the
 * giver's own items. With `?with_stock=1` each item carries the giver's raw stock on its sellable shelf, as a hint for choosing.
 * Never the cost price. Needs the permission to ask for goods.
 */
class StockTransferCatalogController extends Controller
{
    public function __invoke(Request $request, int $giverStore, StockTransferService $transfers): JsonResponse
    {
        /** @var Store $store */
        $store = tenant();

        $isWithStock = $request->boolean('with_stock');

        try {
            $products = $transfers->searchGiverCatalog($store, $giverStore, $request->string('q')->toString(), $isWithStock);
        } catch (StockTransferException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json([
            'data' => $products->map(fn (Product $product): array => ProductPickerResource::make($product, $isWithStock)->resolve())->values(),
        ]);
    }
}
