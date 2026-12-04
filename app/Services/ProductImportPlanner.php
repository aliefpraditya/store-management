<?php

namespace App\Services;

use App\Enums\ProductImportColumn;
use App\Exceptions\ProductImportException;
use App\Http\Requests\Tenant\SaveProductRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\Unit;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Str;

/**
 * Works out what an item import file would do, without writing anything: which items are ready to be created, which SKUs
 * the store already has (left alone), and what is wrong with the rest, each problem pointing at its spreadsheet row.
 *
 * The rows of one SKU are one item; the first of them is the base unit and carries the item columns. An item with any
 * problem is left out whole, since half an item (a unit missing) would sell wrong. The rules are those of the item form
 * ({@see SaveProductRequest}): limits, unique SKU and barcode, a scan code that is not another
 * item's SKU, units that exist, one default unit for the till.
 *
 * A row reports at most one problem about the item and one about its unit, the way a form shows one error at a time; the
 * rest shows once it is fixed and the file is checked again.
 *
 * @phpstan-import-type ImportRow from ProductImportReader
 * @phpstan-import-type ProductInput from ProductService
 *
 * @phpstan-type ImportProblem array{row: int, sku: string, message: string}
 * @phpstan-type ReadyItem array{sku: string, name: string, category: string, brand: string|null, unit_codes: list<string>, input: ProductInput}
 * @phpstan-type ImportPlan array{ready: list<ReadyItem>, existing_skus: list<string>, invalid_count: int, problems: list<ImportProblem>}
 */
class ProductImportPlanner
{
    private const MAX_PRICE = '9999999999999';

    private const MAX_QUANTITY = '999999999999';

    private const MAX_SKU_LENGTH = 64;

    private const MAX_NAME_LENGTH = 255;

    /**
     * @param  list<ImportRow>  $rows
     * @return ImportPlan
     */
    public function plan(array $rows): array
    {
        $lookups = $this->lookups($rows);
        $plan = ['ready' => [], 'existing_skus' => [], 'invalid_count' => 0, 'problems' => []];

        foreach ($this->groupedBySku($rows) as $skuKey => $itemRows) {
            if ($skuKey === '') {
                $plan['invalid_count'] += count($itemRows);
                $plan['problems'] = [...$plan['problems'], ...$this->blankSkuProblems($itemRows)];

                continue;
            }

            if (isset($lookups['existing_skus'][$skuKey])) {
                $plan['existing_skus'][] = $itemRows[0]['cells'][ProductImportColumn::Sku->value];

                continue;
            }

            $outcome = $this->planItem($itemRows, $lookups);

            if ($outcome['problems'] !== []) {
                $plan = $this->withProblems($plan, $outcome['problems']);

                continue;
            }

            $plan['ready'][] = $outcome['item'];
            $lookups = $this->withClaimedCodes($lookups, $outcome['item']);
        }

        return $plan;
    }

    /**
     * @param  ImportPlan  $plan
     * @param  list<ImportProblem>  $problems  of one invalid item
     * @return ImportPlan
     */
    private function withProblems(array $plan, array $problems): array
    {
        $plan['invalid_count']++;
        $plan['problems'] = [...$plan['problems'], ...$problems];

        return $plan;
    }

    /**
     * @param  list<ImportRow>  $rows
     * @return array{existing_skus: array<string, true>, existing_barcodes: array<string, true>, units: array<string, true>, file_skus: array<string, true>, claimed_barcodes: array<string, string>}
     */
    private function lookups(array $rows): array
    {
        $fileSkus = [];

        foreach ($rows as $row) {
            $fileSkus[$this->key($row['cells'][ProductImportColumn::Sku->value])] = true;
        }

        return [
            'existing_skus' => $this->keyed(Product::withTrashed()->pluck('sku')->all()),
            'existing_barcodes' => $this->keyed(Product::withTrashed()->whereNotNull('barcode')->pluck('barcode')->all()),
            'units' => $this->keyed(Unit::query()->pluck('code')->all()),
            'file_skus' => $fileSkus,
            'claimed_barcodes' => [],
        ];
    }

