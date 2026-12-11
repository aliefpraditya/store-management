<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductPickerResource;
use App\Models\Product;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Type-ahead lookup for product pickers (opname, stock history, transfers). With `?with_stock=1` every product also carries
 * the stock it has on the sellable shelf (`stock`, and `intact_packs` for a product with a sealed pack unit), and the
 * ones out of stock come last. With `?stock_info=1` (a purchase) the stock is carried too but the order stays by name, and
 * `?limit=` asks for more results than the usual few.
 */
class ProductSearchController extends Controller
{
    public function __invoke(Request $request, ProductService $productService): JsonResponse
    {
        $isInStockFirst = $request->boolean('with_stock');
        $isStockShown = $isInStockFirst || $request->boolean('stock_info');
        $limit = $request->integer('limit', ProductService::PICKER_LIMIT);

        $products = $productService->searchForPicker($request->string('q')->toString(), $isInStockFirst, $isStockShown, $limit);

        return response()->json([
            'data' => $products->map(fn (Product $product): array => ProductPickerResource::make($product, $isStockShown)->resolve())->values(),
        ]);
    }
}
