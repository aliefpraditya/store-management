<?php

namespace App\Enums;

/**
 * Which way an allocation moves a stock layer: goods taken out of it, or put back into it by a void or a return.
 */
enum StockLayerDirection: string
{
    case Consume = 'consume';
    case Restore = 'restore';
}
