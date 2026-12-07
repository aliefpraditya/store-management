<?php

namespace App\Services;

use App\Enums\PriceHistorySource;
use App\Enums\PriceHistoryType;
use App\Models\PriceHistory;
use App\Models\Product;
use App\Models\ProductUnit;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the history of the prices of a unit. A feature that changes `cost_price` or `selling_price` of an existing unit
 * calls {@see self::recordChangesOf()} right after it saves the unit, inside the same transaction, with its own source; a
 * unit that was just created has no earlier price and is not recorded. The user is the one who is signed in, as the audit
 * trail takes it.
 */
class PriceHistoryService
{
    /** What the note of a row says when the change was one of a bulk price change, which has no source of its own. */
    public const BULK_PRICE_NOTE = 'Ubah harga massal';

    /**
     * Records each of the two prices that the last save of the unit changed.
     */
    public function recordChangesOf(ProductUnit $unit, PriceHistorySource $source, ?string $note = null): void
    {
        if ($unit->wasRecentlyCreated) {
            return;
        }

        $user = Auth::user();

        foreach (PriceHistoryType::cases() as $type) {
            $column = $type->column();

            if (! $unit->wasChanged($column)) {
                continue;
            }

            $oldValue = BigDecimal::of((string) $unit->getPrevious()[$column]);
            $newValue = BigDecimal::of((string) $unit->getRawOriginal($column));

            if ($oldValue->isEqualTo($newValue)) {
                continue;
            }

            PriceHistory::query()->create([
                'product_id' => $unit->product_id,
                'product_unit_id' => $unit->id,
                'unit_code' => $unit->unit_code,
                'type' => $type,
                'old_value' => (string) $oldValue,
                'new_value' => (string) $newValue,
                'source' => $source,
                'user_id' => $user?->getAuthIdentifier(),
                'user_name' => $user?->name,
                'note' => $note,
            ]);
        }
    }

    /**
     * Lets go of a unit that is about to be removed: its rows keep their copy of the unit's code and lose the link, which would
     * otherwise stop the unit from being deleted.
     */
    public function detachUnit(ProductUnit $unit): void
    {
        PriceHistory::query()->where('product_unit_id', $unit->id)->update(['product_unit_id' => null]);
    }

    /**
     * Forgets the history of an item that is deleted for good; what its prices last were stays in the audit trail.
     */
    public function forgetProduct(Product $product): void
    {
        PriceHistory::query()->where('product_id', $product->id)->delete();
    }
}
