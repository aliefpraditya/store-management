<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Type-ahead lookup for product pickers (opname, stock history, transfers). With `?with_stock=1` every product also carries
 * the stock it has on the sellable shelf (`stock`, and `intact_packs` for a product with a sealed pack unit), and the
 * ones out of stock come last.
 */
class ProductSearchController extends Controller
{
    public function __invoke(Request $request, ProductService $productService): JsonResponse
    {
        $isWithStock = $request->boolean('with_stock');
        $products = $productService->searchForPicker($request->string('q')->toString(), $isWithStock);

        return response()->json([
            'data' => $products->map(fn (Product $product): array => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'brand' => $product->brand?->name,
                'base_unit' => $product->baseUnit->code,
                'units' => $product->productUnits->pluck('unit_code')->values(),
                'unit_options' => $product->productUnits->where('is_conversion_confirmed', true)->map(fn (ProductUnit $unit): array => [
                    'id' => $unit->id,
                    'code' => $unit->unit_code,
                    'conversion_factor' => $unit->conversion_factor,
                    'is_sealed_pack' => $unit->is_sealed_pack,
                ])->values(),
                ...($isWithStock ? [
                    'stock' => (string) $product->getAttribute('sellable_stock'),
                    'intact_packs' => $product->sealedPackUnit() === null ? null : (int) $product->getAttribute('sellable_intact_packs'),
                ] : []),
            ])->values(),
        ]);
    }
}
