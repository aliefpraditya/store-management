<?php

namespace App\Enums;

/**
 * What a product picker does with stock. A picker of goods that leave the shelf puts what is out of stock last; a picker of
 * goods that come in (a purchase) only shows the stock, in name order, so an empty shelf is not pushed away.
 */
enum PickerStockMode
{
    case Hidden;
    case Shown;
    case InStockFirst;

    public function isShown(): bool
    {
        return $this !== self::Hidden;
    }

    public function isInStockFirst(): bool
    {
        return $this === self::InStockFirst;
    }
}
