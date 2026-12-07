<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\PriceHistoryType;
use App\Http\Controllers\Controller;
use App\Http\Resources\PriceHistoryResource;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\ProductUnit;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The price history of one item: what each unit costs and sells for now, and every change of its purchase or selling price,
 * newest first, one tab per price. For whoever manages items.
 */
class ProductPriceHistoryController extends Controller
{
    private const PER_PAGE = 25;

    public function __invoke(Request $request, Product $product): Response
    {
        $type = PriceHistoryType::tryFrom($request->string('type')->toString()) ?? PriceHistoryType::Selling;

        $histories = PriceHistory::query()
            ->where('product_id', $product->id)
            ->where('type', $type->value)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString()
            ->through(fn (PriceHistory $history): array => PriceHistoryResource::make($history)->resolve());

        $product->load(['category', 'brand', 'productUnits']);

        return Inertia::render('Tenant/Products/PriceHistory', [
            'product' => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'category' => $product->category->name,
                'brand' => $product->brand?->name,
                'base_unit' => $product->base_unit_code,
                'units' => $product->productUnits->map(fn (ProductUnit $unit): array => [
                    'id' => $unit->id,
                    'unit_code' => $unit->unit_code,
                    'cost_price' => $unit->cost_price,
                    'selling_price' => $unit->selling_price,
                    'margin_percent' => $this->marginPercent($unit),
                ])->values()->all(),
            ],
            'type' => $type->value,
            'types' => collect(PriceHistoryType::cases())->map(fn (PriceHistoryType $case): array => ['value' => $case->value, 'label' => $case->label()])->all(),
            'histories' => $histories,
            'urls' => [
                'index' => route('tenant.products.index', ['tenant' => tenant('code')]),
                'edit' => route('tenant.products.edit', ['tenant' => tenant('code'), 'product' => $product->id]),
            ],
        ]);
    }

    /**
     * The profit as a share of the selling price, `(price - cost) / price`, to one decimal; null while the unit has no selling price.
     */
    private function marginPercent(ProductUnit $unit): ?string
    {
        $price = BigDecimal::of($unit->selling_price);

        if ($price->isZero()) {
            return null;
        }

        return (string) $price->minus($unit->cost_price)->multipliedBy(100)->dividedBy($price, 1, RoundingMode::HalfUp);
    }
}
