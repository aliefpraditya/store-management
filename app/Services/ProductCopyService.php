<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Store;
use App\Models\Unit;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/**
 * Lets a store look through another store's items and start a new item of its own from one of them. Nothing is written
 * here: the item is only saved when the person submits the item form that was filled in.
 */
class ProductCopyService
{
    private const PER_PAGE = 25;

    public function __construct(private readonly StoreCatalogReader $catalog) {}

    /**
     * The other store's items, each flagged `is_existing` when this store already has one with the same name or barcode.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    public function paginate(Store $source, string $term): LengthAwarePaginator
    {
        $products = $this->catalog->paginate($source, $term, self::PER_PAGE);

        $here = Product::query()
            ->whereIn('name', $products->getCollection()->pluck('name'))
            ->orWhereIn('barcode', $products->getCollection()->pluck('barcode')->filter())
            ->get(['name', 'barcode']);
        $namesHere = $here->map(fn (Product $product): string => Str::lower($product->name))->flip();
        $barcodesHere = $here->pluck('barcode')->filter()->flip();

        return $products->through(fn (Product $product): array => [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'category' => $product->category?->name,
            'brand' => $product->brand?->name,
            'base_unit' => $product->base_unit_code,
            'unit_options' => $product->productUnits->map(fn (ProductUnit $unit): array => [
                'id' => $unit->id,
                'code' => $unit->unit_code,
                'conversion_factor' => $unit->conversion_factor,
                'is_sealed_pack' => $unit->is_sealed_pack,
                'cost_price' => $unit->cost_price,
                'selling_price' => $unit->is_sellable ? $unit->selling_price : null,
            ])->values()->all(),
            'stock' => (string) $product->getAttribute('sellable_stock'),
            'intact_packs' => $product->sealedPackUnit() === null ? null : (int) $product->getAttribute('sellable_intact_packs'),
            'is_existing' => $namesHere->has(Str::lower($product->name)) || ($product->barcode !== null && $barcodesHere->has($product->barcode)),
        ]);
    }

    /**
     * What the new item form starts from, in the shape the form takes an item. A category or brand this store does not have
     * yet comes without an id, so saving creates it. A unit this store does not have is left empty and listed in
     * `missing_units`, and a barcode already taken here is left out (`is_barcode_taken`). Null when the item is gone.
     *
     * @return array{store_name: string, missing_units: list<string>, is_barcode_taken: bool, product: array<string, mixed>}|null
     */
    public function prefill(Store $source, int $productId): ?array
    {
        $product = $this->catalog->findForCopy($source, $productId);

        if ($product === null) {
            return null;
        }

        $sourceUnits = $product->productUnits->sortByDesc('is_base')->values();
        $units = Unit::query()->whereIn('code', $sourceUnits->pluck('unit_code'))->get(['code', 'name'])->keyBy('code');
        $isBarcodeTaken = $product->barcode !== null
            && Product::withTrashed()->where(fn ($query) => $query->where('barcode', $product->barcode)->orWhere('sku', $product->barcode))->exists();

        return [
            'store_name' => $source->name,
            'missing_units' => $sourceUnits->pluck('unit_code')->reject(fn (string $code): bool => $units->has($code))->values()->all(),
            'is_barcode_taken' => $isBarcodeTaken,
            'product' => [
                'name' => $product->name,
                'barcode' => $isBarcodeTaken ? null : $product->barcode,
                'category' => $product->category === null ? null : $this->namedHere(Category::class, $product->category->name),
                'brand' => $product->brand === null ? null : $this->namedHere(Brand::class, $product->brand->name),
                'min_stock' => $product->min_stock,
                'is_active' => true,
                'is_cost_plus_vat' => $product->is_cost_plus_vat,
                'units' => $sourceUnits->map(fn (ProductUnit $unit): array => [
                    'id' => null,
                    'unit' => $units->get($unit->unit_code)?->only(['code', 'name']),
                    'conversion_factor' => $unit->conversion_factor,
                    'is_sellable' => $unit->is_sellable,
                    'cost_price' => $unit->cost_price,
                    'selling_price' => $unit->selling_price,
                    'is_default_sale' => $unit->is_default_sale,
                    'is_sealed_pack' => $unit->is_sealed_pack,
                    'is_conversion_confirmed' => $unit->is_conversion_confirmed,
                ])->all(),
            ],
        ];
    }

    /**
     * @param  class-string<Category|Brand>  $model
     * @return array{id: int|null, name: string}
     */
    private function namedHere(string $model, string $name): array
    {
        $record = $model::query()->where('name', $name)->first(['id', 'name']);

        return ['id' => $record?->id, 'name' => $record->name ?? $name];
    }
}
