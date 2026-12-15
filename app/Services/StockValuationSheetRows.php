<?php

namespace App\Services;

use App\Http\Resources\StockValuationResource;
use App\Services\Concerns\BuildsSheets;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * The stock valuation report as sheets for a spreadsheet: the headline figures of the whole store, and a row per product with the
 * worth of its layers and a row of totals. The product rows are the pages of {@see StockValuationService::productsPage()} turned into
 * rows through the same resource the screen uses, in the order and under the filters the screen has, so the file and the screen cannot
 * disagree; only the page size is the sheet's own. The layers behind one product stay on its page, since the layers of every product
 * would make a file no one reads. Must run while the store's tenancy is initialized.
 */
class StockValuationSheetRows
{
    use BuildsSheets;

    /** How many products one read of the report brings in. */
    private const CHUNK_SIZE = 200;

    /**
     * @param  string  $day  The day the worth is of (`YYYY-MM-DD`): today, or the past day asked for; written on the summary so a file passed on says which day it is.
     * @param  array{total_value: string, purchase_value: string, freight_value: string, estimated_value: string, sellable_value: string, dead_stock_value: string, returns_value: string, products_count: int, layers_count: int, mismatched_products_count: int}  $summary  See {@see StockValuationService::summary()}.
     * @param  callable(int, int): LengthAwarePaginator  $pageOf  Given the page and its size, the page of {@see StockValuationService::productsPage()}.
     * @return array<string, Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>
     */
    public function sheets(string $day, array $summary, callable $pageOf): array
    {
        return [
            'Ringkasan' => $this->sheet(['Keterangan', 'Nilai'], [
                ['Posisi akhir hari', $day],
                ['Nilai persediaan', $this->number($summary['total_value'])],
                ['Harga beli', $this->number($summary['purchase_value'])],
                ['Ongkos kirim', $this->number($summary['freight_value'])],
                ['Modal estimasi (bagian dari nilai persediaan)', $this->number($summary['estimated_value'])],
                ['Stok jual', $this->number($summary['sellable_value'])],
                ['Dead stock', $this->number($summary['dead_stock_value'])],
                ['Retur menunggu diperiksa', $this->number($summary['returns_value'])],
                ['Jumlah barang', $this->number($summary['products_count'])],
                ['Jumlah layer', $this->number($summary['layers_count'])],
                ['Barang dengan layer tidak cocok', $this->number($summary['mismatched_products_count'])],
            ]),
            'Per barang' => $this->productsSheet($pageOf),
        ];
    }

    /**
     * Quantities are in the base unit of the product (the unit is a column) and so are not added up; the worth is.
     *
     * @param  callable(int, int): LengthAwarePaginator  $pageOf
     * @return Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>
     */
    private function productsSheet(callable $pageOf): Generator
    {
        yield ['SKU', 'Barang', 'Kategori', 'Satuan', 'Isi layer', 'Stok', 'Modal rata-rata', 'Nilai', 'Layer tertua', 'Sebagian estimasi', 'Layer tidak cocok'];

        $totalValue = BigDecimal::zero();
        $page = 1;

        do {
            $paginator = $pageOf($page++, self::CHUNK_SIZE);

            foreach (StockValuationResource::collection($paginator->items())->resolve() as $row) {
                $totalValue = $totalValue->plus($row['layer_value']);

                yield [
                    $row['sku'], $row['name'], $row['category'], $row['base_unit'],
                    $this->number($row['layer_quantity']), $this->number($row['stock_quantity']), $this->number($row['average_cost']), $this->number($row['layer_value']),
                    $row['oldest_entered_at'] === null ? null : CarbonImmutable::parse($row['oldest_entered_at'])->toDateString(),
                    $row['is_cost_estimated'] ? 'Ya' : null,
                    $row['has_mismatch'] ? 'Ya' : null,
                ];
            }
        } while ($paginator->hasMorePages());

        return ['Jumlah', null, null, null, null, null, null, $this->number((string) $totalValue), null, null, null];
    }
}
