<?php

namespace App\Enums;

/**
 * Where a transfer between two stores stands. The store that needs goods `Requested` them; the store that has them
 * `Prepared` the request (checked what it can give) and `Sent` it, which is when its stock goes down; the requester
 * `Received` it, which is when its own stock goes up. A request ends `Cancelled` by its requester, or `Rejected` by the giver.
 */
enum StockTransferStatus: string
{
    case Requested = 'requested';
    case Prepared = 'prepared';
    case Sent = 'sent';
    case Received = 'received';
    case Cancelled = 'cancelled';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Requested => 'Diminta',
            self::Prepared => 'Disiapkan',
            self::Sent => 'Dikirim',
            self::Received => 'Diterima',
            self::Cancelled => 'Dibatalkan',
            self::Rejected => 'Ditolak',
        };
    }

    /**
     * Whether the giver can still turn the request down: before any goods have left its shelf.
     */
    public function canBeRejected(): bool
    {
        return in_array($this, [self::Requested, self::Prepared], true);
    }
}
