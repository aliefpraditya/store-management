<?php

namespace App\Services;

use App\Enums\SaleStatus;
use App\Models\Category;
use App\Models\CustomerOrderItem;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\SaleItem;
use App\Models\Stock;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Closure;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;

/**
 * The item lookup of the cashier screen: active products with the units they can be sold in, their price, and
 * how much is in the register's warehouse. Every word typed must be found (see {@see Product::scopeSearch()}). An exact
 * SKU or barcode comes first, then the order the cashier chose (by name and by price, either way, one after the other),
 * or, when none was chosen, the names that begin with a word typed, then those that hold the whole term side by side, then
 * by name and the dearest first, and only then items in stock before sold-out ones. A scanned
 * barcode is the barcode of the item's packaging, or its SKU when it has none, so it is found like any typed term.
 *
 * A product with a sealed pack unit (a roll of wire) also tells how many whole packs are left (`intact_packs`, null for other
 * products), because the stock in the base unit alone does not say how many packs can still be sold whole.
 *
 * @phpstan-type CatalogUnit array{id: int, code: string, conversion_factor: string, price: string, is_sealed_pack: bool, is_default_sale: bool}
 * @phpstan-type CatalogItem array{id: int, sku: string, barcode: string|null, name: string, base_unit: string, stock: string, reserved: string, intact_packs: int|null, units: list<CatalogUnit>, is_being_counted: bool}
 */
class CashierCatalogService
{
    public function __construct(
        private readonly StoreSettingService $settings,
        private readonly StockOpnameService $stockOpnames,
    ) {}

    private const RESULT_LIMIT = 20;

    private const BEST_SELLER_LIMIT = 20;

    /** How many ranked candidates are looked at, so that some can still drop out (reserved for orders, being counted) and the list stays full. */
    private const BEST_SELLER_CANDIDATES = 60;

    private const BEST_SELLER_DAYS = 30;

    /** Whether the product has stock in the warehouse (the `?`); the last tie-break, so an item in stock comes before a sold-out twin. */
    private const IN_STOCK_FIRST_SQL = 'coalesce((select stocks.quantity from stocks where stocks.product_id = products.id and stocks.warehouse_id = ?), 0) > 0';

    /** Whether the term is the product's SKU or barcode (the `?`s are the term twice): a scanned code comes before any order the cashier chose. */
    private const EXACT_CODE_FIRST_SQL = 'case when products.sku = ? or products.barcode = ? then 0 else 1 end';

    /** Whether the name holds the whole term as typed, words side by side (the `?` is the term between `%`s): such an item comes before one that only has the words apart. */
    private const PHRASE_IN_NAME_FIRST_SQL = 'case when products.name like ? then 0 else 1 end';

    /** One test of {@see self::nameStartsWithTypedWordSql()}: the name begins with the word (the `?` is the word followed by `%`). */
    private const NAME_STARTS_WITH_WORD_SQL = 'products.name like ?';

    /** The ways the cashier may sort the results, and how each is asked of the database. */
    private const SORT_KEYS = ['name', 'price'];

    /** The order when the cashier chose none: by name, the dearest first among the same name. */
    private const DEFAULT_SORT = [['key' => 'name', 'direction' => 'asc'], ['key' => 'price', 'direction' => 'desc']];

