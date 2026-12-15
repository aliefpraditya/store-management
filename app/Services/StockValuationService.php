<?php

namespace App\Services;

use App\Enums\StockValuationFilter;
use App\Enums\WarehouseType;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockLayer;
use App\Models\Warehouse;
use App\Services\Concerns\PaginatesReportRows;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * What the stock is worth by its FIFO layers: every layer that still has goods left is worth what is left of it times its cost
 * per base unit (purchase price and freight kept apart), so the figure is what the goods on the shelf really cost, not the
 * last purchase price that {@see StockReportService} uses. A layer whose cost was not read from a purchase (opening stock, a
 * surplus found by a count) is a stand-in, and its worth is told apart as an estimate.
 *
 * The worth of a past day is worked out again, not read from a copy kept that day: a layer remembers what it held at the start and
 * every take and put-back with the moment of the movement, so what was left of it at any moment follows. It can only reach back to
 * the first layer; before the layers began there is nothing to value.
 *
 * A product's layers should add up to its stock in every warehouse; where they do not, the value is wrong by that much, so such a
 * product is flagged (`has_mismatch`) and counted. Money is returned as decimal strings. Must run while the store's tenancy is
 * initialized.
 *
 * @phpstan-import-type ReportPage from PaginatesReportRows
 */
class StockValuationService
{
    use PaginatesReportRows;

    /** How many products the table may show per page, the first being the one it starts with. */
    public const PER_PAGE_OPTIONS = [15, 30, 50];

    /** How many layers the page of one product lists at a time. */
    public const LAYERS_PER_PAGE = 25;

    /**
     * What the table of products can be ordered by, named as the columns of its rows, and the SQL that orders by it. The first is
     * the order the table starts in. A product without layers has no oldest layer and comes last.
     */
    private const SORT_SQL = [
        'name' => 'products.name',
        'layer_value' => 'layer_value',
        'layer_quantity' => 'layer_quantity',
        'oldest_entered_at' => 'oldest_entered_at is null, oldest_entered_at',
    ];

    /**
     * What the layers are read from, as SQL for a `from`, named `stock_layers` so every query reads the same columns. For now it is
     * the table itself; for a past day it is the layers that had come in by the end of that day, each with what was left of it then:
     * what it held at the start less what was taken from it, plus what was put back, counting only the movements up to that moment.
     * The day is a date this class formatted, so it is safe to write into the SQL.
     */
    private function layersFrom(?CarbonImmutable $asOf): string
    {
        if ($asOf === null) {
            return 'stock_layers';
        }

        $endOfDay = $asOf->endOfDay()->toDateTimeString();

        return <<<SQL
            (select layer.id, layer.product_id, layer.warehouse_id, layer.entered_at, layer.original_quantity,
                layer.original_quantity - coalesce((
                    select sum(case allocation.direction when 'consume' then allocation.quantity else -allocation.quantity end)
                    from stock_layer_allocations allocation
                    join stock_movements movement on movement.id = allocation.stock_movement_id
                    where allocation.stock_layer_id = layer.id and movement.moved_at <= '{$endOfDay}'), 0) as remaining_quantity,
                layer.purchase_cost, layer.freight_cost, layer.unit_cost, layer.is_cost_estimated, layer.source_movement_id,
                layer.created_at, layer.updated_at
            from stock_layers layer where layer.entered_at <= '{$endOfDay}') as stock_layers
        SQL;
    }

    /**
     * What the stock is read from, as SQL for a `from`, named `stocks`: the table for now; for a past day the balance of the ledger
     * up to the end of that day, per product and warehouse (the table only knows the balance of now).
     */
    private function stocksFrom(?CarbonImmutable $asOf): string
    {
        if ($asOf === null) {
            return 'stocks';
        }

        $endOfDay = $asOf->endOfDay()->toDateTimeString();

        return "(select product_id, warehouse_id, sum(quantity) as quantity from stock_movements where moved_at <= '{$endOfDay}' group by product_id, warehouse_id) as stocks";
    }

