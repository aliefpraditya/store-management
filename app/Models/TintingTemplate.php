<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Lives in the store database. A mix the store sold before, so the cashier can ring it up again without typing the
 * colorants: one colour (`color_code`, the key reports group by) in one base and size, with the colorants it took.
 * Only the composition is kept; `last_price` is a suggestion, because the price always comes from the Nippon system.
 *
 * Not audited: it holds no money the store is accountable for, and the receipts keep what was really sold.
 */
#[Fillable(['color_code', 'color_name', 'base_product_unit_id', 'base_quantity', 'last_price'])]
class TintingTemplate extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'base_quantity' => 'decimal:3',
            'last_price' => 'decimal:2',
        ];
    }

    /**
     * A colour code the way it is stored and grouped by: upper case with no spaces (`1234 ` and `a 12` are `1234` and `A12`).
     */
    public static function normalizeColorCode(string $colorCode): string
    {
        return Str::upper(preg_replace('/\s+/', '', trim($colorCode)));
    }

    /**
     * @return BelongsTo<ProductUnit, $this>
     */
    public function baseProductUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class, 'base_product_unit_id');
    }

    /**
     * @return HasMany<TintingTemplateComponent, $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(TintingTemplateComponent::class);
    }
}
