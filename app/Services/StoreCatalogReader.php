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
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

/**
 * Reads the items of another store: a store asking another for goods picks them from that store's item list, and a store
 * may start a new item from one of them ({@see ProductCopyService}). Read only. The cost price is shown only for the latter,
 * which has a permission of its own.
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

        return $this->reading($store, fn (string $connection): Collection => $this->activeProducts($connection)
            ->tap(fn (Builder $query) => $this->matching($query, $term, $connection))
            ->when($isWithStock, fn (Builder $query) => $this->withSellableStock($query, $connection))
            ->orderBy('products.name')
            ->limit(self::SEARCH_LIMIT)
            ->get());
    }

    /**
     * A page of the other store's active items by name, narrowed by the typed text when there is any, each with its category
     * and the stock on the sellable shelf. Damaged-goods items are left out: they only exist through that store's opnames.
     *
     * @return LengthAwarePaginator<int, Product>
     *
     * @throws StockTransferException when the other store's database cannot be reached
     */
    public function paginate(Store $store, string $term, int $perPage): LengthAwarePaginator
    {
        $term = trim($term);

        return $this->reading($store, fn (string $connection): LengthAwarePaginator => $this->activeProducts($connection)
            ->with('category')
            ->where('products.is_damaged_goods', false)
            ->when($term !== '', fn (Builder $query) => $this->matching($query, $term, $connection))
            ->orderBy('products.name')
            ->tap(fn (Builder $query) => $this->withSellableStock($query, $connection))
            ->paginate($perPage)
            ->withQueryString());
    }

    /**
     * One active item of the other store with its category, or null when it is not one that can be copied.
     *
     * @throws StockTransferException when the other store's database cannot be reached
     */
    public function findForCopy(Store $store, int $productId): ?Product
    {
        return $this->reading($store, fn (string $connection): ?Product => $this->activeProducts($connection)
            ->with('category')
            ->where('products.is_damaged_goods', false)
            ->find($productId));
    }

    /**
     * @param  Builder<Product>  $query
     */
    private function matching(Builder $query, string $term, string $connection): void
    {
        $contains = LikePattern::contains($term);

        $query->where(function (Builder $query) use ($contains, $connection): void {
            $query->where('products.name', 'like', $contains)
                ->orWhere('products.sku', 'like', $contains)
                ->orWhere('products.barcode', 'like', $contains)
                ->orWhereIn('products.brand_id', DB::connection($connection)->table('brands')->where('name', 'like', $contains)->select('id'));
        });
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
