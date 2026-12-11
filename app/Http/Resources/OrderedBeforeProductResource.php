<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\PurchaseItem;
use App\Services\ProductService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product that was ordered from a supplier before, as the purchase form lists it for ordering again: the product as the
 * pickers show it (with its stock) plus the unit, price and date of its latest nota. Expects the item's `purchase` loaded,
 * and the product to come from {@see ProductService::pickerProducts()}.
 *
 * @mixin PurchaseItem
 */
class OrderedBeforeProductResource extends JsonResource
{
    public function __construct(PurchaseItem $resource, private readonly Product $product)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...ProductPickerResource::make($this->product, true)->resolve(),
            'last_unit_code' => $this->unit_code,
            'last_unit_cost' => $this->unit_cost,
            'last_purchased_on' => $this->purchase->purchase_date->toDateString(),
        ];
    }
}
