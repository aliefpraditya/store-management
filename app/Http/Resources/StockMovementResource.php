<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use App\Enums\StockReferenceType;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Models\StockMovement;
use App\Services\StockHistoryService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the stock history. Expects `product.baseUnit`, `product.productUnits`, `warehouse` and `user` to be loaded and the
 * `document_number` attribute from {@see StockHistoryService}.
 *
 * @mixin StockMovement
 */
class StockMovementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'moved_at' => $this->moved_at->toIso8601String(),
            'user_name' => $this->user?->name,
            'document_number' => $this->getAttribute('document_number'),
            'document_url' => $this->documentUrl($request),
            'type' => $this->type->value,
            'type_label' => $this->type->label(),
            'quantity' => $this->quantity,
            'balance_after' => $this->balance_after,
            'pack_unit' => $this->product->sealedPackUnit()?->unit_code,
            'pack_change' => $this->pack_change,
            'packs_after' => $this->packs_after,
            'note' => $this->note,
            'product' => ['id' => $this->product->id, 'sku' => $this->product->sku, 'name' => $this->product->name],
            'base_unit' => $this->product->baseUnit->code,
            'warehouse' => $this->warehouse->name,
        ];
    }

    /**
     * The page of the document that caused the movement, or null when there is none to open: the movement has no document,
     * the document is gone, or the user may not open that kind of document (a warehouse clerk sees the receipt but not the sale).
     */
    private function documentUrl(Request $request): ?string
    {
        $type = $this->reference_type === null ? null : StockReferenceType::tryFrom($this->reference_type);

        if ($type === null || $this->reference_id === null || $this->getAttribute('document_number') === null) {
            return null;
        }

        $isAllowed = collect($type->viewPermissions())->contains(fn (Permission $permission): bool => EnsureUserCanAccessStore::grants($request, $permission));

        return $isAllowed ? $type->urlOf($this->reference_id) : null;
    }
}
