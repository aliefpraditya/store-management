<?php

namespace App\Services\Concerns;

use App\Services\ReportWorkbook;
use Generator;

/**
 * For a class that turns a report into sheets for {@see ReportWorkbook}: a sheet is a generator that yields its
 * heading row, then its rows, and returns the row of totals that closes it (null for none).
 *
 * @phpstan-type SheetRow list<string|float|null>
 */
trait BuildsSheets
{
    /**
     * @param  list<string>  $headings
     * @param  iterable<list<string|float|null>>  $rows
     * @param  list<string|float|null>|null  $totals
     * @return Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>
     */
    private function sheet(array $headings, iterable $rows, ?array $totals = null): Generator
    {
        yield $headings;

        foreach ($rows as $row) {
            yield $row;
        }

        return $totals;
    }

    /** Money and quantities go into the file as numbers, so a spreadsheet can add them up. */
    private function number(string|int|float|null $value): ?float
    {
        return $value === null ? null : (float) $value;
    }
}
