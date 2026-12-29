<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product as a picker (opname, stock history, transfers) offers it: what identifies it and the units it can be counted
 * in. With `$isWithStock` it also carries the stock on the sellable shelf (`stock`, and `intact_packs` for a product with a
 * sealed pack unit), which needs the product to come from a query with {@see Product::scopeWithStockTotals()}. `$isWithCost`
 * adds the modal for who may compare modals between stores; only ever set it for the open store's own products.
 * Expects `baseUnit`, `productUnits` and `brand` to be loaded.
 *
 * @mixin Product
 */
class ProductPickerResource extends JsonResource
{
    public function __construct(Product $resource, private readonly bool $isWithStock = false, private readonly bool $isWithCost = false)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sku' => $this->sku,
            'name' => $this->name,
            'brand' => $this->brand?->name,
            'base_unit' => $this->baseUnit->code,
            ...($this->isWithCost && EnsureUserCanAccessStore::grants($request, Permission::ProductsCopyFromStore) ? ['cost_price' => $this->cost_price] : []),
            'units' => $this->productUnits->pluck('unit_code')->values(),
            'unit_options' => $this->productUnits->where('is_conversion_confirmed', true)->map(fn (ProductUnit $unit): array => [
                'id' => $unit->id,
                'code' => $unit->unit_code,
                'conversion_factor' => $unit->conversion_factor,
                'is_sealed_pack' => $unit->is_sealed_pack,
            ])->values(),
            ...($this->isWithStock ? [
                'stock' => (string) $this->getAttribute('sellable_stock'),
                'intact_packs' => $this->sealedPackUnit() === null ? null : (int) $this->getAttribute('sellable_intact_packs'),
            ] : []),
        ];
    }
}
