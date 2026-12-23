<?php

namespace App\Models;

use App\Enums\WarehouseType;
use App\Services\LikePattern;
use App\Services\SearchSpellings;
use Carbon\CarbonImmutable;
use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * Lives in the store database. Quantities and `cost_price` are per base unit. A damaged-goods (DG) product is made by an
 * opname from the product it was damaged from (`damaged_from_product_id`), with its own SKU and price.
 */
#[Fillable(['sku', 'barcode', 'name', 'category_id', 'brand_id', 'base_unit_code', 'cost_price', 'min_stock', 'is_active', 'is_cost_plus_vat', 'is_damaged_goods', 'damaged_from_product_id', 'quick_access_position'])]
class Product extends Model implements AuditableContract
{
    /** @use HasFactory<ProductFactory> */
    use Auditable, HasFactory, SoftDeletes;

    /** How many items a store can keep in quick access: the tiles the till has room for. */
    public const QUICK_ACCESS_LIMIT = 20;

    /**
     * The save counter is bookkeeping for the edit form, not a change someone made.
     *
     * @var list<string>
     */
    protected array $auditExclude = ['version'];

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'cost_price' => 'decimal:2',
            'min_stock' => 'decimal:3',
            'is_active' => 'boolean',
            'is_cost_plus_vat' => 'boolean',
            'is_damaged_goods' => 'boolean',
            'quick_access_position' => 'integer',
            'version' => 'integer',
        ];
    }

    public function isInQuickAccess(): bool
    {
        return $this->quick_access_position !== null;
    }

    /**
     * The code the item is scanned by: the barcode of its packaging, or the SKU when it has none.
     */
    public function scanCode(): string
    {
        return $this->barcode ?? $this->sku;
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Brand, $this>
     */
    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function damagedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'damaged_from_product_id');
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function baseUnit(): BelongsTo
    {
        return $this->belongsTo(Unit::class, 'base_unit_code');
    }

    /**
     * @return HasMany<ProductUnit, $this>
     */
    public function productUnits(): HasMany
    {
        return $this->hasMany(ProductUnit::class)->orderBy('sort_order');
    }

    /**
     * The unit that cannot be put back together once cut (a roll of wire), when the product has one. Reads the loaded
     * units, so load `productUnits` first.
     */
    public function sealedPackUnit(): ?ProductUnit
    {
        return $this->productUnits->firstWhere('is_sealed_pack', true);
    }

    /**
     * @return HasMany<Stock, $this>
     */
    public function stocks(): HasMany
    {
        return $this->hasMany(Stock::class);
    }

    /**
     * Every table that points at a product with a foreign key that does not cascade. An order or a purchase leaves no
     * stock movement until the goods arrive, so they are listed here and not only the stock tables: a product that is
     * only ordered or bought must not be deleted either, or the database refuses with an error page.
     */
    private const TABLES_REFERENCING_PRODUCT = [
        'stock_movements',
        'stock_opname_items',
        'sale_items',
        'sale_item_components',
        'sale_return_items',
        'delivery_note_items',
        'customer_order_items',
        'purchase_items',
    ];

    /**
     * True when the product has stock or appears in any stock movement, receipt, opname, order or purchase. Such a
     * product keeps its units and conversions and can no longer be deleted, only deactivated.
     */
    private static function hasTransactionsSql(): string
    {
        $isReferenced = array_map(
            fn (string $table): string => "exists (select 1 from {$table} where {$table}.product_id = products.id)",
            self::TABLES_REFERENCING_PRODUCT,
        );

        return '('.implode(' or ', $isReferenced).' or exists (select 1 from stocks where stocks.product_id = products.id and stocks.quantity != 0))';
    }

    public function hasTransactions(): bool
    {
        return (bool) static::query()
            ->whereKey($this->getKey())
            ->selectRaw(self::hasTransactionsSql().' as has_transactions')
            ->value('has_transactions');
    }

    /**
     * Adds a `has_transactions` flag to every row, see {@see self::hasTransactions()}.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeWithTransactionFlag(Builder $query): void
    {
        $query->selectRaw(self::hasTransactionsSql().' as has_transactions');
    }

    /**
     * The product has a minimum and its stock in the sellable warehouses (the `?`) is under it. Products without a
     * minimum are never low. The one definition of "below minimum", used by the list flag and the dashboard count.
     */
    private const BELOW_MINIMUM_SQL = '(products.min_stock > 0 and (select coalesce(sum(stocks.quantity), 0) from stocks
        join warehouses on warehouses.id = stocks.warehouse_id
        where stocks.product_id = products.id and warehouses.type = ?) < products.min_stock)';

    /**
     * Adds `sellable_stock`, `dead_stock` and `returns_stock` (returned goods waiting to be inspected, not for sale): the product's
     * total in the warehouses of each type, `sellable_intact_packs` and
     * `dead_intact_packs`: how many whole sealed packs of it are in the warehouses of each type, and `is_below_minimum`, see {@see self::BELOW_MINIMUM_SQL}.
     *
     * With `$asOf` the totals are what they were at the end of that day: the sum of what the stock ledger recorded up to
     * then, not the `stocks` cache, which only knows the present. A product with nothing recorded by then has 0.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeWithStockTotals(Builder $query, ?CarbonImmutable $asOf = null): void
    {
        if ($asOf !== null) {
            $this->addLedgerStockTotals($query, $asOf);

            return;
        }

        $totalIn = fn (WarehouseType $type, string $column = 'quantity') => Stock::query()
            ->selectRaw("coalesce(sum(stocks.{$column}), 0)")
            ->whereColumn('stocks.product_id', 'products.id')
            ->whereIn('stocks.warehouse_id', Warehouse::query()->select('id')->where('type', $type));

        $query->addSelect([
            'products.*',
            'sellable_stock' => $totalIn(WarehouseType::Sellable),
            'dead_stock' => $totalIn(WarehouseType::DeadStock),
            'returns_stock' => $totalIn(WarehouseType::Returns),
            'sellable_intact_packs' => $totalIn(WarehouseType::Sellable, 'intact_packs'),
            'dead_intact_packs' => $totalIn(WarehouseType::DeadStock, 'intact_packs'),
        ])->selectRaw(self::BELOW_MINIMUM_SQL.' as is_below_minimum', [WarehouseType::Sellable->value]);
    }

    /**
     * The same columns as {@see self::scopeWithStockTotals()} for the present, read from one pass over `stocks` joined to
     * the stock of every product at once, instead of one subquery per column per product. For the reports, which read
     * every product: the lists with a LIMIT keep the per-row subqueries, which only run for the rows shown.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeWithStockTotalsInOnePass(Builder $query): void
    {
        $sellable = WarehouseType::Sellable->value;
        $deadStock = WarehouseType::DeadStock->value;
        $returns = WarehouseType::Returns->value;

        $totals = Stock::query()->toBase()
            ->join('warehouses', 'warehouses.id', '=', 'stocks.warehouse_id')
            ->groupBy('stocks.product_id')
            ->selectRaw(<<<'SQL'
                stocks.product_id,
                sum(case when warehouses.type = ? then stocks.quantity else 0 end) as sellable_stock,
                sum(case when warehouses.type = ? then stocks.quantity else 0 end) as dead_stock,
                sum(case when warehouses.type = ? then stocks.quantity else 0 end) as returns_stock,
                sum(case when warehouses.type = ? then stocks.intact_packs else 0 end) as sellable_intact_packs,
                sum(case when warehouses.type = ? then stocks.intact_packs else 0 end) as dead_intact_packs
            SQL, [$sellable, $deadStock, $returns, $sellable, $deadStock]);

        $query->leftJoinSub($totals, 'stock_totals', 'stock_totals.product_id', '=', 'products.id')
            ->addSelect('products.*')
            ->selectRaw(<<<'SQL'
                coalesce(stock_totals.sellable_stock, 0) as sellable_stock,
                coalesce(stock_totals.dead_stock, 0) as dead_stock,
                coalesce(stock_totals.returns_stock, 0) as returns_stock,
                coalesce(stock_totals.sellable_intact_packs, 0) as sellable_intact_packs,
                coalesce(stock_totals.dead_intact_packs, 0) as dead_intact_packs,
                (products.min_stock > 0 and coalesce(stock_totals.sellable_stock, 0) < products.min_stock) as is_below_minimum
            SQL);
    }

    /**
     * The columns of {@see self::scopeWithStockTotals()} worked out from the ledger up to the end of `$asOf`. A product
     * with a minimum is below it when its sellable total then was, the same rule as {@see self::BELOW_MINIMUM_SQL}.
     *
     * @param  Builder<Product>  $query
     */
    private function addLedgerStockTotals(Builder $query, CarbonImmutable $asOf): void
    {
        $totalIn = fn (WarehouseType $type, string $column = 'quantity') => StockMovement::query()
            ->selectRaw("coalesce(sum(stock_movements.{$column}), 0)")
            ->whereColumn('stock_movements.product_id', 'products.id')
            ->where('stock_movements.moved_at', '<=', $asOf->endOfDay()->toDateTimeString())
            ->whereIn('stock_movements.warehouse_id', Warehouse::query()->select('id')->where('type', $type));

        $sellableStock = $totalIn(WarehouseType::Sellable);

        $query->addSelect([
            'products.*',
            'sellable_stock' => $sellableStock,
            'dead_stock' => $totalIn(WarehouseType::DeadStock),
            'returns_stock' => $totalIn(WarehouseType::Returns),
            'sellable_intact_packs' => $totalIn(WarehouseType::Sellable, 'pack_change'),
            'dead_intact_packs' => $totalIn(WarehouseType::DeadStock, 'pack_change'),
        ])->selectRaw('(products.min_stock > 0 and ('.$sellableStock->toSql().') < products.min_stock) as is_below_minimum', $sellableStock->getBindings());
    }

    /**
     * What a search term is looked up as: the inch and foot marks (also the typographic ones) dropped and the spaces folded.
     * A pipe size is typed as 1" or 10' while the name says "Pipa pvc 1", so the mark would otherwise hide the very item
     * that was meant.
     */
    public static function normalizedSearchTerm(?string $term): string
    {
        return trim((string) preg_replace('/\s+/', ' ', str_replace(['"', '“', '”', '″', '＂', "'", '‘', '’', '′', '＇'], ' ', (string) $term)));
    }

    /**
     * Every word of the term must be found, in any order, in the name, the SKU, the barcode, the brand name or the category
     * name (a name does not always carry its brand, and rarely the word of its category: "cat" for an "Avian 192"). Names
     * are not written the same way twice ("Profil Hollow 350", "350 Profil"), so a search for "profil 350" has to find both.
     *
     * A size is found in any of its spellings (see {@see SearchSpellings}), but only in the name: a SKU, a brand or a
     * category is matched as typed.
     *
     * @param  Builder<Product>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        foreach (SearchSpellings::ofTerm(self::normalizedSearchTerm($term)) as $spellings) {
            $query->where(function (Builder $query) use ($spellings): void {
                $typed = LikePattern::contains($spellings[0]);

                $query->where(function (Builder $names) use ($spellings): void {
                    foreach ($spellings as $spelling) {
                        $names->orWhere('products.name', 'like', LikePattern::contains($spelling));
                    }
                })
                    ->orWhere('products.sku', 'like', $typed)
                    ->orWhere('products.barcode', 'like', $typed)
                    ->orWhereIn('products.brand_id', Brand::query()->where('name', 'like', $typed)->select('id'))
                    ->orWhereIn('products.category_id', Category::query()->where('name', 'like', $typed)->select('id'));
            });
        }
    }

    /**
     * Active products whose stock in the sellable warehouses is under their minimum.
     * Products without a minimum are never "low".
     *
     * @param  Builder<Product>  $query
     */
    public function scopeBelowMinimumStock(Builder $query): void
    {
        $query->where('is_active', true)->whereRaw(self::BELOW_MINIMUM_SQL, [WarehouseType::Sellable->value]);
    }
}
