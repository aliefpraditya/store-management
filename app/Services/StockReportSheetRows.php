<?php

namespace App\Services;

use App\Http\Resources\IdleStockResource;
use App\Http\Resources\MovedProductResource;
use App\Http\Resources\RestockResource;
use App\Http\Resources\StockPositionResource;
use Generator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The tables of the stock report as sheets for a spreadsheet, one per tab, with every product the screen's table would
 * list over all its pages, in the order and under the filters the screen has. Each sheet reads the pages of the same
 * report service the screen uses and turns them into rows through the same resources, so the file and the screen cannot
 * disagree about what is listed or how a figure is worked out; only the page size is the sheet's own. Quantities are in
 * the base unit of the product (the unit is a column), money and quantities are numbers. Must run while the store's
 * tenancy is initialized.
 *
 * A sheet is a generator, as the writer ({@see ReportWorkbook}) wants it: its heading row first, then its rows, and
 * nothing returned since these sheets have no row of totals (quantities of different units add up to nothing).
 *
 * @phpstan-type SheetRow list<string|float|null>
 * @phpstan-type Sheet Generator<int, SheetRow, mixed, null>
 * @phpstan-type PageOf callable(int, int): LengthAwarePaginator
 */
class StockReportSheetRows
{
    /** How many products one read of the report brings in. */
    private const CHUNK_SIZE = 200;

    /**
     * @param  PageOf  $pageOf  Given the page and its size, the page of {@see StockReportService::positionsPage()}.
     * @return array<string, Sheet>
     */
    public function positions(callable $pageOf): array
    {
        return ['Posisi stok' => $this->sheet(
            ['SKU', 'Barang', 'Kategori', 'Merek', 'Satuan', 'Stok minimum', 'Stok jual', 'Dead stock', 'Retur menunggu', 'Harga beli', 'Nilai stok jual'],
            $pageOf,
            StockPositionResource::class,
            fn (array $row): array => [
                $row['sku'], $row['name'], $row['category'], $row['brand'], $row['base_unit'],
                $this->number($row['min_stock']), $this->number($row['sellable_stock']), $this->number($row['dead_stock']), $this->number($row['returns_stock']),
                $this->number($row['cost_price']), $this->number($row['sellable_value']),
            ],
        )];
    }

    /**
     * @param  PageOf  $pageOf  Given the page and its size, the page of {@see RestockReportService::page()}.
     * @return array<string, Sheet>
     */
    public function restock(callable $pageOf): array
    {
        return ['Perputaran' => $this->sheet(
            ['SKU', 'Barang', 'Kategori', 'Merek', 'Satuan', 'Stok jual', 'Stok minimum', 'Terjual', 'Cukup (hari)', 'Perputaran', 'Nilai stok', 'Saran beli', 'Harga beli', 'Biaya saran beli'],
            $pageOf,
            RestockResource::class,
            fn (array $row): array => [
                $row['sku'], $row['name'], $row['category'], $row['brand'], $row['base_unit'],
                $this->number($row['sellable_stock']), $this->number($row['min_stock']), $this->number($row['sold_quantity']),
                $this->number($row['days_left']), $this->number($row['turnover']), $this->number($row['stock_value']),
                $this->number($row['suggested_quantity']), $this->number($row['cost_price']), $this->number($row['suggested_cost']),
            ],
        )];
    }

    /**
     * @param  PageOf  $pageOf  Given the page and its size, the page of {@see IdleStockService::page()}.
     * @return array<string, Sheet>
     */
    public function idle(callable $pageOf): array
    {
        return ['Tidak terjual' => $this->sheet(
            ['SKU', 'Barang', 'Kategori', 'Merek', 'Satuan', 'Stok jual', 'Harga beli', 'Modal tertahan', 'Terakhir terjual', 'Hari lalu'],
            $pageOf,
            IdleStockResource::class,
            fn (array $row): array => [
                $row['sku'], $row['name'], $row['category'], $row['brand'], $row['base_unit'],
                $this->number($row['sellable_stock']), $this->number($row['cost_price']), $this->number($row['stock_value']),
                $row['last_sold_on'] ?? 'Belum pernah', $this->number($row['days_since_sold']),
            ],
        )];
    }

    /**
     * Signed as the ledger is: what was sold is a minus, so the columns add up to the closing quantity.
     *
     * @param  PageOf  $pageOf  Given the page and its size, the page of {@see StockMovementReportService::page()}.
     * @return array<string, Sheet>
     */
    public function movements(callable $pageOf): array
    {
        return ['Pergerakan' => $this->sheet(
            ['SKU', 'Barang', 'Kategori', 'Merek', 'Satuan', 'Awal periode', 'Terjual', 'Void nota', 'Retur', 'Diterima', 'Transfer', 'Opname', 'Akhir periode'],
            $pageOf,
            MovedProductResource::class,
            fn (array $row): array => [
                $row['sku'], $row['name'], $row['category'], $row['brand'], $row['base_unit'],
                $this->number($row['opening_quantity']), $this->number($row['sold_quantity']), $this->number($row['voided_quantity']),
                $this->number($row['returned_quantity']), $this->number($row['received_quantity']), $this->number($row['transferred_quantity']),
                $this->number($row['counted_quantity']), $this->number($row['closing_quantity']),
            ],
        )];
    }

    /**
     * @param  list<string>  $headings
     * @param  PageOf  $pageOf
     * @param  class-string<JsonResource>  $resource
     * @param  callable(array<string, mixed>): SheetRow  $toRow
     * @return Sheet
     */
    private function sheet(array $headings, callable $pageOf, string $resource, callable $toRow): Generator
    {
        yield $headings;

        $page = 1;

        do {
            $paginator = $pageOf($page++, self::CHUNK_SIZE);

            foreach ($resource::collection($paginator->items())->resolve() as $row) {
                yield $toRow($row);
            }
        } while ($paginator->hasMorePages());

        return null;
    }

    /**
     * The figures of a resource are decimal strings (or nothing), so no digit is lost on the way to the screen; a
     * spreadsheet wants numbers.
     */
    private function number(string|int|float|null $figure): ?float
    {
        return $figure === null || $figure === '' ? null : (float) $figure;
    }
}
