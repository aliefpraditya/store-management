<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PickerStockMode;
use App\Enums\PriceHistorySource;
use App\Enums\ProductConditionFilter;
use App\Enums\ProductSortColumn;
use App\Enums\ProductStatusFilter;
use App\Enums\StockOpnameStatus;
use App\Exceptions\ProductHasTransactionsException;
use App\Exceptions\ProductSaveException;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Unit;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Saves a product with its units. The first unit is the base unit (conversion 1, `base_unit_code`); its purchase
 * price is also kept on the product as `cost_price`, the price per base unit.
 * Category and brand are either picked by `id` or typed by `name` and created on the way; units must already exist.
 *
 * Saving is guarded in two ways, both under the product's row lock so a sale or another save cannot slip in between
 * the check and the write: the form carries the `version` it was opened with (a save from an older version is
 * refused), and once a product has stock or history its units are locked (a conversion can still change, see
 * {@see self::lockedUnitProblems()}).
 *
 * @phpstan-type NamedOrExisting array{id?: int|string|null, name?: string|null}
 * @phpstan-type UnitRow array{id?: int|null, unit: array{code: string, name?: string|null}, conversion_factor: numeric-string|float|int, is_sellable: bool, cost_price: numeric-string|float|int, selling_price: numeric-string|float|int, is_default_sale: bool, is_sealed_pack?: bool}
 * @phpstan-type ProductInput array{name: string, sku: string, barcode?: string|null, category: NamedOrExisting, brand?: NamedOrExisting|null, min_stock: numeric-string|float|int, is_active: bool, is_cost_plus_vat?: bool, version?: int|null, units: list<UnitRow>}
 * @phpstan-type UnitProblem array{field: string, message: string}
 */
class ProductService
{
    public const PICKER_LIMIT = 15;

    /** What a picker that lists many sizes of one product line (a purchase) may ask for, so one search can show them all. */
    public const PICKER_MAX_LIMIT = 60;

    public function __construct(
        private readonly StockService $stockLedger,
        private readonly PriceHistoryService $priceHistory,
    ) {}

    /**
     * The item list: stock totals and flags per row, narrowed by a search, a category, a brand, an active/inactive choice
     * and whether the item is damaged goods (DG), in the order of the column asked for.
     *
     * @param  'asc'|'desc'  $direction
     * @param  int|null  $page  the page to read; the one the request asks for when not given
     * @return LengthAwarePaginator<int, Product>
     */
    public function paginateProducts(string $search, ?int $categoryId, ?int $brandId, ?ProductStatusFilter $status, ?ProductConditionFilter $condition, ProductSortColumn $sort, string $direction, int $perPage, ?int $page = null): LengthAwarePaginator
    {
        $products = $this->filteredProducts($search, $categoryId, $brandId, $status, $condition)
            ->withStockTotals()
            ->withTransactionFlag()
            ->with(['category', 'brand', 'productUnits']);

        $sort->applyTo($products, $direction);

        return $products->paginate($perPage, page: $page)->withQueryString();
    }

