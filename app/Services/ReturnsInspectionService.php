<?php

namespace App\Services;

use App\Enums\StockOpnameReason;
use App\Enums\StockOpnameScope;
use App\Enums\StockOpnameStatus;
use App\Enums\WarehouseType;
use App\Exceptions\StockOpnameException;
use App\Models\Stock;
use App\Models\StockOpname;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Returned goods wait in a returns warehouse until an opname of it (an inspection) decides where each one goes. This
 * tells what is still waiting, so the dashboard and the opname pages can remind someone, and starts that inspection.
 * Must run while the store's tenancy is initialized.
 *
 * @phpstan-type WaitingProduct array{name: string, sku: string, quantity: string, unit: string}
 * @phpstan-type WaitingWarehouse array{warehouse_id: int, warehouse_name: string, products_count: int, products: list<WaitingProduct>, opname_url: string|null, start_url: string}
 */
class ReturnsInspectionService
{
    public function __construct(private readonly StockOpnameService $opnames) {}

    /**
     * How many kinds of goods wait in the returns warehouses, one per product and warehouse.
     */
    public function waitingCount(): int
    {
        return $this->waitingStocks()->count();
    }

    /**
     * What waits, per returns warehouse that has something. Every warehouse says how many kinds of goods wait, the first
     * few of them by name, and where to continue the inspection when one is already going.
     *
     * @return list<WaitingWarehouse>
     */
    public function waitingByWarehouse(int $productLimit): array
    {
        return Warehouse::query()
            ->where('type', WarehouseType::Returns)
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Warehouse $warehouse): ?array => $this->waitingIn($warehouse, $productLimit))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Opens the inspection of a returns warehouse. One that is still being counted or reviewed is returned instead of a
     * second one, since the goods it holds cannot be in two opnames.
     *
     * @throws StockOpnameException when the warehouse is not a returns warehouse, or nothing in it is free to be inspected
     */
    public function start(Warehouse $warehouse, int $userId): StockOpname
    {
        if (! $warehouse->isReturns()) {
            throw StockOpnameException::onlyReturnsWarehouseIsInspected();
        }

        return DB::transaction(function () use ($warehouse, $userId): StockOpname {
            // Two clicks at once would both find no opname; the warehouse row makes the second one wait and see the first.
            Warehouse::query()->lockForUpdate()->findOrFail($warehouse->id);

            $activeOpname = $this->activeInspectionOf($warehouse);

            if ($activeOpname !== null) {
                return $activeOpname;
            }

            ['opname' => $opname] = $this->opnames->create([
                'client_uuid' => Str::uuid()->toString(),
                'warehouse_id' => $warehouse->id,
                'opname_date' => today()->toDateString(),
                'scope' => StockOpnameScope::Selected->value,
                'reason_code' => StockOpnameReason::ReturnsCheck->value,
            ], $userId);

            if (! $opname->items()->exists()) {
                throw StockOpnameException::nothingToInspectInReturns();
            }

            return $opname;
        });
    }

    /**
     * @return Builder<Stock>
     */
    private function waitingStocks(?Warehouse $warehouse = null): Builder
    {
        return Stock::query()
            ->where('quantity', '>', 0)
            ->when(
                $warehouse,
                fn (Builder $stocks, Warehouse $only) => $stocks->where('warehouse_id', $only->id),
                fn (Builder $stocks) => $stocks->whereIn('warehouse_id', Warehouse::query()->where('type', WarehouseType::Returns)->where('is_active', true)->select('id')),
            );
    }

    /**
     * @return WaitingWarehouse|null null when nothing waits in the warehouse
     */
    private function waitingIn(Warehouse $warehouse, int $productLimit): ?array
    {
        $productsCount = $this->waitingStocks($warehouse)->count();

        if ($productsCount === 0) {
            return null;
        }

        $products = $this->waitingStocks($warehouse)
            ->join('products', 'products.id', '=', 'stocks.product_id')
            ->with('product')
            ->orderBy('products.name')
            ->limit($productLimit)
            ->get('stocks.*')
            ->map(fn (Stock $stock): array => [
                'name' => $stock->product->name,
                'sku' => $stock->product->sku,
                'quantity' => rtrim(rtrim((string) $stock->quantity, '0'), '.'),
                'unit' => $stock->product->base_unit_code,
            ])
            ->all();

        $activeOpname = $this->activeInspectionOf($warehouse);

        return [
            'warehouse_id' => $warehouse->id,
            'warehouse_name' => $warehouse->name,
            'products_count' => $productsCount,
            'products' => $products,
            'opname_url' => $activeOpname === null ? null : route('tenant.stock-opnames.show', ['tenant' => tenant('code'), 'stock_opname' => $activeOpname->id]),
            'start_url' => route('tenant.stock-opnames.returns-check.start', ['tenant' => tenant('code'), 'warehouse' => $warehouse->id]),
        ];
    }

    private function activeInspectionOf(Warehouse $warehouse): ?StockOpname
    {
        return StockOpname::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('reason_code', StockOpnameReason::ReturnsCheck)
            ->whereIn('status', StockOpnameStatus::activeValues())
            ->latest('id')
            ->first();
    }
}
