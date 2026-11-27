<?php

namespace App\Enums;

/**
 * Where the warehouse's check of one container stands. The clerk writes it as a draft and submits it; whoever may approve then
 * receives it, which puts the good goods on the shelf. A receipt that was approved can still be cancelled (the goods go out
 * again) as long as none of them was sold or moved; a cancelled one is over and lets the container be received again.
 */
enum GoodsReceiptStatus: string
{
    case Draft = 'draft';
    case Submitted = 'submitted';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Submitted => 'Diajukan',
            self::Received => 'Diterima',
            self::Cancelled => 'Dibatalkan',
        };
    }

    /** Only a draft is changed in what was counted. */
    public function isEditable(): bool
    {
        return $this === self::Draft;
    }

    /** A receipt that is not cancelled holds its container: it cannot be received a second time. */
    public function holdsContainer(): bool
    {
        return $this !== self::Cancelled;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $status): array => ['value' => $status->value, 'label' => $status->label()], self::cases());
    }
}