    /** Whether the product has goods left in any layer. */
    private function hasLayersSql(?CarbonImmutable $asOf): string
    {
        return "exists (select 1 from {$this->layersFrom($asOf)} where stock_layers.product_id = products.id and stock_layers.remaining_quantity > 0)";
    }

    private function hasStockSql(?CarbonImmutable $asOf): string
    {
        return "exists (select 1 from {$this->stocksFrom($asOf)} where stocks.product_id = products.id and stocks.quantity != 0)";
    }

    /** Whether, in any warehouse, what the stock says differs from what the layers hold. */
    private function hasMismatchSql(?CarbonImmutable $asOf): string
    {
        return <<<SQL
            exists (select 1 from warehouses where
                coalesce((select sum(stocks.quantity) from {$this->stocksFrom($asOf)} where stocks.product_id = products.id and stocks.warehouse_id = warehouses.id), 0)
                != coalesce((select sum(stock_layers.remaining_quantity) from {$this->layersFrom($asOf)} where stock_layers.product_id = products.id and stock_layers.warehouse_id = warehouses.id), 0))
        SQL;
    }

    /**
     * The headline figures: what all the layers are worth and how that splits into purchase price and freight, how much of it is
     * only an estimate, what each kind of warehouse holds, and how many products have layers that do not add up to their stock.
     * With `$asOf` they are those of the end of that day, worked out again from what the layers held then.
     *
     * @return array{total_value: string, purchase_value: string, freight_value: string, estimated_value: string, sellable_value: string, dead_stock_value: string, returns_value: string, products_count: int, layers_count: int, mismatched_products_count: int}
     */
    public function summary(?CarbonImmutable $asOf = null): array
    {
        $figures = StockLayer::query()->toBase()
            ->fromRaw($this->layersFrom($asOf))
            ->join('warehouses', 'warehouses.id', '=', 'stock_layers.warehouse_id')
            ->where('stock_layers.remaining_quantity', '>', 0)
            ->selectRaw(<<<'SQL'
                count(distinct stock_layers.product_id) as products_count,
                count(*) as layers_count,
                coalesce(sum(stock_layers.remaining_quantity * stock_layers.unit_cost), 0) as total_value,
                coalesce(sum(stock_layers.remaining_quantity * stock_layers.purchase_cost), 0) as purchase_value,
                coalesce(sum(stock_layers.remaining_quantity * stock_layers.freight_cost), 0) as freight_value,
                coalesce(sum(case when stock_layers.is_cost_estimated = 1 then stock_layers.remaining_quantity * stock_layers.unit_cost else 0 end), 0) as estimated_value,
                coalesce(sum(case when warehouses.type = ? then stock_layers.remaining_quantity * stock_layers.unit_cost else 0 end), 0) as sellable_value,
                coalesce(sum(case when warehouses.type = ? then stock_layers.remaining_quantity * stock_layers.unit_cost else 0 end), 0) as dead_stock_value,
                coalesce(sum(case when warehouses.type = ? then stock_layers.remaining_quantity * stock_layers.unit_cost else 0 end), 0) as returns_value
            SQL, [WarehouseType::Sellable->value, WarehouseType::DeadStock->value, WarehouseType::Returns->value])
            ->first();

        return [
            'total_value' => $this->money($figures->total_value),
            'purchase_value' => $this->money($figures->purchase_value),
            'freight_value' => $this->money($figures->freight_value),
            'estimated_value' => $this->money($figures->estimated_value),
            'sellable_value' => $this->money($figures->sellable_value),
            'dead_stock_value' => $this->money($figures->dead_stock_value),
            'returns_value' => $this->money($figures->returns_value),
            'products_count' => (int) $figures->products_count,
            'layers_count' => (int) $figures->layers_count,
            'mismatched_products_count' => $this->valuedProducts($asOf)->toBase()->where('has_mismatch', true)->count(),
        ];
    }

