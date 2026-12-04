<?php

namespace App\Enums;

/**
 * Where a transfer between two stores stands. `Draft` is only seen when sending stopped halfway; a transfer is `Sent` once the
 * stock has left the sender and `Received` once it has entered the receiver.
 */
enum StockTransferStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Belum selesai dikirim',
            self::Sent => 'Dikirim',
            self::Received => 'Diterima',
            self::Cancelled => 'Dibatalkan',
        };
    }
}
