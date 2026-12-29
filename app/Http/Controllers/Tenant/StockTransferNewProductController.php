<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\NewTransferProductRequest;
use App\Http\Resources\ProductPickerResource;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;

/**
 * Makes an item of this store for a substitute that came by transfer and has no item here yet, and answers it as a picker
 * shows it so the receiving form can pick it at once. Needs the permission to receive transfers and the one to manage items.
 */
class StockTransferNewProductController extends Controller
{
    public function __invoke(NewTransferProductRequest $request, ProductService $products): JsonResponse
    {
        $product = $products->createWithBaseUnit($request->validated())->load(['baseUnit', 'productUnits', 'brand']);

        return response()->json(['data' => ProductPickerResource::make($product, isWithCost: true)->resolve()], 201);
    }
}
