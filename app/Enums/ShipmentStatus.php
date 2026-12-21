<?php

namespace App\Enums;

/**
 * Where a shipment stands. It is a draft while the packing list is still being written, and shipped once its departure date is
 * filled in; a cancelled one is over. A shipped one becomes received when every one of its containers has an approved goods
 * receipt, and goes back to shipped when one of those receipts is taken back (set by the receiving, like the purchases are).
 */
enum ShipmentStatus: string
{
    case Draft = 'draft';
    case Shipped = 'shipped';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Shipped => 'Dikirim',
            self::Received => 'Diterima',
            self::Cancelled => 'Dibatalkan',
        };
    }

    /** Only a draft can still be changed or cancelled; once shipped its notas are on the way. */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $status): array => ['value' => $status->value, 'label' => $status->label()], self::cases());
    }
}
