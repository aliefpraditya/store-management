<?php

namespace App\Services;

use App\Enums\ProductConditionFilter;
use App\Http\Resources\ProductListResource;
use App\Models\Product;
use Generator;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * The item list as sheets for a spreadsheet: `Barang`, one row per item as the screen lists it, and `Satuan & Harga`, one row
 * per unit of an item with its conversion and prices, since an item sold by the piece and by the box has a price for each.
 * Both read the pages of the same list the screen shows (see {@see ProductService::paginateProducts()}), under its
 * filters and in its order, so the file and the screen cannot disagree about what is listed. Stock is in the base unit of the
 * item (the unit is a column); money and quantities are numbers. Must run while the store's tenancy is initialized.
 *
 * A sheet is a generator, as the writer ({@see ReportWorkbook}) wants it: its heading row first, then its rows, and nothing
 * returned since neither sheet has a row of totals.
 *
 * @phpstan-type SheetRow list<string|float|null>
 * @phpstan-type Sheet Generator<int, SheetRow, mixed, null>
 * @phpstan-type PageOf callable(int, int): LengthAwarePaginator<int, Product>
 */
class ProductSheetRows
{
    /** How many items one read of the list brings in. */
    private const CHUNK_SIZE = 200;

    /**
     * @param  PageOf  $pageOf  Given the page and its size, the page of {@see ProductService::paginateProducts()}.
     * @return array<string, Sheet>
     */
    public function sheets(callable $pageOf): array
    {
        return [
            'Barang' => $this->productSheet($pageOf),
            'Satuan & Harga' => $this->unitSheet($pageOf),
        ];
    }

    /**
     * @param  PageOf  $pageOf
     * @return Sheet
     */
    private function productSheet(callable $pageOf): Generator
    {
        yield ['SKU', 'Barang', 'Kategori', 'Merek', 'Barcode', 'Satuan', 'Stok minimum', 'Stok jual', 'Dead stock', 'Retur menunggu', 'Harga beli', 'Satuan jual', 'Harga jual', 'Status', 'Kondisi'];

        foreach ($this->products($pageOf) as $product) {
            $row = ProductListResource::make($product)->resolve();

            yield [
                $row['sku'], $row['name'], $row['category'], $row['brand'], $product->barcode, $row['base_unit'],
                $this->number($row['min_stock']), $this->number($row['sellable_stock']), $this->number($row['dead_stock']), $this->number($row['returns_stock']),
                $this->number($row['cost_price']), $row['default_sale']['unit'] ?? null, $this->number($row['default_sale']['price'] ?? null),
                $row['is_active'] ? 'Aktif' : 'Nonaktif',
                ($row['is_damaged_goods'] ? ProductConditionFilter::DamagedGoods : ProductConditionFilter::Normal)->label(),
            ];
        }

        return null;
    }

    /**
     * A unit that is not sold has no selling price to show: what is stored for it is not a price anyone asks.
     *
     * @param  PageOf  $pageOf
     * @return Sheet
     */
    private function unitSheet(callable $pageOf): Generator
    {
        yield ['SKU', 'Barang', 'Satuan', 'Isi (satuan dasar)', 'Harga beli', 'Harga jual', 'Dijual'];

        foreach ($this->products($pageOf) as $product) {
            foreach ($product->productUnits as $productUnit) {
                yield [
                    $product->sku, $product->name, $productUnit->unit_code, $this->number($productUnit->conversion_factor),
                    $this->number($productUnit->cost_price), $productUnit->is_sellable ? $this->number($productUnit->selling_price) : null,
                    $productUnit->is_sellable ? 'Ya' : 'Tidak',
                ];
            }
        }

        return null;
    }

    /**
     * Every item of the list, page after page.
     *
     * @param  PageOf  $pageOf
     * @return Generator<int, Product>
     */
    private function products(callable $pageOf): Generator
    {
        $page = 1;

        do {
            $paginator = $pageOf($page++, self::CHUNK_SIZE);

            yield from $paginator->items();
        } while ($paginator->hasMorePages());
    }

    /**
     * Figures come as decimal strings (or nothing), so no digit is lost on the way to the screen; a spreadsheet wants numbers.
     */
    private function number(string|int|float|null $figure): ?float
    {
        return $figure === null || $figure === '' ? null : (float) $figure;
    }
}