    /**
     * The day the first layer came in, or `null` while there is none: a past day before it is one the layers know nothing of, so
     * the stock then reads as worth nothing only on paper.
     */
    public function layersStartOn(): ?string
    {
        $firstEnteredAt = StockLayer::query()->min('entered_at');

        return $firstEnteredAt === null ? null : CarbonImmutable::parse($firstEnteredAt)->toDateString();
    }

    /**
     * What the table of products can be ordered by.
     *
     * @return list<string>
     */
    public static function productSorts(): array
    {
        return array_keys(self::SORT_SQL);
    }

    /**
     * One page of the products that hold goods in a layer or in stock, in the order asked (`$sort` is one of
     * {@see self::productSorts()}, `$direction` `asc` or `desc`; products that tie keep a stable order by name), narrowed by a
     * search on the name or SKU, a category and a condition. A page past the last one gives the last. Every product carries
     * `layer_quantity`, `layer_value`, `estimated_value`, `oldest_entered_at`, `stock_quantity` and `has_mismatch`, with its category loaded.
     * With `$asOf` they are those of the end of that day, the stock being the balance of the ledger then.
     *
     * @return LengthAwarePaginator<int, Product>
     */
    public function productsPage(string $search, ?int $categoryId, ?StockValuationFilter $filter, string $sort, string $direction, int $page, int $perPage, ?CarbonImmutable $asOf = null): LengthAwarePaginator
    {
        $products = $this->valuedProducts($asOf)
            ->search($search)
            ->when($categoryId, fn (Builder $query, int $categoryId) => $query->where('products.category_id', $categoryId))
            ->when($filter, fn (Builder $query, StockValuationFilter $filter) => $filter->narrow($query))
            ->with('category')
            ->orderByRaw(self::SORT_SQL[$sort].' '.($direction === 'desc' ? 'desc' : 'asc'))
            ->orderBy('products.name')
            ->orderBy('products.id');

        return $this->clampedPage($products, $page, $perPage);
    }

    /**
     * What one product's layers come to: the quantity and worth of what is left (`average_cost` is the worth per base unit), how
     * much of it is an estimate, and, per warehouse that holds or owes anything, the stock against what the layers hold, so a
     * layer that does not add up shows where.
     *
     * @return array{layer_quantity: string, layer_value: string, estimated_value: string, average_cost: string, warehouses: list<array{id: int, name: string, stock_quantity: string, layer_quantity: string, layer_value: string, is_mismatch: bool}>}
     */
    public function productFigures(Product $product, ?CarbonImmutable $asOf = null): array
    {
        $layers = StockLayer::query()->toBase()
            ->fromRaw($this->layersFrom($asOf))
            ->where('product_id', $product->id)
            ->where('remaining_quantity', '>', 0)
            ->selectRaw('warehouse_id, sum(remaining_quantity) as layer_quantity, sum(remaining_quantity * unit_cost) as layer_value, sum(case when is_cost_estimated = 1 then remaining_quantity * unit_cost else 0 end) as estimated_value')
            ->groupBy('warehouse_id')
            ->get()
            ->keyBy('warehouse_id');
        $stocks = Stock::query()->toBase()->fromRaw($this->stocksFrom($asOf))->where('product_id', $product->id)->pluck('quantity', 'warehouse_id');

        $quantity = BigDecimal::zero();
        $value = BigDecimal::zero();
        $estimated = BigDecimal::zero();
        $warehouses = [];

        foreach (Warehouse::query()->orderBy('id')->get() as $warehouse) {
            $held = $layers->get($warehouse->id);
            $layerQuantity = BigDecimal::of((string) ($held->layer_quantity ?? 0));
            $stockQuantity = BigDecimal::of((string) ($stocks[$warehouse->id] ?? 0));

            $quantity = $quantity->plus($layerQuantity);
            $value = $value->plus((string) ($held->layer_value ?? 0));
            $estimated = $estimated->plus((string) ($held->estimated_value ?? 0));

            if ($layerQuantity->isZero() && $stockQuantity->isZero()) {
                continue;
            }

            $warehouses[] = [
                'id' => $warehouse->id,
                'name' => $warehouse->name,
                'stock_quantity' => $this->quantity($stockQuantity),
                'layer_quantity' => $this->quantity($layerQuantity),
                'layer_value' => $this->money($held->layer_value ?? 0),
                'is_mismatch' => ! $layerQuantity->isEqualTo($stockQuantity),
            ];
        }

        return [
            'layer_quantity' => $this->quantity($quantity),
            'layer_value' => $this->money($value),
            'estimated_value' => $this->money($estimated),
            'average_cost' => self::averageCost($value, $quantity),
            'warehouses' => $warehouses,
        ];
    }