    /** What the cashier sees first for the product: the price of its default unit for sale, or the dearest unit it is sold in. */
    private const PRICE_SQL = 'coalesce(
        (select product_units.selling_price from product_units where product_units.product_id = products.id and product_units.is_sellable = 1 and product_units.is_default_sale = 1 limit 1),
        (select max(product_units.selling_price) from product_units where product_units.product_id = products.id and product_units.is_sellable = 1),
        0
    )';

    /**
     * The units of a product the till offers: the ones sold directly, or, for the tinting window (`$isForTinting`), every
     * valid unit, since the base and the colorants of a mix are not sold on their own and so may have no sellable unit.
     *
     * @return Closure(Relation<ProductUnit, Product, Collection<int, ProductUnit>>): mixed
     */
    private function offeredUnits(bool $isForTinting): Closure
    {
        return fn ($units) => $isForTinting ? $units->confirmed() : $units->where('is_sellable', true)->confirmed();
    }

    /**
     * A search for the tinting window (`$isForTinting`) finds only what is kept in the tinting category, the bases and the
     * colorants, so the window is not crowded with the rest of the shop.
     *
     * One page of the results is returned; `$page` 2 and on are what "show more" asks for. The id ends the order so a page
     * never repeats or skips an item that shares a name and price with its neighbour.
     *
     * `$sort` is what the cashier chose, such as "price:asc,name:asc": the keys in the order of their weight, each with its
     * direction (anything else is ignored). An exact SKU or barcode always comes first; stock and the id only break ties.
     * While the cashier chose nothing, a name that begins with a word typed comes first, then one that holds the whole term
     * (several words, side by side) before one that only holds the words apart; a chosen order is followed as it is, so it
     * is never overruled by that.
     *
     * @return array{items: list<CatalogItem>, has_more: bool}
     */
    public function search(int $warehouseId, string $term, bool $isForTinting = false, int $page = 1, string $sort = ''): array
    {
        $term = Product::normalizedSearchTerm($term);

        if ($term === '') {
            return ['items' => [], 'has_more' => false];
        }

        $candidates = Product::query()
            ->where('is_active', true)
            ->when($isForTinting, fn ($products) => $products->whereHas('category', fn ($category) => $category->where('name', Category::TINTING_NAME)))
            ->with(['productUnits' => $this->offeredUnits($isForTinting)])
            ->search($term)
            ->orderByRaw(self::EXACT_CODE_FIRST_SQL, [$term, $term]);

        $chosenOrder = $this->sortOrderOf($sort);

        if ($chosenOrder === []) {
            $typedWords = preg_split('/\s+/', $term, -1, PREG_SPLIT_NO_EMPTY);

            $candidates->orderByRaw($this->nameStartsWithTypedWordSql(count($typedWords)), array_map(LikePattern::startsWith(...), $typedWords));

            if (count($typedWords) > 1) {
                $candidates->orderByRaw(self::PHRASE_IN_NAME_FIRST_SQL, [LikePattern::contains($term)]);
            }
        }

        foreach ($chosenOrder === [] ? self::DEFAULT_SORT : $chosenOrder as ['key' => $key, 'direction' => $direction]) {
            $key === 'price' ? $candidates->orderByRaw(self::PRICE_SQL." {$direction}") : $candidates->orderBy('name', $direction);
        }

        $candidates = $candidates
            ->orderByRaw(self::IN_STOCK_FIRST_SQL.' desc', [$warehouseId])
            ->orderBy('id')
            ->offset((max($page, 1) - 1) * self::RESULT_LIMIT)
            ->limit(self::RESULT_LIMIT + 1)
            ->get();

        $products = $candidates->take(self::RESULT_LIMIT)->filter(fn (Product $product): bool => $product->productUnits->isNotEmpty());

        return ['items' => $this->catalogItems($products, $warehouseId), 'has_more' => $candidates->count() > self::RESULT_LIMIT];
    }

    /**
     * Whether the name begins with any word typed. A name opens with what the item is ("Pipa PVC 3"), so a search for
     * "pipa" has to list the pipes before the clamps and wrenches ("Klem Pipa") that merely mention one.
     */
    private function nameStartsWithTypedWordSql(int $wordCount): string
    {
        return 'case when '.implode(' or ', array_fill(0, $wordCount, self::NAME_STARTS_WITH_WORD_SQL)).' then 0 else 1 end';
    }

    /**
     * The order asked for in "key:direction,key:direction" form, each key once and only the keys the till offers; empty
     * when nothing usable was asked.
     *
     * @return list<array{key: string, direction: string}>
     */
    private function sortOrderOf(string $sort): array
    {
        $order = [];

        foreach (explode(',', $sort) as $part) {
            [$key, $direction] = array_pad(explode(':', trim($part), 2), 2, 'asc');

            if (in_array($key, self::SORT_KEYS, true) && in_array($direction, ['asc', 'desc'], true) && ! in_array($key, array_column($order, 'key'), true)) {
                $order[] = ['key' => $key, 'direction' => $direction];
            }
        }

        return $order;
    }

    /**
     * The tiles of the empty till: the items the store put in quick access, in their order (Alt and 1 to 9 add the first
     * nine), or, while it has put none (or none of them can be sold), the warehouse's best sellers. A quick access item
     * stays on the till when it is sold out, because the shortfall can still be taken as an order, so the tiles do not
     * move around with the stock; one being counted stays too, but cannot be added.
     *
     * @return array{is_pinned: bool, items: list<CatalogItem>}
     */
    public function quickAccess(int $warehouseId): array
    {
        $products = Product::query()
            ->where('is_active', true)
            ->whereNotNull('quick_access_position')
            ->with(['productUnits' => fn ($units) => $units->where('is_sellable', true)->confirmed()])
            ->orderBy('quick_access_position')
            ->orderBy('id')
            ->limit(Product::QUICK_ACCESS_LIMIT)
            ->get()
            ->filter(fn (Product $product): bool => $product->productUnits->isNotEmpty());

        if ($products->isEmpty()) {
            return ['is_pinned' => false, 'items' => $this->bestSellers($warehouseId)];
        }

        return ['is_pinned' => true, 'items' => $this->catalogItems($products, $warehouseId)];
    }

    /**
     * The items this warehouse sold most often (by number of receipt lines) in the last days, best seller first, for the
     * empty till: a cashier adds them without typing. Only items that can be sold right now are offered: sold-out ones,
     * ones whose stock is all kept for orders, and ones being counted are left out, as are items that cannot be sold any more.
     *
     * @return list<CatalogItem>
     */
    private function bestSellers(int $warehouseId): array
    {
        $rankedProductIds = SaleItem::query()
            ->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->join('stocks', fn ($join) => $join->on('stocks.product_id', '=', 'sale_items.product_id')->where('stocks.warehouse_id', '=', $warehouseId))
            ->where('sales.status', SaleStatus::Completed)
            ->where('sales.warehouse_id', $warehouseId)
            ->where('sales.sold_at', '>=', now()->subDays(self::BEST_SELLER_DAYS))
            ->where('stocks.quantity', '>', 0)
            ->groupBy('sale_items.product_id')
            ->orderByRaw('count(*) desc')
            ->limit(self::BEST_SELLER_CANDIDATES)
            ->pluck('sale_items.product_id')
            ->all();

        $products = Product::query()
            ->where('is_active', true)
            ->whereKey($rankedProductIds)
            ->with(['productUnits' => fn ($units) => $units->where('is_sellable', true)->confirmed()])
            ->get()
            ->filter(fn (Product $product): bool => $product->productUnits->isNotEmpty())
            ->sortBy(fn (Product $product): int|false => array_search($product->id, $rankedProductIds, true));

        return array_slice(
            array_values(array_filter(
                $this->catalogItems($products, $warehouseId),
                fn (array $item): bool => (float) $item['stock'] > 0 && ! $item['is_being_counted'],
            )),
            0,
            self::BEST_SELLER_LIMIT,
        );
    }

    /**
     * The same items as {@see self::search()} gives, found by the ids of units already chosen. The cart is kept in the
     * browser, so after a refresh its prices and stock can be a while old; this brings them up to date. Items that
     * are no longer active, or whose unit is no longer sold, are simply absent.
     *
     * @param  list<int>  $productUnitIds
     * @return list<CatalogItem>
     */
    public function forUnits(int $warehouseId, array $productUnitIds, bool $isForTinting = false): array
    {
        $productIds = ProductUnit::query()
            ->whereIn('id', $productUnitIds)
            ->when(! $isForTinting, fn ($units) => $units->where('is_sellable', true))
            ->confirmed()
            ->pluck('product_id')
            ->unique();

        $products = Product::query()
            ->where('is_active', true)
            ->whereKey($productIds)
            ->with(['productUnits' => $this->offeredUnits($isForTinting)])
            ->orderBy('name')
            ->get()
            ->filter(fn (Product $product): bool => $product->productUnits->isNotEmpty());

        return $this->catalogItems($products, $warehouseId);
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return list<CatalogItem>
     */
    private function catalogItems(Collection $products, int $warehouseId): array
    {
        $stocks = $this->stockOf($products, $warehouseId);
        $reserved = CustomerOrderItem::reservedQuantities($warehouseId, $products->modelKeys());
        $reservedPacks = CustomerOrderItem::reservedPacks($warehouseId, $products->modelKeys());
        $countedProductIds = $this->settings->isSalesLockedDuringOpname() ? $this->stockOpnames->productIdsBeingCounted($warehouseId, $products->modelKeys()) : [];

        return $products->map(fn (Product $product): array => [
            'id' => $product->id,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'name' => $product->name,
            'base_unit' => $product->base_unit_code,
            'stock' => (string) $this->sellableQuantity($stocks[$product->id] ?? null, $reserved[$product->id] ?? '0')->toScale(3),
            'reserved' => (string) BigDecimal::of($reserved[$product->id] ?? '0')->toScale(3),
            'intact_packs' => $this->sellableIntactPacks($product, $stocks[$product->id] ?? null, $reserved[$product->id] ?? '0', $reservedPacks[$product->id] ?? 0),
            'units' => $product->productUnits->map(fn (ProductUnit $unit): array => [
                'id' => $unit->id,
                'code' => $unit->unit_code,
                'conversion_factor' => $unit->conversion_factor,
                'price' => $unit->selling_price,
                'is_sealed_pack' => $unit->is_sealed_pack,
                'is_default_sale' => (bool) $unit->is_default_sale,
            ])->values()->all(),
            'is_being_counted' => in_array($product->id, $countedProductIds, true),
        ])->values()->all();
    }

    private function sellableQuantity(?Stock $stock, string $reservedQuantity): BigDecimal
    {
        return BigDecimal::max(BigDecimal::of((string) ($stock->quantity ?? '0'))->minus($reservedQuantity), '0');
    }

    /**
     * The whole packs a cashier can still sell as packs: not the ones ready orders hold, and no more than the sellable
     * quantity holds, so that `stock - packs x conversion` (the loose pieces the screen shows) is never negative.
     *
     * @return int|null null for a product without a sealed pack unit
     */
    private function sellableIntactPacks(Product $product, ?Stock $stock, string $reservedQuantity, int $reservedPacks): ?int
    {
        $packUnit = $product->sealedPackUnit();

        if ($packUnit === null) {
            return null;
        }

        $fittingPacks = $this->sellableQuantity($stock, $reservedQuantity)->dividedBy($packUnit->conversion_factor, 0, RoundingMode::Down)->toInt();

        return max(0, min((int) ($stock->intact_packs ?? 0) - $reservedPacks, $fittingPacks));
    }

    /**
     * @param  Collection<int, Product>  $products
     * @return Collection<int, Stock> the stock row (base unit quantity and whole sealed packs) per product id
     */
    private function stockOf(Collection $products, int $warehouseId): Collection
    {
        return Stock::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $products->modelKeys())
            ->get()
            ->keyBy('product_id');
    }
}
