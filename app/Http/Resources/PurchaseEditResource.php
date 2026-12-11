<?php

namespace App\Http\Resources;

use App\Models\Product;
use App\Models\Purchase;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A purchase for its edit form: like {@see PurchaseResource}, but each line's product comes as the pickers show it (its
 * units and its current stock), so the form can show the stock beside the quantity. Expects the same relations as
 * {@see PurchaseResource}.
 */
class PurchaseEditResource extends PurchaseResource
{
    /**
     * @param  Collection<int, Product>  $productsById  the products of the lines, with their stock, keyed by id
     */
    public function __construct(Purchase $resource, private readonly Collection $productsById)
    {
        parent::__construct($resource);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $purchase = parent::toArray($request);

        $purchase['items'] = collect($purchase['items'])
            ->map(fn (array $lineRow): array => [...$lineRow, 'product' => ProductPickerResource::make($this->productsById->get($lineRow['product']['id']), true)->resolve()])
            ->values()
            ->all();

        return $purchase;
    }
}