    /**
     * One page of a product's layers in the order they are taken (the oldest first), with their warehouse and the movement that
     * made them. Layers that have been used up are left out unless asked for. With `$asOf` the layers are those that had come in
     * by the end of that day, each with what was left of it then.
     *
     * @return LengthAwarePaginator<int, StockLayer>
     */
    public function layersPage(Product $product, bool $isIncludingUsedUp, int $page, ?CarbonImmutable $asOf = null): LengthAwarePaginator
    {
        $layers = StockLayer::query()
            ->fromRaw($this->layersFrom($asOf))
            ->where('product_id', $product->id)
            ->unless($isIncludingUsedUp, fn (Builder $query) => $query->where('remaining_quantity', '>', 0))
            ->with(['warehouse', 'sourceMovement'])
            ->orderBy('entered_at')
            ->orderBy('id');

        return $this->clampedPage($layers, $page, self::LAYERS_PER_PAGE);
    }

    /**
     * The products the report is about, each with the worth of its layers and its stock, as a table named `products` so the filters
     * and the order can read those columns like any other: the ones with goods in a layer or in stock.
     *
     * @return Builder<Product>
     */
    private function valuedProducts(?CarbonImmutable $asOf): Builder
    {
        $fromLayers = fn (string $aggregate): string => "(select {$aggregate} from {$this->layersFrom($asOf)} where stock_layers.product_id = products.id and stock_layers.remaining_quantity > 0)";

        $withFigures = Product::query()
            ->select('products.*')
            ->selectRaw($fromLayers('coalesce(sum(stock_layers.remaining_quantity), 0)').' as layer_quantity')
            ->selectRaw($fromLayers('coalesce(sum(stock_layers.remaining_quantity * stock_layers.unit_cost), 0)').' as layer_value')
            ->selectRaw($fromLayers('coalesce(sum(case when stock_layers.is_cost_estimated = 1 then stock_layers.remaining_quantity * stock_layers.unit_cost else 0 end), 0)').' as estimated_value')
            ->selectRaw($fromLayers('min(stock_layers.entered_at)').' as oldest_entered_at')
            ->selectRaw("(select coalesce(sum(stocks.quantity), 0) from {$this->stocksFrom($asOf)} where stocks.product_id = products.id) as stock_quantity")
            ->selectRaw($this->hasMismatchSql($asOf).' as has_mismatch')
            ->where(fn (Builder $products) => $products->whereRaw($this->hasLayersSql($asOf))->orWhereRaw($this->hasStockSql($asOf)));

        return Product::query()->fromSub($withFigures, 'products');
    }

    /**
     * What a base unit of the goods left costs on average: their worth over their quantity, `0.00` when nothing is left.
     */
    public static function averageCost(BigDecimal|string $value, BigDecimal|string $quantity): string
    {
        $quantity = BigDecimal::of((string) $quantity);
        $average = $quantity->isPositive() ? BigDecimal::of((string) $value)->dividedBy($quantity, 4, RoundingMode::HalfUp) : BigDecimal::zero();

        return (string) $average->toScale(2, RoundingMode::HalfUp);
    }

    private function quantity(BigDecimal|string|int|float|null $quantity): string
    {
        return (string) BigDecimal::of((string) ($quantity ?? 0))->toScale(3, RoundingMode::HalfUp);
    }

    private function money(BigDecimal|string|int|float|null $amount): string
    {
        return (string) BigDecimal::of((string) ($amount ?? 0))->toScale(2, RoundingMode::HalfUp);
    }
}
