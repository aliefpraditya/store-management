<?php

namespace App\Enums;

use App\Models\Product;
use App\Services\StockValuationService;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the table of the stock valuation report can be narrowed to: the products worth something that is only an estimate, and
 * the products whose layers do not add up to their stock.
 */
enum StockValuationFilter: string
{
    case Estimated = 'estimated';
    case Mismatched = 'mismatched';

    public function label(): string
    {
        return match ($this) {
            self::Estimated => 'Modal estimasi',
            self::Mismatched => 'Layer tidak cocok',
        };
    }

    /**
     * Narrows products that carry the columns of {@see StockValuationService} (`estimated_value` and `has_mismatch`).
     *
     * @param  Builder<Product>  $products
     */
    public function narrow(Builder $products): void
    {
        match ($this) {
            self::Estimated => $products->where('estimated_value', '>', 0),
            self::Mismatched => $products->where('has_mismatch', true),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $filter): array => ['value' => $filter->value, 'label' => $filter->label()], self::cases());
    }
}
