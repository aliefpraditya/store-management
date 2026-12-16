<?php

namespace App\Enums;

/**
 * How much of a receipt has been taken back, counting only returns an admin approved (`sales.return_status`).
 */
enum SaleReturnProgress: string
{
    case None = 'none';
    case Partial = 'partial';
    case Full = 'full';

    /** What marks a receipt in the lists; null for a receipt nothing came back from. */
    public function label(): ?string
    {
        return match ($this) {
            self::None => null,
            self::Partial => 'Retur sebagian',
            self::Full => 'Diretur',
        };
    }
}
