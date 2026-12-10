<?php

namespace App\Services;

use App\Models\StockMovement;

/**
 * What the stock rows a transaction has locked hold, kept up to date as the transaction takes goods off them, so a document
 * with many lines of the same product does not lock and read a row again for every line. It lives for one document only:
 * it is built after the rows are locked and thrown away with the transaction.
 */
class StockBalances
{
    /**
     * @param  array<int, string>  $quantities  locked quantity by product id, in the base unit
     */
    public function __construct(private array $quantities) {}

    public function of(int $productId): string
    {
        return $this->quantities[$productId];
    }

    /**
     * Takes over the balance a movement left on its product.
     */
    public function update(int $productId, StockMovement $movement): void
    {
        $this->quantities[$productId] = (string) $movement->balance_after;
    }
}
