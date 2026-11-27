<?php

namespace App\Enums;

/** Where a price change came from. Only `GoodsReceipt` is written so far; the others are the sources the price screens will use. */
enum PriceHistorySource: string
{
    case Manual = 'manual';
    case GoodsReceipt = 'goods_receipt';
    case Recalculation = 'recalculation';
    case Import = 'import';
    case Migration = 'migration';
}
