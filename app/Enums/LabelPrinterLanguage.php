<?php

namespace App\Enums;

/**
 * The command language a label printer is set to understand. Argox printers (such as the CP-2140M) can speak all three and
 * answer only the one that is switched on in the printer itself, so the store must say which.
 */
enum LabelPrinterLanguage: string
{
    case Ppla = 'ppla';
    case Pplb = 'pplb';
    case Pplz = 'pplz';

    public const DEFAULT = self::Pplb;

    public function label(): string
    {
        return match ($this) {
            self::Ppla => 'PPLA',
            self::Pplb => 'PPLB (mirip EPL)',
            self::Pplz => 'PPLZ (mirip ZPL)',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $language): array => ['value' => $language->value, 'label' => $language->label()], self::cases());
    }
}
