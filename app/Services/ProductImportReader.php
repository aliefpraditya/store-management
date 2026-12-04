<?php

namespace App\Services;

use App\Enums\ProductImportColumn;
use App\Exceptions\ProductImportException;
use DateTimeInterface;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Exception\IOException;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Reads the first sheet of an item import file: the first row holds the headings, every other row is a unit of an item.
 * Every cell comes back as trimmed text, so a SKU or barcode typed as a number is not turned into 8.99E+12, and a row
 * with nothing in it is left out. Rows are numbered as the spreadsheet numbers them, so a problem can be pointed to.
 *
 * @phpstan-type ImportRow array{row: int, cells: array<string, string>}
 */
class ProductImportReader
{
    /** Most item rows one file may hold: the import saves them within one request. */
    public const MAX_ROWS = 1000;

    /**
     * @return list<ImportRow>
     *
     * @throws ProductImportException when the file is not a readable sheet in the template's shape
     */
    public function read(string $path): array
    {
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));

        try {
            $reader->open($path);

            return $this->firstSheetRows($reader);
        } catch (IOException) {
            throw ProductImportException::unreadable();
        } finally {
            $reader->close();
        }
    }

    /**
     * @return list<ImportRow>
     */
    private function firstSheetRows(Reader $reader): array
    {
        $rows = [];
        $columnsByPosition = null;

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $rowNumber => $row) {
                if ($columnsByPosition === null) {
                    $columnsByPosition = $this->columnsByPosition($row);

                    continue;
                }

                $cells = $this->cellsOf($row, $columnsByPosition);

                if (implode('', $cells) === '') {
                    continue;
                }

                if (count($rows) >= self::MAX_ROWS) {
                    throw ProductImportException::tooManyRows(self::MAX_ROWS);
                }

                $rows[] = ['row' => $rowNumber, 'cells' => $cells];
            }

            break;
        }

        if ($columnsByPosition === null || $rows === []) {
            throw ProductImportException::noRows();
        }

        return $rows;
    }

    /**
     * @return array<int, ProductImportColumn> the column each position of the heading row stands for; unknown headings are ignored
     */
    private function columnsByPosition(Row $headingRow): array
    {
        $columnsByPosition = [];

        foreach ($headingRow->toArray() as $position => $heading) {
            $column = ProductImportColumn::fromHeading($this->textOf($heading));

            if ($column !== null) {
                $columnsByPosition[$position] = $column;
            }
        }

        $missingColumns = array_values(array_filter(
            ProductImportColumn::cases(),
            fn (ProductImportColumn $column): bool => $column->isRequired() && ! in_array($column, $columnsByPosition, true),
        ));

        if ($missingColumns !== []) {
            throw ProductImportException::missingColumns($missingColumns);
        }

        return $columnsByPosition;
    }

    /**
     * @param  array<int, ProductImportColumn>  $columnsByPosition
     * @return array<string, string> text by column key, every column of the template present
     */
    private function cellsOf(Row $row, array $columnsByPosition): array
    {
        $cells = array_fill_keys(array_map(fn (ProductImportColumn $column): string => $column->value, ProductImportColumn::cases()), '');
        $values = $row->toArray();

        foreach ($columnsByPosition as $position => $column) {
            $cells[$column->value] = $this->textOf($values[$position] ?? null);
        }

        return $cells;
    }

    private function textOf(mixed $value): string
    {
        return match (true) {
            $value === null => '',
            is_float($value) => rtrim(rtrim(number_format($value, 10, '.', ''), '0'), '.'),
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_scalar($value) => trim((string) $value),
            default => '',
        };
    }
}
