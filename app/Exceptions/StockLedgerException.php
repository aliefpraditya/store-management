<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The stock ledger refused a write that would break its own books. Callers check what they can sell or move before they write,
 * so this is the last line of defence: the surrounding transaction rolls back and nothing is written.
 */
class StockLedgerException extends RuntimeException
{
    public static function notEnoughWholePacks(int $productId, int $warehouseId, int $wholePacks, int $packsTaken): self
    {
        return new self("Kemasan utuh tidak cukup: barang #{$productId} di gudang #{$warehouseId} hanya punya {$wholePacks} kemasan utuh, tetapi diminta {$packsTaken}.");
    }
}
