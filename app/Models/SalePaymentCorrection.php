<?php

namespace App\Models;

use App\Enums\PaymentMethod;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lives in the store database. The record of one change of the method a receipt was paid with: it is the trail of the
 * change, so it is never edited. `corrected_by` is a central user id (no foreign key across databases).
 */
#[Fillable(['sale_id', 'sale_payment_id', 'from_method', 'to_method', 'amount', 'reference_was', 'reason', 'corrected_by', 'corrected_by_name'])]
class SalePaymentCorrection extends Model
{
    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'from_method' => PaymentMethod::class,
            'to_method' => PaymentMethod::class,
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Sale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(Sale::class);
    }
}
