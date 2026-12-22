<?php

namespace App\Services;

/**
 * The other ways a size in an item name may have been written, so the term typed finds it however the name spells it.
 * Names are not written the same way twice: one and a half inch is "1 1/2", "11/2" or "1-1/2", 1.5 is "1,5" as often as
 * "1.5", and 5 kilos is "5KG" as often as "5 KG".
 *
 * A term is cut into the words that must all be found (any order); each word comes back with every spelling that counts
 * as finding it, the first one being the word as typed. A mixed fraction ("1 1/2") and a quantity ("5 kg") stay one word
 * even when typed with a space, since cut apart their halves would match any name that merely holds a 1 and a 1/2.
 */
final class SearchSpellings
{
    /** Up to two digits of whole inches, so "350 1/2" stays two words (a size and a fraction) rather than one mixed number. */
    private const MIXED_FRACTION_WITH_SPACE = '/(?<![\d\/.,])([1-9]\d?)[\s-]+(\d+\/\d+)(?![\d\/])/';

    /** A whole number and a one-digit numerator typed run together ("11/2"); the split is only a guess, so the word is kept as typed too. */
    private const MIXED_FRACTION_RUN_TOGETHER = '/^([1-9]\d?)([1-9])\/(\d+)$/';

    /** A number and its unit of measure, with or without a space ("200cc", "5 kg"); a unit that starts another word ("1 lem") is not one. */
    private const QUANTITY = '/(?<![\p{L}\d.,\/])(\d+(?:[.,]\d+)?)\s*(liter|ltr|lt|l|mm|cm|kg|gr|cc|ml)(?![\p{L}\d])/iu';

    /** The shop writes a litre in all these ways, so any of them stands for the others. */
    private const LITRE_UNITS = ['l', 'lt', 'ltr', 'liter'];

    /**
     * @return list<non-empty-list<string>> one entry per word; the word is found when any of its spellings is
     */
    public static function ofTerm(string $term): array
    {
        $words = [];

        $rest = (string) preg_replace_callback(self::MIXED_FRACTION_WITH_SPACE, function (array $match) use (&$words): string {
            $words[] = self::mixedFraction($match[1], $match[2]);

            return ' ';
        }, $term);

        $rest = (string) preg_replace_callback(self::QUANTITY, function (array $match) use (&$words): string {
            $words[] = self::quantity($match[0], $match[1], $match[2]);

            return ' ';
        }, $rest);

        foreach (preg_split('/\s+/', $rest, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $words[] = self::spellingsOf($word);
        }

        return $words;
    }

    /**
     * @return non-empty-list<string>
     */
    private static function spellingsOf(string $word): array
    {
        $spellings = [$word];

        if (preg_match(self::MIXED_FRACTION_RUN_TOGETHER, $word, $match) === 1 && (int) $match[2] < (int) $match[3]) {
            array_push($spellings, ...self::mixedFraction($match[1], $match[2].'/'.$match[3]));
        }

        array_push($spellings, ...self::decimalSpellings($word));

        return array_values(array_unique($spellings));
    }

    /**
     * @return non-empty-list<string>
     */
    private static function mixedFraction(string $whole, string $fraction): array
    {
        return ["{$whole} {$fraction}", "{$whole}{$fraction}", "{$whole}-{$fraction}"];
    }

    /**
     * @return non-empty-list<string>
     */
    private static function quantity(string $typed, string $number, string $unit): array
    {
        $unit = strtolower($unit);
        $units = in_array($unit, self::LITRE_UNITS, true) ? self::LITRE_UNITS : [$unit];
        $spellings = [$typed];

        foreach (self::decimalSpellings($number) as $numberSpelling) {
            foreach ($units as $unitSpelling) {
                array_push($spellings, $numberSpelling.$unitSpelling, "{$numberSpelling} {$unitSpelling}");
            }
        }

        return array_values(array_unique($spellings));
    }

    /**
     * The word with its decimal separator as a point and as a comma; the word itself when it has no decimals.
     *
     * @return non-empty-list<string>
     */
    private static function decimalSpellings(string $word): array
    {
        return array_values(array_unique([
            $word,
            (string) preg_replace('/(?<=\d),(?=\d)/', '.', $word),
            (string) preg_replace('/(?<=\d)\.(?=\d)/', ',', $word),
        ]));
    }
}