    /**
     * Every item the same narrowing matches, up to what one bulk price change takes, so the list can offer "select all".
     *
     * @return list<int>
     */
    public function matchingIds(string $search, ?int $categoryId, ?int $brandId, ?ProductStatusFilter $status, ?ProductConditionFilter $condition): array
    {
        return $this->filteredProducts($search, $categoryId, $brandId, $status, $condition)
            ->orderBy('products.name')
            ->orderBy('products.id')
            ->limit(BulkPriceService::MAX_PRODUCTS)
            ->pluck('products.id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return Builder<Product>
     */
    private function filteredProducts(string $search, ?int $categoryId, ?int $brandId, ?ProductStatusFilter $status, ?ProductConditionFilter $condition): Builder
    {
        return Product::query()
            ->search($search)
            ->when($categoryId, fn (Builder $query, int $categoryId) => $query->where('products.category_id', $categoryId))
            ->when($brandId, fn (Builder $query, int $brandId) => $query->where('products.brand_id', $brandId))
            ->when($status, fn (Builder $query, ProductStatusFilter $status) => $query->where('products.is_active', $status->isActive()))
            ->when($condition, fn (Builder $query, ProductConditionFilter $condition) => $condition->applyTo($query));
    }

    /**
     * The few best matches for a product picker (opname, stock history, transfers), by name. A picker of goods that
     * leave the shelf asks for {@see PickerStockMode::InStockFirst}: every product then carries its `sellable_stock` and
     * `sellable_intact_packs` ({@see Product::scopeWithStockTotals()}), and the ones that are out of stock come last, so the
     * few places go to what can actually be taken. A picker of goods that come in (a purchase) asks for
     * {@see PickerStockMode::Shown}: the stock is carried as a comparison for how much to order, in name order.
     *
     * @param  int  $limit  how many products to return, at most {@see self::PICKER_MAX_LIMIT}
     * @return Collection<int, Product>
     */
    public function searchForPicker(string $term, PickerStockMode $stockMode = PickerStockMode::Hidden, int $limit = self::PICKER_LIMIT): Collection
    {
        return Product::query()
            ->with(['baseUnit', 'productUnits', 'brand'])
            ->search($term)
            ->when($stockMode->isShown(), fn (Builder $query) => $query->withStockTotals())
            ->when($stockMode->isInStockFirst(), fn (Builder $query) => $query->orderByRaw('(sellable_stock > 0) desc'))
            ->orderBy('name')
            ->limit(max(1, min($limit, self::PICKER_MAX_LIMIT)))
            ->get();
    }

    /**
     * The given products as a picker shows them, with the stock they have on the sellable shelf: what a page needs to
     * show a choice made earlier as if it had just been picked.
     *
     * @param  list<int>  $productIds
     * @return Collection<int, Product>
     */
    public function pickerProducts(array $productIds): Collection
    {
        return Product::query()
            ->with(['baseUnit', 'productUnits', 'brand'])
            ->withStockTotals()
            ->whereKey($productIds)
            ->get();
    }

    /**
     * The SKU the add form starts with: the store's prefix followed by the next number after the highest one in use
     * (MU3470 -> MU3471, padded to four digits). Deleted items count too, so a number is never handed out twice. It is
     * only a suggestion: the person can type another, and the unique rule still decides when it is saved.
     *
     * @param  string  $prefix  letters and digits only, as the store's receipt prefix is
     */
    public function suggestSku(string $prefix): string
    {
        $numberStart = strlen($prefix) + 1;

        $highestNumber = Product::withTrashed()
            ->whereRaw('sku REGEXP ?', ['^'.$prefix.'[0-9]{1,9}$'])
            ->max(DB::raw("CAST(SUBSTRING(sku, {$numberStart}) AS UNSIGNED)"));

        return $prefix.sprintf('%04d', (int) $highestNumber + 1);
    }

    /**
     * @param  ProductInput  $productInput
     */
    public function create(array $productInput): Product
    {
        return DB::transaction(fn (): Product => $this->save(new Product, $productInput));
    }

    /**
     * Makes an item with its base unit alone (conversion 1, sold at the cashier by that unit), for a screen that needs an
     * item on the spot, such as a substitute received by transfer. More units are added later by editing the item.
     *
     * @param  array{name: string, sku: string, category: NamedOrExisting, unit_code: string, cost_price: numeric-string|float|int, selling_price: numeric-string|float|int}  $input
     */
    public function createWithBaseUnit(array $input): Product
    {
        return $this->create([
            'name' => $input['name'],
            'sku' => $input['sku'],
            'category' => $input['category'],
            'min_stock' => 0,
            'is_active' => true,
            'units' => [[
                'unit' => ['code' => $input['unit_code']],
                'conversion_factor' => 1,
                'is_sellable' => true,
                'cost_price' => $input['cost_price'],
                'selling_price' => $input['selling_price'],
                'is_default_sale' => true,
                'is_sealed_pack' => false,
            ]],
        ]);
    }

    /**
     * @param  ProductInput  $productInput
     *
     * @throws ProductSaveException
     */
    public function update(Product $product, array $productInput): Product
    {
        return DB::transaction(function () use ($product, $productInput): Product {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);

            if ($lockedProduct->version !== (int) ($productInput['version'] ?? 0)) {
                throw ProductSaveException::changedByAnother();
            }

            $problems = $this->unitProblems($lockedProduct, $productInput['units']);

            if ($problems !== []) {
                throw ProductSaveException::unitsLocked($problems[0]['message']);
            }

            $productInput['units'] = $this->rowsOwnedByTheirUnits($lockedProduct->productUnits()->get()->keyBy('id'), array_values($productInput['units']));

            return $this->save($lockedProduct, $productInput);
        });
    }

    /**
     * Removes a product that never had stock or history. The deletion is permanent so its SKU
     * can be reused; the audit trail keeps what it looked like. Its empty stock rows go with it.
     * Locking the product row first holds off a sale that is just being rung up for it.
     *
     * @throws ProductHasTransactionsException
     */
    public function delete(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);

            if ($lockedProduct->hasTransactions()) {
                throw ProductHasTransactionsException::forProduct($lockedProduct->name);
            }

            $lockedProduct->stocks()->delete();
            $this->priceHistory->forgetProduct($lockedProduct);
            $lockedProduct->productUnits()->get()->each->delete();
            $lockedProduct->forceDelete();
        });
    }

    /**
     * Puts the product in quick access, after the ones already there, or takes it out. Asking for what already holds
     * changes nothing, so a double click is harmless. It leaves `version` alone: it is no edit of the item itself.
     *
     * @throws ProductSaveException when quick access is full
     */
    public function setQuickAccess(Product $product, bool $isInQuickAccess): void
    {
        if ($isInQuickAccess === $product->isInQuickAccess()) {
            return;
        }

        if (! $isInQuickAccess) {
            $product->forceFill(['quick_access_position' => null])->save();

            return;
        }

        if (Product::query()->whereNotNull('quick_access_position')->count() >= Product::QUICK_ACCESS_LIMIT) {
            throw ProductSaveException::quickAccessFull(Product::QUICK_ACCESS_LIMIT);
        }

        $product->forceFill(['quick_access_position' => (int) Product::query()->max('quick_access_position') + 1])->save();
    }

    /**
     * What is wrong with saving these unit rows onto this product, as the form field and the message to show. Read
     * by the form request for its field errors, and again by {@see self::update()} under the product's lock.
     *
     * @param  list<array<string, mixed>>  $unitRows
     * @return list<UnitProblem>
     */
    public function unitProblems(Product $product, array $unitRows): array
    {
        $unitRows = array_values($unitRows);
        $existingUnitsById = $product->productUnits()->get()->keyBy('id');
        $problems = [];

        foreach ($unitRows as $index => $row) {
            if (filled($row['id'] ?? null) && ! $existingUnitsById->has($row['id'])) {
                $problems[] = ['field' => "units.{$index}.id", 'message' => 'Satuan tidak dikenal.'];
            }
        }

        $unitRows = $this->rowsOwnedByTheirUnits($existingUnitsById, $unitRows);
        $problems = [...$problems, ...$this->unconfirmedDefaultSaleProblems($existingUnitsById, $unitRows)];

        if (! $product->hasTransactions()) {
            return $problems;
        }

        return [...$problems, ...$this->lockedUnitProblems($product, $existingUnitsById, $unitRows)];
    }

    /**
     * A product has one row per unit code, so a row that takes the code of another row that is also kept (two rows
     * swapping units, e.g. putting the right unit as the base) cannot be updated in place without a clash. The row is
     * given that other row's id instead: the unit keeps its row, and with it everything that points at the row, and what
     * moves is the rest of the entry (its place in the list, conversion and prices). A row whose own id was taken that way
     * and whose new code is free becomes a new row.
     *
     * @param  Collection<int, ProductUnit>  $existingUnitsById
     * @param  list<array<string, mixed>>  $unitRows
     * @return list<array<string, mixed>> the same rows in the same order
     */
    private function rowsOwnedByTheirUnits(Collection $existingUnitsById, array $unitRows): array
    {
        $keptIds = collect($unitRows)->pluck('id')->filter()->map(fn ($id): int => (int) $id);
        $holderIdByIndex = [];

        foreach ($unitRows as $index => $row) {
            $currentUnit = $existingUnitsById->get($row['id'] ?? null);

            if ($currentUnit === null || $this->unitKey($row) === Unit::normalizeCode($currentUnit->unit_code)) {
                continue;
            }

            $holder = $existingUnitsById->first(fn (ProductUnit $other): bool => $other->id !== $currentUnit->id
                && $keptIds->contains($other->id)
                && Unit::normalizeCode($other->unit_code) === $this->unitKey($row));

            if ($holder !== null) {
                $holderIdByIndex[$index] = $holder->id;
            }
        }

        $claimedIds = array_values($holderIdByIndex);

        foreach ($unitRows as $index => $row) {
            if (isset($holderIdByIndex[$index])) {
                $unitRows[$index]['id'] = $holderIdByIndex[$index];
            } elseif (in_array((int) ($row['id'] ?? 0), $claimedIds, true)) {
                $unitRows[$index]['id'] = null;
            }
        }

        return $unitRows;
    }

    /**
     * After stock or transactions exist, existing units keep their identity (their code) and cannot be removed; the base
     * unit stays first. New units can still be added. A unit whose conversion is not confirmed yet is the exception: it
     * could never be sold or counted, so it has no history of its own and stays free to be corrected, confirmed or removed.
     * The exception stops at the current base unit: when another unit becomes the base, the old one stays as an ordinary
     * unit, because the receipts and movements of the product point at its row.
     *
     * A conversion may be changed after history exists, because every receipt and order line keeps the conversion it was
     * made with (`conversion_snapshot`) and a return reads that, so what was sold stays as it was sold. What stops a change
     * is a quantity that was worked out with the old conversion and is still alive, see
     * {@see self::conversionChangeBlockedReason()}.
     *
     * The base unit may still be changed while nothing is held in it (see {@see self::baseUnitChangeBlockedReason()}):
     * the units then keep their rows and only the roles move, so what points at a row (receipts, orders) stays right,
     * and the conversions are filled in again against the new base.
     *
     * @param  Collection<int, ProductUnit>  $existingUnitsById
     * @param  list<array<string, mixed>>  $unitRows
     * @return list<UnitProblem>
     */
    private function lockedUnitProblems(Product $product, Collection $existingUnitsById, array $unitRows): array
    {
        $problems = [];
        $submittedIds = collect($unitRows)->pluck('id')->filter()->map(fn ($id): int => (int) $id);
        $currentBase = $existingUnitsById->firstWhere('is_base', true);

        if ($currentBase !== null && ! $submittedIds->contains($currentBase->id)) {
            $problems[] = ['field' => 'units', 'message' => "Satuan dasar lama ({$currentBase->unit_code}) tidak boleh dihapus. Ia tetap ada sebagai satuan biasa."];
        }

        $removableIds = $existingUnitsById->where('is_conversion_confirmed', false)->keys();

        if ($existingUnitsById->keys()->diff($submittedIds)->diff($removableIds)->diff([$currentBase?->id])->isNotEmpty()) {
            $problems[] = ['field' => 'units', 'message' => 'Satuan yang sudah dipakai tidak bisa dihapus.'];
        }

        $isBaseChanged = (int) ($unitRows[0]['id'] ?? 0) !== (int) $currentBase?->id;
        $baseBlockedReason = $isBaseChanged ? $this->baseUnitChangeBlockedReason($product) : null;

        if ($baseBlockedReason !== null) {
            $problems[] = ['field' => 'units.0.unit.code', 'message' => $baseBlockedReason];
        }

        foreach ($unitRows as $index => $row) {
            $currentUnit = $existingUnitsById->get($row['id'] ?? null);

            if ($currentUnit === null || ! $currentUnit->is_conversion_confirmed) {
                continue;
            }

            if ($this->unitKey($row) !== Unit::normalizeCode($currentUnit->unit_code)) {
                $problems[] = ['field' => "units.{$index}.conversion_factor", 'message' => 'Satuan terkunci setelah ada stok atau transaksi.'];

                continue;
            }

            $conversionBlockedReason = $this->isConversionChanged($row, $currentUnit) ? $this->conversionChangeBlockedReason($product, $currentUnit) : null;

            if ($conversionBlockedReason !== null) {
                $problems[] = ['field' => "units.{$index}.conversion_factor", 'message' => $conversionBlockedReason];
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isConversionChanged(array $row, ProductUnit $currentUnit): bool
    {
        return BigDecimal::of((string) $row['conversion_factor'])->compareTo($currentUnit->conversion_factor) !== 0;
    }

    /**
     * Why the conversion of this unit cannot be changed now, or null when it can. A finished receipt keeps its own
     * conversion, but three things are still counted against the current one:
     *  - a count in progress, typed per unit and turned into the base unit with the conversion at the time of each edit,
     *    so a change halfway would mix two conversions;
     *  - an unfinished customer order: it reserves its base quantity, but the receipt that collects it is priced again
     *    from the unit and the quantity ({@see CustomerOrderService::collectionLines()}), so a new conversion would take
     *    more or less stock than was set aside;
     *  - the whole sealed packs held in stock (`intact_packs x conversion` must fit the quantity, which a new size would break).
     */
    private function conversionChangeBlockedReason(Product $product, ProductUnit $currentUnit): ?string
    {
        if ($this->isInRunningOpname($product)) {
            return 'Konversi tidak bisa diubah selama barang ini masih ada di opname yang berjalan. Selesaikan opnamenya dulu.';
        }

        if ($this->isInUnfinishedOrder($product)) {
            return 'Konversi tidak bisa diubah selama barang ini masih ada di pesanan pelanggan yang belum selesai. Selesaikan atau batalkan pesanannya dulu.';
        }

        if ($currentUnit->is_sealed_pack && $this->isHoldingStock($product)) {
            return 'Konversi satuan kemasan utuh tidak bisa diubah selama masih ada stok barang ini. Kosongkan stoknya lewat opname dulu.';
        }

        return null;
    }

    /**
     * Whether the form may offer to change the base unit of this product: always for a product with no history, and for
     * one with history while nothing is held in its base unit.
     */
    public function canChangeBaseUnit(Product $product): bool
    {
        return ! $product->hasTransactions() || $this->baseUnitChangeBlockedReason($product) === null;
    }

    /**
     * Why the base unit of a product with history cannot be changed now, or null when it can. Every quantity kept in the
     * base unit (stock, a counting in progress, an order still to be collected) would silently mean something else under a
     * new base, so the base unit stays until none of them is left; finished receipts and movements keep their own unit
     * names and do not stand in the way.
     */
    private function baseUnitChangeBlockedReason(Product $product): ?string
    {
        if ($this->isHoldingStock($product)) {
            return 'Satuan dasar tidak bisa diganti selama masih ada stok barang ini. Kosongkan stoknya lewat opname dulu.';
        }

        $isInOpenWork = $this->isInRunningOpname($product) || $this->isInUnfinishedOrder($product);

        return $isInOpenWork ? 'Satuan dasar tidak bisa diganti selama barang ini masih ada di opname yang berjalan atau pesanan pelanggan yang belum selesai.' : null;
    }

    private function isHoldingStock(Product $product): bool
    {
        return $product->stocks()->where(fn ($stocks) => $stocks->where('quantity', '!=', 0)->orWhere('intact_packs', '!=', 0))->exists();
    }

    private function isInRunningOpname(Product $product): bool
    {
        return DB::table('stock_opname_items')
            ->join('stock_opnames', 'stock_opnames.id', '=', 'stock_opname_items.stock_opname_id')
            ->where('stock_opname_items.product_id', $product->id)
            ->whereIn('stock_opnames.status', [StockOpnameStatus::Counting->value, StockOpnameStatus::Review->value])
            ->exists();
    }

    private function isInUnfinishedOrder(Product $product): bool
    {
        return DB::table('customer_order_items')
            ->join('customer_orders', 'customer_orders.id', '=', 'customer_order_items.customer_order_id')
            ->where('customer_order_items.product_id', $product->id)
            ->whereIn('customer_orders.status', array_map(fn (OrderStatus $status): string => $status->value, OrderStatus::unfinished()))
            ->exists();
    }

    /**
     * @param  ProductInput  $productInput
     */
    private function save(Product $product, array $productInput): Product
    {
        $unitRows = array_map(fn (array $row): array => [...$row, 'resolved_unit' => $this->resolveUnit($row['unit'])], array_values($productInput['units']));
        $category = $this->resolveCategory($productInput['category']);

        $product->fill([
            'sku' => trim($productInput['sku']),
            'barcode' => filled($productInput['barcode'] ?? null) ? trim($productInput['barcode']) : null,
            'name' => trim($productInput['name']),
            'category_id' => $category->id,
            'brand_id' => $this->resolveBrand($productInput['brand'] ?? null)?->id,
            'base_unit_code' => $unitRows[0]['resolved_unit']->code,
            'cost_price' => $unitRows[0]['cost_price'],
            'min_stock' => $productInput['min_stock'],
            'is_active' => $productInput['is_active'],
            'is_cost_plus_vat' => $productInput['is_cost_plus_vat'] ?? (bool) $product->is_cost_plus_vat,
        ])->forceFill(['version' => $product->exists ? $product->version + 1 : 1])->save();

        $this->syncUnits($product, $unitRows, isSoldDirectly: ! $category->isTinting());

        return $product;
    }

    /**
     * Units left out of the list are removed; the order of the list becomes the display order. Removed one by one, so
     * the audit trail keeps what each unit's last prices were. What is kept in the tinting category is not sold on its
     * own (`$isSoldDirectly` false), so none of its units is for sale, the cashier's default or a sealed pack, whatever the
     * form sent.
     *
     * @param  list<array<string, mixed>>  $unitRows
     */
    private function syncUnits(Product $product, array $unitRows, bool $isSoldDirectly): void
    {
        $previousPackUnit = $product->exists ? $product->productUnits()->where('is_sealed_pack', true)->first() : null;
        $keptIds = collect($unitRows)->pluck('id')->filter()->all();

        $product->productUnits()->whereNotIn('id', $keptIds)->get()->each(function (ProductUnit $removedUnit): void {
            $this->priceHistory->detachUnit($removedUnit);
            $removedUnit->delete();
        });

        foreach ($unitRows as $index => $row) {
            $productUnit = filled($row['id'] ?? null)
                ? $product->productUnits()->findOrFail($row['id'])
                : new ProductUnit(['product_id' => $product->id]);

            $productUnit->fill([
                'unit_code' => $row['resolved_unit']->code,
                'conversion_factor' => $index === 0 ? 1 : $row['conversion_factor'],
                'is_base' => $index === 0,
                'sort_order' => $index,
                'is_sellable' => $isSoldDirectly && $row['is_sellable'],
                'cost_price' => $row['cost_price'],
                'selling_price' => $row['selling_price'],
                'is_default_sale' => $isSoldDirectly && $row['is_default_sale'],
                'is_sealed_pack' => $isSoldDirectly && $index !== 0 && ($row['is_sealed_pack'] ?? false),
                'is_conversion_confirmed' => $this->isConfirmedAfterSave($productUnit, $row, $index),
            ])->save();

            $this->priceHistory->recordChangesOf($productUnit, PriceHistorySource::Manual);
        }

        $this->startOrStopCountingPacks($product, $previousPackUnit);
    }

    /**
     * A unit brought over with a conversion of 1 that nobody checked is confirmed as soon as it is saved with a conversion
     * other than 1, that is, once the real content was filled in; as long as it stays 1 it stays unconfirmed. A new unit and
     * the base unit are always confirmed.
     *
     * @param  array<string, mixed>  $row
     */
    private function isConfirmedAfterSave(ProductUnit $productUnit, array $row, int $index): bool
    {
        if ($index === 0 || ! $productUnit->exists || $productUnit->is_conversion_confirmed) {
            return true;
        }

        return $this->isConversionFilledIn($row);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isConversionFilledIn(array $row): bool
    {
        return BigDecimal::of((string) $row['conversion_factor'])->compareTo(1) !== 0;
    }

    /**
     * The cashier opens an item in its default unit, so a unit that stays unconfirmed cannot be that one. The base unit is
     * exempt: it is saved as confirmed whatever it was before (see {@see self::isConfirmedAfterSave()}).
     *
     * @param  Collection<int, ProductUnit>  $existingUnitsById
     * @param  list<array<string, mixed>>  $unitRows
     * @return list<UnitProblem>
     */
    private function unconfirmedDefaultSaleProblems(Collection $existingUnitsById, array $unitRows): array
    {
        $problems = [];

        foreach ($unitRows as $index => $row) {
            $currentUnit = $existingUnitsById->get($row['id'] ?? null);

            if ($index > 0 && $currentUnit !== null && ! $currentUnit->is_conversion_confirmed && (bool) $row['is_default_sale'] && ! $this->isConversionFilledIn($row)) {
                $problems[] = ['field' => "units.{$index}.is_default_sale", 'message' => 'Satuan ini tidak valid (isinya belum dikonfirmasi), jadi belum bisa jadi satuan default kasir. Isi konversinya dulu.'];
            }
        }

        return $problems;
    }

    /**
     * The stock rows of a product start counting whole packs when it gets a sealed pack unit (or a different one), and stop
     * when it loses it, see {@see StockService::resetIntactPacks()}. Saving the same unit again changes nothing.
     */
    private function startOrStopCountingPacks(Product $product, ?ProductUnit $previousPackUnit): void
    {
        $product->unsetRelation('productUnits');
        $packUnit = $product->sealedPackUnit();

        if ($packUnit?->id === $previousPackUnit?->id) {
            return;
        }

        $this->stockLedger->resetIntactPacks($product, Auth::id());
    }

    /**
     * @param  NamedOrExisting  $category
     */
    private function resolveCategory(array $category): Category
    {
        return filled($category['id'] ?? null)
            ? Category::query()->findOrFail($category['id'])
            : Category::query()->firstOrCreate(['name' => trim($category['name'])]);
    }

    /**
     * @param  NamedOrExisting|null  $brand
     */
    private function resolveBrand(?array $brand): ?Brand
    {
        if (blank($brand['id'] ?? null) && blank($brand['name'] ?? null)) {
            return null;
        }

        return filled($brand['id'] ?? null)
            ? Brand::query()->findOrFail($brand['id'])
            : Brand::query()->firstOrCreate(['name' => trim($brand['name'])]);
    }

    /**
     * Units are added from the unit settings, so a unit is only looked up here, by its code in any letter case.
     *
     * @param  array{code: string, name?: string|null}  $unit
     */
    private function resolveUnit(array $unit): Unit
    {
        return Unit::query()->findOrFail(Unit::normalizeCode($unit['code']));
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function unitKey(array $row): string
    {
        return Unit::normalizeCode((string) data_get($row, 'unit.code'));
    }
}
