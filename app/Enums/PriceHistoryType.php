<?php

namespace App\Enums;

/** Which price of a product a history row is about: what it costs to buy (per base unit) or what a unit sells for. */
enum PriceHistoryType: string
{
    case Purchase = 'purchase';
    case Selling = 'selling';
}