    /**
     * @param  list<string>  $values
     * @return array<string, true>
     */
    private function keyed(array $values): array
    {
        return array_fill_keys(array_map(fn (string $value): string => $this->key($value), $values), true);
    }

    private function key(string $code): string
    {
        return Str::lower(trim($code));
    }

    /**
     * @param  list<ImportRow>  $rows
     * @return array<string, list<ImportRow>> the rows of each SKU (lower case), in the order the SKUs first appear
     */
    private function groupedBySku(array $rows): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $groups[$this->key($row['cells'][ProductImportColumn::Sku->value])][] = $row;
        }

        return $groups;
    }

    /**
     * @param  list<ImportRow>  $rows
     * @return list<ImportProblem>
     */
    private function blankSkuProblems(array $rows): array
    {
        return array_map(fn (array $row): array => ['row' => $row['row'], 'sku' => '', 'message' => 'SKU belum diisi.'], $rows);
    }

    /**
     * @param  list<ImportRow>  $rows  the rows of one SKU
     * @param  array<string, mixed>  $lookups
     * @return array{item: ReadyItem|null, problems: list<ImportProblem>}
     */
    private function planItem(array $rows, array $lookups): array
    {
        $firstRow = $rows[0];
        $sku = $firstRow['cells'][ProductImportColumn::Sku->value];
        $problems = [];
        $item = null;

        try {
            $item = $this->itemFields($firstRow, $lookups);
        } catch (ProductImportException $exception) {
            $problems[] = $this->problem($firstRow, $exception->getMessage());
        }

        $unitRows = [];

        foreach ($rows as $index => $row) {
            try {
                $unitRows[] = $this->unitFields($row, $index === 0, $lookups);
                $problems = [...$problems, ...$this->continuationConflicts($row, $firstRow, $index)];
            } catch (ProductImportException $exception) {
                $problems[] = $this->problem($row, $exception->getMessage());
            }
        }

        if ($problems !== [] || $item === null) {
            return ['item' => null, 'problems' => $problems];
        }

        $problems = $this->unitSetProblems($rows, $unitRows, $item['category']);

        if ($problems !== []) {
            return ['item' => null, 'problems' => $problems];
        }

        return ['item' => $this->readyItem($sku, $item, $this->withCosts($unitRows)), 'problems' => []];
    }

    /**
     * @param  ImportRow  $row
     * @param  array<string, mixed>  $lookups
     * @return array{name: string, category: string, brand: string|null, barcode: string|null, min_stock: string, is_active: bool}
     *
     * @throws ProductImportException
     */
    private function itemFields(array $row, array $lookups): array
    {
        $cells = $row['cells'];
        $sku = $cells[ProductImportColumn::Sku->value];
        $barcode = $cells[ProductImportColumn::Barcode->value];

        $this->assertLength($sku, self::MAX_SKU_LENGTH, ProductImportColumn::Sku);
        $this->assertLength($cells[ProductImportColumn::Name->value], self::MAX_NAME_LENGTH, ProductImportColumn::Name);
        $this->assertLength($cells[ProductImportColumn::Category->value], self::MAX_NAME_LENGTH, ProductImportColumn::Category);
        $this->assertLength($cells[ProductImportColumn::Brand->value], self::MAX_NAME_LENGTH, ProductImportColumn::Brand);
        $this->assertLength($barcode, self::MAX_SKU_LENGTH, ProductImportColumn::Barcode);

        foreach ([ProductImportColumn::Name, ProductImportColumn::Category] as $column) {
            if ($cells[$column->value] === '') {
                throw ProductImportException::invalidRow("{$column->label()} belum diisi.");
            }
        }

        $this->assertScanCodesDoNotClash($sku, $barcode, $lookups);

        return [
            'name' => $cells[ProductImportColumn::Name->value],
            'category' => $cells[ProductImportColumn::Category->value],
            'brand' => $cells[ProductImportColumn::Brand->value] === '' ? null : $cells[ProductImportColumn::Brand->value],
            'barcode' => $barcode === '' ? null : $barcode,
            'min_stock' => $this->decimalOf($cells[ProductImportColumn::MinStock->value], ProductImportColumn::MinStock, 3, self::MAX_QUANTITY) ?? '0',
            'is_active' => $this->isActiveOf($cells[ProductImportColumn::Status->value]),
        ];
    }

    /**
     * The till finds an item by barcode or SKU, so a barcode may not be any other item's SKU, nor a SKU another item's
     * barcode, nor a barcode two items share; a file's own items count as well as the store's.
     *
     * @param  array<string, mixed>  $lookups
     *
     * @throws ProductImportException
     */
    private function assertScanCodesDoNotClash(string $sku, string $barcode, array $lookups): void
    {
        $skuKey = $this->key($sku);
        $barcodeKey = $this->key($barcode);

        if (isset($lookups['existing_barcodes'][$skuKey])) {
            throw ProductImportException::invalidRow('SKU ini sudah dipakai sebagai barcode barang lain.');
        }

        if ($barcodeKey === '') {
            return;
        }

        if (isset($lookups['existing_barcodes'][$barcodeKey]) || isset($lookups['claimed_barcodes'][$barcodeKey])) {
            throw ProductImportException::invalidRow('Barcode ini sudah dipakai barang lain.');
        }

        $isSkuOfAnotherItem = $barcodeKey !== $skuKey && (isset($lookups['existing_skus'][$barcodeKey]) || isset($lookups['file_skus'][$barcodeKey]));

        if ($isSkuOfAnotherItem) {
            throw ProductImportException::invalidRow('Barcode ini sudah dipakai sebagai SKU barang lain.');
        }
    }

    /**
     * @param  ImportRow  $row
     * @param  array<string, mixed>  $lookups
     * @return array{unit_code: string, conversion_factor: string, cost_price: string|null, selling_price: string|null, is_sellable: bool}
     *
     * @throws ProductImportException
     */
    private function unitFields(array $row, bool $isBaseUnit, array $lookups): array
    {
        $cells = $row['cells'];
        $unitCode = Unit::normalizeCode($cells[ProductImportColumn::Unit->value]);

        if ($unitCode === '') {
            throw ProductImportException::invalidRow('Satuan belum diisi.');
        }

        if (! isset($lookups['units'][$this->key($unitCode)])) {
            throw ProductImportException::invalidRow("Satuan {$unitCode} belum terdaftar. Tambahkan dulu lewat Tambah Satuan.");
        }

        return [
            'unit_code' => $unitCode,
            'conversion_factor' => $this->conversionFactorOf($cells[ProductImportColumn::ConversionFactor->value], $isBaseUnit),
            'cost_price' => $this->decimalOf($cells[ProductImportColumn::CostPrice->value], ProductImportColumn::CostPrice, 2, self::MAX_PRICE),
            'selling_price' => $this->decimalOf($cells[ProductImportColumn::SellingPrice->value], ProductImportColumn::SellingPrice, 2, self::MAX_PRICE),
            'is_sellable' => $this->isSellableOf($cells[ProductImportColumn::IsSellable->value]),
        ];
    }

    /**
     * The base unit holds 1 of itself, so its cell is empty or 1. A further unit needs the content: 0 is nonsense and 1
     * would be a second unit of the same size, almost surely a typo.
     *
     * @throws ProductImportException
     */
    private function conversionFactorOf(string $text, bool $isBaseUnit): string
    {
        $factor = $this->decimalOf($text, ProductImportColumn::ConversionFactor, 3, self::MAX_QUANTITY);

        if ($isBaseUnit) {
            if ($factor !== null && BigDecimal::of($factor)->compareTo(1) !== 0) {
                throw ProductImportException::invalidRow('Baris pertama tiap SKU adalah satuan dasar: kolom Konversi dikosongkan atau diisi 1.');
            }

            return '1';
        }

        if ($factor === null) {
            throw ProductImportException::invalidRow('Konversi belum diisi untuk satuan tambahan.');
        }

        if (BigDecimal::of($factor)->compareTo(0) <= 0 || BigDecimal::of($factor)->compareTo(1) === 0) {
            throw ProductImportException::invalidRow('Konversi satuan tambahan harus lebih dari 0 dan bukan 1.');
        }

        return $factor;
    }

    /**
     * A later row of a SKU only adds a unit, so what it says of the item must agree with the first row (or be left empty).
     *
     * @param  ImportRow  $row
     * @param  ImportRow  $firstRow
     * @return list<ImportProblem>
     */
    private function continuationConflicts(array $row, array $firstRow, int $index): array
    {
        if ($index === 0) {
            return [];
        }

        foreach (ProductImportColumn::cases() as $column) {
            $text = $row['cells'][$column->value];

            if ($column->isItemLevel() && $text !== '' && $this->key($text) !== $this->key($firstRow['cells'][$column->value])) {
                return [$this->problem($row, "{$column->label()} berbeda dari baris {$firstRow['row']}. Isi kolom barang hanya di baris pertama SKU ini.")];
            }
        }

        return [];
    }

    /**
     * Each unit once; and unless the item is in the mixed paint category (never sold on its own), at least one unit sold and
     * a selling price on every unit sold, since a price left empty would sell the item for nothing.
     *
     * @param  list<ImportRow>  $rows
     * @param  list<array{unit_code: string, conversion_factor: string, cost_price: string|null, selling_price: string|null, is_sellable: bool}>  $unitRows
     * @return list<ImportProblem>
     */
    private function unitSetProblems(array $rows, array $unitRows, string $categoryName): array
    {
        $problems = [];
        $seenUnits = [];

        foreach ($unitRows as $index => $unitRow) {
            if (isset($seenUnits[$unitRow['unit_code']])) {
                $problems[] = $this->problem($rows[$index], "Satuan {$unitRow['unit_code']} sudah dipakai di baris {$seenUnits[$unitRow['unit_code']]}.");
            }

            $seenUnits[$unitRow['unit_code']] ??= $rows[$index]['row'];
        }

        if (Category::isMixedPaintName($categoryName)) {
            return $problems;
        }

        if (! collect($unitRows)->contains('is_sellable', true)) {
            $problems[] = $this->problem($rows[0], 'Minimal satu satuan harus dijual (kolom Dijual).');
        }

        foreach ($unitRows as $index => $unitRow) {
            if ($unitRow['is_sellable'] && $unitRow['selling_price'] === null) {
                $problems[] = $this->problem($rows[$index], 'Harga Jual belum diisi untuk satuan yang dijual.');
            }
        }

        return $problems;
    }

    /**
     * A further unit without a purchase price costs the base unit's price times its content.
     *
     * @param  list<array{unit_code: string, conversion_factor: string, cost_price: string|null, selling_price: string|null, is_sellable: bool}>  $unitRows
     * @return list<array{unit_code: string, conversion_factor: string, cost_price: string, selling_price: string, is_sellable: bool}>
     */
    private function withCosts(array $unitRows): array
    {
        $baseCost = BigDecimal::of($unitRows[0]['cost_price'] ?? '0');

        return array_map(fn (array $unitRow): array => [
            ...$unitRow,
            'cost_price' => $unitRow['cost_price'] ?? (string) $baseCost->multipliedBy($unitRow['conversion_factor'])->toScale(2, RoundingMode::HalfUp),
            'selling_price' => $unitRow['selling_price'] ?? '0',
        ], $unitRows);
    }

    /**
     * @param  array{name: string, category: string, brand: string|null, barcode: string|null, min_stock: string, is_active: bool}  $item
     * @param  list<array{unit_code: string, conversion_factor: string, cost_price: string, selling_price: string, is_sellable: bool}>  $unitRows
     * @return ReadyItem
     */
    private function readyItem(string $sku, array $item, array $unitRows): array
    {
        $defaultIndex = $unitRows[0]['is_sellable'] ? 0 : (int) collect($unitRows)->search(fn (array $unitRow): bool => $unitRow['is_sellable']);

        return [
            'sku' => $sku,
            'name' => $item['name'],
            'category' => $item['category'],
            'brand' => $item['brand'],
            'unit_codes' => array_column($unitRows, 'unit_code'),
            'input' => [
                'sku' => $sku,
                'name' => $item['name'],
                'barcode' => $item['barcode'],
                'category' => ['name' => $item['category']],
                'brand' => $item['brand'] === null ? null : ['name' => $item['brand']],
                'min_stock' => $item['min_stock'],
                'is_active' => $item['is_active'],
                'units' => array_map(fn (array $unitRow, int $index): array => [
                    'unit' => ['code' => $unitRow['unit_code']],
                    'conversion_factor' => $unitRow['conversion_factor'],
                    'is_sellable' => $unitRow['is_sellable'],
                    'cost_price' => $unitRow['cost_price'],
                    'selling_price' => $unitRow['selling_price'],
                    'is_default_sale' => $index === $defaultIndex,
                ], $unitRows, array_keys($unitRows)),
            ],
        ];
    }

    /**
     * Once an item is ready its barcode and SKU are taken, so a later item of the same file cannot use them.
     *
     * @param  array<string, mixed>  $lookups
     * @param  ReadyItem  $item
     * @return array<string, mixed>
     */
    private function withClaimedCodes(array $lookups, array $item): array
    {
        if (filled($item['input']['barcode'])) {
            $lookups['claimed_barcodes'][$this->key($item['input']['barcode'])] = $item['sku'];
        }

        return $lookups;
    }

    /**
     * @param  ImportRow  $row
     * @return ImportProblem
     */
    private function problem(array $row, string $message): array
    {
        return ['row' => $row['row'], 'sku' => $row['cells'][ProductImportColumn::Sku->value], 'message' => $message];
    }

    /**
     * @throws ProductImportException
     */
    private function assertLength(string $text, int $limit, ProductImportColumn $column): void
    {
        if (mb_strlen($text) > $limit) {
            throw ProductImportException::invalidRow("{$column->label()} terlalu panjang (maksimal {$limit} karakter).");
        }
    }

    /**
     * @throws ProductImportException
     */
    private function isActiveOf(string $text): bool
    {
        return match ($this->key($text)) {
            '', 'aktif' => true,
            'nonaktif' => false,
            default => throw ProductImportException::invalidRow('Status harus Aktif atau Nonaktif.'),
        };
    }

    /**
     * @throws ProductImportException
     */
    private function isSellableOf(string $text): bool
    {
        return match ($this->key($text)) {
            '', 'ya' => true,
            'tidak' => false,
            default => throw ProductImportException::invalidRow('Dijual harus Ya atau Tidak.'),
        };
    }

    /**
     * A plain number, with a comma or a dot as the decimal mark; a thousands separator or "Rp" is refused because "12.500"
     * could be twelve and a half or twelve thousand five hundred.
     *
     * @return string|null the number as a plain decimal string, null for an empty cell
     *
     * @throws ProductImportException
     */
    private function decimalOf(string $text, ProductImportColumn $column, int $maxDecimals, string $max): ?string
    {
        if ($text === '') {
            return null;
        }

        $number = str_contains($text, '.') ? $text : str_replace(',', '.', $text);

        if (! preg_match('/^\d+(\.\d+)?$/', $number) || preg_match('/^\d{1,3}(\.\d{3})+$/', $number)) {
            throw ProductImportException::invalidRow("{$column->label()} harus berupa angka biasa: tanpa titik ribuan atau Rp, desimal dengan koma (12500 atau 12,5).");
        }

        [$whole, $fraction] = array_pad(explode('.', $number, 2), 2, '');
        $fraction = rtrim($fraction, '0');
        $normalized = (ltrim($whole, '0') ?: '0').($fraction === '' ? '' : ".{$fraction}");

        if (strlen($fraction) > $maxDecimals) {
            throw ProductImportException::invalidRow("{$column->label()} paling banyak {$maxDecimals} angka di belakang koma.");
        }

        if (BigDecimal::of($normalized)->compareTo($max) > 0) {
            throw ProductImportException::invalidRow("{$column->label()} terlalu besar.");
        }

        return $normalized;
    }
}
