<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Resources\ProductPickerResource;
use App\Models\Category;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The items the page of tinting templates picks from when a mix is changed: a search (`?q=`) finds only the tinting category, the
 * bases and the colorants, and the units a mix already holds (`?units[]=`) bring back their items with the units each can be counted
 * in, even an item that is switched off since. Apart from the till's lookup this needs no open shift, only the right to manage templates.
 */
class TintingTemplateProductController extends Controller
{
    private const RESULT_LIMIT = 20;

    public function __invoke(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->products($request)->map(fn (Product $product): array => ProductPickerResource::make($product)->resolve())->values(),
        ]);
    }

    /**
     * @return Collection<int, Product>
     */
    private function products(Request $request): Collection
    {
        $unitIds = array_map('intval', (array) $request->input('units'));
        $term = $request->string('q')->trim()->toString();

        if ($unitIds === [] && $term === '') {
            return collect();
        }

        return Product::query()
            ->with(['baseUnit', 'productUnits', 'brand'])
            ->when(
                $unitIds !== [],
                fn ($products) => $products->whereHas('productUnits', fn ($units) => $units->whereIn('id', $unitIds)),
                fn ($products) => $products
                    ->where('is_active', true)
                    ->whereHas('category', fn ($category) => $category->where('name', Category::TINTING_NAME))
                    ->search($term)
                    ->orderBy('name')
                    ->limit(self::RESULT_LIMIT),
            )
            ->get();
    }
}
