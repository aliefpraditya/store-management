<?php

namespace App\Enums;

/**
 * Which price of a unit a history row is about: what the store pays for it or what it sells it for.
 */
enum PriceHistoryType: string
{
    case Purchase = 'purchase';
    case Selling = 'selling';

    public function label(): string
    {
        return match ($this) {
            self::Purchase => 'Harga beli',
            self::Selling => 'Harga jual',
        };
    }

    /**
     * The column of `product_units` that holds this price.
     */
    public function column(): string
    {
        return match ($this) {
            self::Purchase => 'cost_price',
            self::Selling => 'selling_price',
        };
    }
}
