<?php

namespace App\Exceptions;

use App\Enums\ProductImportColumn;
use Exception;

/**
 * The item import sheet, or one of its rows, cannot be imported. The message is safe to show to an admin.
 */
class ProductImportException extends Exception
{
    public static function unreadable(): self
    {
        return new self('File tidak bisa dibaca. Pakai file .xlsx dari template Mass Insert barang.');
    }

    /**
     * @param  list<ProductImportColumn>  $columns
     */
    public static function missingColumns(array $columns): self
    {
        $headings = implode(', ', array_map(fn (ProductImportColumn $column): string => $column->label(), $columns));

        return new self("Kolom {$headings} tidak ditemukan di baris pertama. Pakai template Mass Insert barang yang terbaru.");
    }

    public static function tooManyRows(int $limit): self
    {
        return new self("File berisi lebih dari {$limit} baris. Bagi menjadi beberapa file.");
    }

    public static function noRows(): self
    {
        return new self('File tidak berisi baris barang.');
    }

    /**
     * A problem of one cell or row, found while the row is read (the planner turns it into a line of the problem list).
     */
    public static function invalidRow(string $problem): self
    {
        return new self($problem);
    }
}
