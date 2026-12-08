<?php

namespace App\Services;

use App\Enums\WarehouseType;
use App\Exceptions\StockTransferException;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Store;
use App\Models\Warehouse;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Reads the items of another store, for the one thing that needs to: a store asking another for goods picks them from the
 * other store's own item list, with the stock it has as a hint. Read only; the cost price is never read.
 *
 * The other store is reached through a connection of its own that lives for one read. Tenancy is never initialized for it:
 * that would swap the default connection, the cache and the session over to the other store while the acting store is still
 * open.
 */
class StoreCatalogReader
{
    private const CONNECTION = 'store_catalog_reader';

    private const SEARCH_LIMIT = 20;

    /**
     * The other store's active items that match the typed text (name, SKU, barcode or brand), by name, with their units. With
     * `$isWithStock` each also carries the raw stock on that store's sellable shelf (`sellable_stock`, and
     * `sellable_intact_packs`), and the ones out of stock come last. Raw means what customer orders have set aside is not
     * taken off: it only helps to choose, the giver decides what it can send.
     *
     * @return Collection<int, Product>
     *
     * @throws StockTransferException when the other store's database cannot be reached
     */
    public function search(Store $store, string $term, bool $isWithStock = false): Collection
    {
        $term = trim($term);

        if ($term === '') {
            return new Collection;
        }

        // A typed % or _ is part of the name, not a wildcard.
        $contains = '%'.addcslashes($term, '%_\\').'%';

        return $this->reading($store, fn (string $connection): Collection => $this->activeProducts($connection)
            ->where(function (Builder $query) use ($contains, $connection): void {
                $query->where('products.name', 'like', $contains)
                    ->orWhere('products.sku', 'like', $contains)
                    ->orWhere('products.barcode', 'like', $contains)
                    ->orWhereIn('products.brand_id', DB::connection($connection)->table('brands')->where('name', 'like', $contains)->select('id'));
            })
            ->when($isWithStock, fn (Builder $query) => $this->withSellableStock($query, $connection))
            ->orderBy('products.name')
            ->limit(self::SEARCH_LIMIT)
            ->get());
    }

    /**
     * The other store's active items with these ids, with their units, by id. An id that is no longer an active item is left out.
     *
     * @param  list<int>  $productIds
     * @return Collection<int, Product>
     *
     * @throws StockTransferException when the other store's database cannot be reached
     */
    public function find(Store $store, array $productIds): Collection
    {
        return $this->reading($store, fn (string $connection): Collection => $this->activeProducts($connection)->whereKey($productIds)->get()->keyBy('id'));
    }

    /**
     * @return Builder<Product>
     */
    private function activeProducts(string $connection): Builder
    {
        return Product::on($connection)->with(['baseUnit', 'productUnits', 'brand'])->where('products.is_active', true);
    }

    /**
     * Adds the stock on the sellable shelf and puts the items out of stock last. It cannot reuse
     * {@see Product::scopeWithStockTotals()}: that reads `Stock` and `Warehouse` through the default connection, which is the
     * acting store's, not the one being read.
     *
     * @param  Builder<Product>  $query
     */
    private function withSellableStock(Builder $query, string $connection): void
    {
        $totalIn = fn (string $column) => Stock::on($connection)
            ->selectRaw("coalesce(sum(stocks.{$column}), 0)")
            ->whereColumn('stocks.product_id', 'products.id')
            ->whereIn('stocks.warehouse_id', Warehouse::on($connection)->select('id')->where('type', WarehouseType::Sellable));

        $query->addSelect(['products.*', 'sellable_stock' => $totalIn('quantity'), 'sellable_intact_packs' => $totalIn('intact_packs')])
            ->orderByRaw('(sellable_stock > 0) desc');
    }

    /**
     * Opens the connection to the other store, runs the read on it and closes it again, whatever the read does.
     *
     * @template T
     *
     * @param  Closure(string): T  $read  gets the connection name
     * @return T
     *
     * @throws StockTransferException
     */
    private function reading(Store $store, Closure $read): mixed
    {
        config(['database.connections.'.self::CONNECTION => $store->database()->connection()]);
        DB::purge(self::CONNECTION);

        try {
            return $read(self::CONNECTION);
        } catch (QueryException $exception) {
            throw StockTransferException::catalogUnavailable($store->name, $exception);
        } finally {
            DB::purge(self::CONNECTION);
        }
    }
}
