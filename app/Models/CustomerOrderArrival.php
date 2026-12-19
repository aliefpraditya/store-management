<?php

namespace App\Models;

use App\Enums\StockReferenceType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lives in the store database. Goods that came in and were set aside for one order line, with the document that brought
 * them in (`reference_type` uses the names of {@see StockReferenceType}). It is how a goods receipt or an opname can tell
 * which orders it served.
 */
#[Fillable(['customer_order_item_id', 'quantity', 'reference_type', 'reference_id'])]
class CustomerOrderArrival extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'reference_id' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<CustomerOrderItem, $this>
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(CustomerOrderItem::class, 'customer_order_item_id');
    }
}
