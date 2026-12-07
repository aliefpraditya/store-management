<?php

namespace App\Services;

use App\Models\StockTransfer;
use App\Models\Store;
use Carbon\CarbonInterface;

/**
 * Hands out transfer numbers such as TRF/MB/2612/0003: the requesting store's receipt prefix (the store that starts the
 * document), year-month, and a running number that restarts every month for that store. They live in the central database,
 * because a transfer does, so the store's own `document_sequences` cannot hand them out. Numbers are never reused, even if the
 * transfer is cancelled.
 */
class StockTransferNumberGenerator
{
    private const SEQUENCES_TABLE = 'stock_transfer_sequences';

    /**
     * Must run inside the caller's central transaction so a rolled-back transfer does not skip a number.
     */
    public function next(Store $requester, CarbonInterface $date): string
    {
        $central = (new StockTransfer)->getConnection();
        $period = $date->format('ym');
        $sequenceKey = ['store_id' => $requester->id, 'period' => $period];

        $sequenceQuery = $central->table(self::SEQUENCES_TABLE)->where($sequenceKey);
        $currentNumber = (clone $sequenceQuery)->lockForUpdate()->value('last_number');

        if ($currentNumber === null) {
            $central->table(self::SEQUENCES_TABLE)->insertOrIgnore([...$sequenceKey, 'last_number' => 0]);
            $currentNumber = (clone $sequenceQuery)->lockForUpdate()->value('last_number');
        }

        $nextNumber = (int) $currentNumber + 1;
        $sequenceQuery->update(['last_number' => $nextNumber]);

        return implode('/', ['TRF', $requester->receipt_prefix, $period, sprintf('%04d', $nextNumber)]);
    }
}
