<?php

namespace App\Models;

use App\Enums\PriceHistorySource;
use App\Enums\PriceHistoryType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lives in the store database. One change of a price of a unit, kept for good (rows are only ever added, never changed, so it
 * is not audited itself): what it was, what it became, where the change came from (`source`, and a `note` to say more, such as a
 * bulk change) and who made it. `unit_code` and `user_name` are copies, so a row still reads right after the unit is removed or
 * the user renamed; a purchase price set by a goods receipt is per base unit and has no unit. `reference_*` points at the
 * document that set the price and `user_id` is a central user id (no foreign key across databases).
 */
#[Fillable(['product_id', 'product_unit_id', 'unit_code', 'type', 'old_value', 'new_value', 'source', 'reference_type', 'reference_id', 'user_id', 'user_name', 'note'])]
class PriceHistory extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'type' => PriceHistoryType::class,
            'source' => PriceHistorySource::class,
            'old_value' => 'decimal:2',
            'new_value' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }
}
