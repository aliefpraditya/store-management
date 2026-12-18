<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Stock;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Finds where the stock of a store and its ledger disagree: per product and warehouse, `stocks.quantity` must equal the sum of the
 * `stock_movements.quantity` and `stocks.intact_packs` the sum of their `pack_change`. Only {@see StockService} writes either, so a
 * difference means something wrote around it. It only looks, it never corrects, since which of the two is right is for a person to
 * decide (and the fix is a stock count). Must run while the store's tenancy is initialized.
 *
 * @phpstan-type Mismatch array{product_id: int, product_sku: string|null, product_name: string, warehouse_id: int, warehouse_name: string, stock_quantity: string, ledger_quantity: string, difference: string, stock_packs: int, ledger_packs: int}
 */
class StockLedgerConsistencyService
{
    /**
     * Every product and warehouse where the ledger does not add up to the stock, ordered by product name and then warehouse. A pair
     * that has movements but no stock row counts as stock zero, and a stock row with no movements as a ledger of zero.
     *
     * @return list<Mismatch>
     */
    public function mismatches(): array
    {
        $ledger = StockMovement::query()->toBase()
            ->selectRaw('product_id, warehouse_id, sum(quantity) as quantity, sum(pack_change) as packs')
            ->groupBy('product_id', 'warehouse_id')
            ->get()
            ->mapWithKeys(fn (object $movements): array => [$this->key($movements->product_id, $movements->warehouse_id) => ['quantity' => (string) $movements->quantity, 'packs' => (int) $movements->packs]])
            ->all();
        $stocks = Stock::query()->toBase()
            ->get(['product_id', 'warehouse_id', 'quantity', 'intact_packs'])
            ->mapWithKeys(fn (object $stock): array => [$this->key($stock->product_id, $stock->warehouse_id) => ['quantity' => (string) $stock->quantity, 'packs' => (int) $stock->intact_packs]])
            ->all();

        $differing = [];

        foreach (array_keys($ledger + $stocks) as $key) {
            $stock = $stocks[$key] ?? ['quantity' => '0', 'packs' => 0];
            $movements = $ledger[$key] ?? ['quantity' => '0', 'packs' => 0];

            if (! BigDecimal::of($stock['quantity'])->isEqualTo($movements['quantity']) || $stock['packs'] !== $movements['packs']) {
                [$productId, $warehouseId] = array_map('intval', explode(':', $key));
                $differing[] = ['productId' => $productId, 'warehouseId' => $warehouseId, 'stock' => $stock, 'ledger' => $movements];
            }
        }

        return $this->described($differing);
    }

    /**
     * @param  list<array{productId: int, warehouseId: int, stock: array{quantity: string, packs: int}, ledger: array{quantity: string, packs: int}}>  $differing
     * @return list<Mismatch>
     */
    private function described(array $differing): array
    {
        $products = Product::withTrashed()->whereIn('id', array_column($differing, 'productId'))->get(['id', 'sku', 'name'])->keyBy('id');
        $warehouses = Warehouse::query()->pluck('name', 'id');

        $mismatches = array_map(fn (array $pair): array => [
            'product_id' => $pair['productId'],
            'product_sku' => $products->get($pair['productId'])?->sku,
            'product_name' => $products->get($pair['productId'])?->name ?? "#{$pair['productId']}",
            'warehouse_id' => $pair['warehouseId'],
            'warehouse_name' => $warehouses->get($pair['warehouseId']) ?? "#{$pair['warehouseId']}",
            'stock_quantity' => $this->quantity(BigDecimal::of($pair['stock']['quantity'])),
            'ledger_quantity' => $this->quantity(BigDecimal::of($pair['ledger']['quantity'])),
            'difference' => $this->quantity(BigDecimal::of($pair['ledger']['quantity'])->minus($pair['stock']['quantity'])),
            'stock_packs' => $pair['stock']['packs'],
            'ledger_packs' => $pair['ledger']['packs'],
        ], $differing);

        usort($mismatches, fn (array $a, array $b): int => [$a['product_name'], $a['product_id'], $a['warehouse_id']] <=> [$b['product_name'], $b['product_id'], $b['warehouse_id']]);

        return $mismatches;
    }

    private function key(int|string $productId, int|string $warehouseId): string
    {
        return "{$productId}:{$warehouseId}";
    }

    private function quantity(BigDecimal $quantity): string
    {
        return (string) $quantity->toScale(3, RoundingMode::HalfUp);
    }
}
