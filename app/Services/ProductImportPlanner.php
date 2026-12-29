<?php

namespace App\Services;

use App\Enums\ProductImportColumn;
use App\Exceptions\ProductImportException;
use App\Http\Requests\Tenant\SaveProductRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Str;

/**
 * Works out what an item import file would do, without writing anything: which items are ready to be created, which SKUs
 * the store already has (left alone, or updated when asked, see {@see self::planUpdate()}), and what is wrong with the rest,
 * each problem pointing at its spreadsheet row.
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
 * @phpstan-type UpdateItem array{sku: string, name: string, product_id: int, category: string|null, brand: string|null, changed_labels: list<string>, input: ProductInput} `category` and `brand` are the new names the file brings, null when it leaves them as they are
 * @phpstan-type ImportPlan array{ready: list<ReadyItem>, updates: list<UpdateItem>, existing_skus: list<string>, invalid_count: int, problems: list<ImportProblem>}
 */
class ProductImportPlanner
{
    private const MAX_PRICE = '9999999999999';

    private const MAX_QUANTITY = '999999999999';

    private const MAX_SKU_LENGTH = 64;

    private const MAX_NAME_LENGTH = 255;

    /**
     * @param  list<ImportRow>  $rows
     * @param  bool  $isUpdatingExisting  whether an item the store already has is updated from the file instead of left alone
     * @return ImportPlan
     */
    public function plan(array $rows, bool $isUpdatingExisting = false): array
    {
        $lookups = $this->lookups($rows, $isUpdatingExisting);
        $plan = ['ready' => [], 'updates' => [], 'existing_skus' => [], 'invalid_count' => 0, 'problems' => []];

        foreach ($this->groupedBySku($rows) as $skuKey => $itemRows) {
            if ($skuKey === '') {
                $plan['invalid_count'] += count($itemRows);
                $plan['problems'] = [...$plan['problems'], ...$this->blankSkuProblems($itemRows)];

                continue;
            }

            if (isset($lookups['existing_skus'][$skuKey])) {
                $product = $lookups['existing_products'][$skuKey] ?? null;
                $outcome = $product === null ? ['update' => null, 'problems' => []] : $this->planUpdate($itemRows, $product, $lookups);

                if ($outcome['problems'] !== []) {
                    $plan = $this->withProblems($plan, $outcome['problems']);
                } elseif ($outcome['update'] === null) {
                    $plan['existing_skus'][] = $itemRows[0]['cells'][ProductImportColumn::Sku->value];
                } else {
                    $plan['updates'][] = $outcome['update'];
                    $lookups = $this->withClaimedCodes($lookups, $outcome['update']);
                }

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
     * The products of the file that the store already has are loaded only when they are going to be updated.
     *
     * @param  list<ImportRow>  $rows
     * @return array{existing_skus: array<string, true>, existing_products: array<string, Product>, existing_barcodes: array<string, true>, units: array<string, true>, file_skus: array<string, true>, claimed_barcodes: array<string, string>}
     */
    private function lookups(array $rows, bool $isUpdatingExisting): array
    {
        $fileSkus = [];

        foreach ($rows as $row) {
            $fileSkus[$this->key($row['cells'][ProductImportColumn::Sku->value])] = true;
        }

        return [
            'existing_skus' => $this->keyed(Product::withTrashed()->pluck('sku')->all()),
            'existing_products' => $isUpdatingExisting ? $this->productsOfFile(array_keys($fileSkus)) : [],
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
     * Each unit once; and unless the item is in the tinting category (never sold on its own), at least one unit sold and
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

        if (Category::isTintingName($categoryName)) {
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
     * @param  list<string>  $skuKeys
     * @return array<string, Product> the products of these SKUs by SKU (lower case), with what an update compares against
     */
    private function productsOfFile(array $skuKeys): array
    {
        return Product::query()
            ->with(['productUnits', 'category', 'brand'])
            ->whereIn('sku', $skuKeys)
            ->get()
            ->keyBy(fn (Product $product): string => $this->key($product->sku))
            ->all();
    }

    /**
     * What the file changes of an item the store already has. A cell left empty leaves that value as it is, and the item
     * is only worked on when something differs, so sending the same file twice changes nothing the second time. The units
     * are not touched, only their prices: a unit is found by its code on the item, and its conversion and whether it is sold
     * are the form's business, since stock and receipts were counted with them. The item's own SKU is what finds it.
     *
     * @param  list<ImportRow>  $rows  the rows of one SKU
     * @param  array<string, mixed>  $lookups
     * @return array{update: UpdateItem|null, problems: list<ImportProblem>} no update and no problems when nothing differs
     */
    private function planUpdate(array $rows, Product $product, array $lookups): array
    {
        $firstRow = $rows[0];
        $problems = [];
        $changedLabels = [];
        $itemChanges = [];
        $priceChangesByUnitId = [];
        $unitCodesSeen = [];

        try {
            $itemChanges = $this->itemChanges($firstRow, $product, $lookups);
            $changedLabels = array_map(fn (string $column): string => ProductImportColumn::from($column)->label(), array_keys($itemChanges));
        } catch (ProductImportException $exception) {
            $problems[] = $this->problem($firstRow, $exception->getMessage());
        }

        foreach ($rows as $index => $row) {
            try {
                $unit = $this->unitOfProduct($row, $product);

                if (isset($unitCodesSeen[$unit->id])) {
                    throw ProductImportException::invalidRow("Satuan {$unit->unit_code} sudah dipakai di baris {$unitCodesSeen[$unit->id]}.");
                }

                $unitCodesSeen[$unit->id] = $row['row'];
                $priceChanges = $this->priceChanges($row, $unit);
                $priceChangesByUnitId[$unit->id] = $priceChanges;
                $changedLabels = [...$changedLabels, ...array_map(fn (string $column): string => ProductImportColumn::from($column)->label()." {$unit->unit_code}", array_keys($priceChanges))];
                $problems = [...$problems, ...$this->continuationConflicts($row, $firstRow, $index)];
            } catch (ProductImportException $exception) {
                $problems[] = $this->problem($row, $exception->getMessage());
            }
        }

        if ($problems !== []) {
            return ['update' => null, 'problems' => $problems];
        }

        if ($changedLabels === []) {
            return ['update' => null, 'problems' => []];
        }

        return ['update' => [
            'sku' => $product->sku,
            'name' => $product->name,
            'product_id' => $product->id,
            'category' => isset($itemChanges[ProductImportColumn::Category->value]) ? $itemChanges[ProductImportColumn::Category->value]['name'] : null,
            'brand' => isset($itemChanges[ProductImportColumn::Brand->value]) ? $itemChanges[ProductImportColumn::Brand->value]['name'] : null,
            'changed_labels' => $changedLabels,
            'input' => $this->updatedInput($product, $itemChanges, $priceChangesByUnitId),
        ], 'problems' => []];
    }

    /**
     * The item-level cells that are filled and differ from the item, by column. A category or brand is given as `['name' => ...]`,
     * the way the item form types a new one.
     *
     * @param  ImportRow  $row
     * @param  array<string, mixed>  $lookups
     * @return array<string, mixed>
     *
     * @throws ProductImportException
     */
    private function itemChanges(array $row, Product $product, array $lookups): array
    {
        $cells = $row['cells'];

        $this->assertLength($cells[ProductImportColumn::Name->value], self::MAX_NAME_LENGTH, ProductImportColumn::Name);
        $this->assertLength($cells[ProductImportColumn::Category->value], self::MAX_NAME_LENGTH, ProductImportColumn::Category);
        $this->assertLength($cells[ProductImportColumn::Brand->value], self::MAX_NAME_LENGTH, ProductImportColumn::Brand);
        $this->assertLength($cells[ProductImportColumn::Barcode->value], self::MAX_SKU_LENGTH, ProductImportColumn::Barcode);

        $changes = [];
        $name = $cells[ProductImportColumn::Name->value];
        $category = $cells[ProductImportColumn::Category->value];
        $brand = $cells[ProductImportColumn::Brand->value];
        $barcode = $cells[ProductImportColumn::Barcode->value];

        if ($name !== '' && $name !== $product->name) {
            $changes[ProductImportColumn::Name->value] = $name;
        }

        if ($category !== '' && $this->key($category) !== $this->key($product->category->name)) {
            $changes[ProductImportColumn::Category->value] = ['name' => $category];
        }

        if ($brand !== '' && $this->key($brand) !== $this->key($product->brand?->name ?? '')) {
            $changes[ProductImportColumn::Brand->value] = ['name' => $brand];
        }

        if ($barcode !== '' && $this->key($barcode) !== $this->key($product->barcode ?? '')) {
            $this->assertScanCodesDoNotClash($product->sku, $barcode, $lookups);
            $changes[ProductImportColumn::Barcode->value] = $barcode;
        }

        $minStock = $this->decimalOf($cells[ProductImportColumn::MinStock->value], ProductImportColumn::MinStock, 3, self::MAX_QUANTITY);

        if ($minStock !== null && ! BigDecimal::of($minStock)->isEqualTo($product->min_stock)) {
            $changes[ProductImportColumn::MinStock->value] = $minStock;
        }

        if ($cells[ProductImportColumn::Status->value] !== '' && $this->isActiveOf($cells[ProductImportColumn::Status->value]) !== (bool) $product->is_active) {
            $changes[ProductImportColumn::Status->value] = ! $product->is_active;
        }

        return $changes;
    }

    /**
     * @param  ImportRow  $row
     *
     * @throws ProductImportException
     */
    private function unitOfProduct(array $row, Product $product): ProductUnit
    {
        $unitCode = Unit::normalizeCode($row['cells'][ProductImportColumn::Unit->value]);

        if ($unitCode === '') {
            throw ProductImportException::invalidRow('Satuan belum diisi.');
        }

        return $product->productUnits->first(fn (ProductUnit $unit): bool => Unit::normalizeCode($unit->unit_code) === $unitCode)
            ?? throw ProductImportException::invalidRow("Satuan {$unitCode} belum ada di barang ini. Tambahkan lewat form barang.");
    }

    /**
     * The prices of a unit row that are filled and differ, by column. The conversion and Dijual cells may repeat what the unit
     * has but not change it.
     *
     * @param  ImportRow  $row
     * @return array<string, string>
     *
     * @throws ProductImportException
     */
    private function priceChanges(array $row, ProductUnit $unit): array
    {
        $cells = $row['cells'];
        $conversionFactor = $this->decimalOf($cells[ProductImportColumn::ConversionFactor->value], ProductImportColumn::ConversionFactor, 3, self::MAX_QUANTITY);

        if ($conversionFactor !== null && ! BigDecimal::of($conversionFactor)->isEqualTo($unit->conversion_factor)) {
            throw ProductImportException::invalidRow('Konversi tidak bisa diubah lewat Mass Insert. Ubah lewat form barang.');
        }

        if ($cells[ProductImportColumn::IsSellable->value] !== '' && $this->isSellableOf($cells[ProductImportColumn::IsSellable->value]) !== (bool) $unit->is_sellable) {
            throw ProductImportException::invalidRow('Dijual tidak bisa diubah lewat Mass Insert. Ubah lewat form barang.');
        }

        $changes = [];

        foreach ([ProductImportColumn::CostPrice->value => $unit->cost_price, ProductImportColumn::SellingPrice->value => $unit->selling_price] as $column => $currentPrice) {
            $price = $this->decimalOf($cells[$column], ProductImportColumn::from($column), 2, self::MAX_PRICE);

            if ($price !== null && ! BigDecimal::of($price)->isEqualTo($currentPrice)) {
                $changes[$column] = $price;
            }
        }

        return $changes;
    }

    /**
     * The item as the form would send it to {@see ProductService::update()}: everything as it is now, with what the file changes.
     *
     * @param  array<string, mixed>  $itemChanges
     * @param  array<int, array<string, string>>  $priceChangesByUnitId
     * @return ProductInput
     */
    private function updatedInput(Product $product, array $itemChanges, array $priceChangesByUnitId): array
    {
        return [
            'name' => $itemChanges[ProductImportColumn::Name->value] ?? $product->name,
            'sku' => $product->sku,
            'barcode' => $itemChanges[ProductImportColumn::Barcode->value] ?? $product->barcode,
            'category' => $itemChanges[ProductImportColumn::Category->value] ?? ['id' => $product->category_id],
            'brand' => $itemChanges[ProductImportColumn::Brand->value] ?? ($product->brand_id === null ? null : ['id' => $product->brand_id]),
            'min_stock' => $itemChanges[ProductImportColumn::MinStock->value] ?? $product->min_stock,
            'is_active' => $itemChanges[ProductImportColumn::Status->value] ?? (bool) $product->is_active,
            'version' => $product->version,
            'units' => $product->productUnits->sortBy('sort_order')->values()->map(fn (ProductUnit $unit): array => [
                'id' => $unit->id,
                'unit' => ['code' => $unit->unit_code],
                'conversion_factor' => $unit->conversion_factor,
                'is_sellable' => (bool) $unit->is_sellable,
                'cost_price' => $priceChangesByUnitId[$unit->id][ProductImportColumn::CostPrice->value] ?? $unit->cost_price,
                'selling_price' => $priceChangesByUnitId[$unit->id][ProductImportColumn::SellingPrice->value] ?? $unit->selling_price,
                'is_default_sale' => (bool) $unit->is_default_sale,
                'is_sealed_pack' => (bool) $unit->is_sealed_pack,
            ])->all(),
        ];
    }

    /**
     * Once an item is ready its barcode and SKU are taken, so a later item of the same file cannot use them.
     *
     * @param  array<string, mixed>  $lookups
     * @param  ReadyItem|UpdateItem  $item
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
