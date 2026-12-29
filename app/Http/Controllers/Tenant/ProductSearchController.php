<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\PickerStockMode;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductPickerResource;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Type-ahead lookup for product pickers (opname, stock history, transfers, purchases). With `?with_stock=1` every product
 * also carries the stock it has on the sellable shelf (`stock`, and `intact_packs` for a product with a sealed pack unit),
 * and the ones out of stock come last. With `?stock_info=1` (a purchase) the stock is carried too but the order stays by
 * name. `?limit=` asks for more results than the usual few, up to {@see ProductService::PICKER_MAX_LIMIT}.
 */
class ProductSearchController extends Controller
{
    public function __invoke(Request $request, ProductService $productService): JsonResponse
    {
        $stockMode = match (true) {
            $request->boolean('with_stock') => PickerStockMode::InStockFirst,
            $request->boolean('stock_info') => PickerStockMode::Shown,
            default => PickerStockMode::Hidden,
        };

        $products = $productService->searchForPicker(
            $request->string('q')->toString(),
            $stockMode,
            $request->integer('limit', ProductService::PICKER_LIMIT),
        );

        return response()->json([
            'data' => $products->map(fn (Product $product): array => ProductPickerResource::make($product, $stockMode->isShown(), isWithCost: true)->resolve())->values(),
        ]);
    }
}
