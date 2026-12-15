<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Stock;
use App\Models\StockLayer;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Finds where the stock of a store and its FIFO layers disagree: per product and warehouse, `stocks.quantity` must equal what
 * the layers hold (the sum of their `remaining_quantity`, a layer owed counting as a minus). It only looks, it never corrects, since
 * which of the two is right is for a person to decide (and the fix is a stock count). Must run while the store's tenancy is initialized.
 *
 * @phpstan-type Mismatch array{product_id: int, product_sku: string|null, product_name: string, warehouse_id: int, warehouse_name: string, stock_quantity: string, layer_quantity: string, difference: string}
 */
class StockLayerConsistencyService
{
    /**
     * Every product and warehouse where the layers do not add up to the stock, ordered by product name and then warehouse. A pair
     * that has layers but no stock row counts as stock zero, and a stock row with no layers as layers zero.
     *
     * @return list<Mismatch>
     */
    public function mismatches(): array
    {
        $layerQuantities = StockLayer::query()->toBase()
            ->selectRaw('product_id, warehouse_id, sum(remaining_quantity) as quantity')
            ->groupBy('product_id', 'warehouse_id')
            ->get()
            ->mapWithKeys(fn (object $layers): array => [$this->key($layers->product_id, $layers->warehouse_id) => (string) $layers->quantity])
            ->all();
        $stockQuantities = Stock::query()->toBase()
            ->get(['product_id', 'warehouse_id', 'quantity'])
            ->mapWithKeys(fn (object $stock): array => [$this->key($stock->product_id, $stock->warehouse_id) => (string) $stock->quantity])
            ->all();

        $differing = [];

        foreach (array_keys($layerQuantities + $stockQuantities) as $key) {
            $stockQuantity = BigDecimal::of($stockQuantities[$key] ?? '0');
            $layerQuantity = BigDecimal::of($layerQuantities[$key] ?? '0');

            if (! $stockQuantity->isEqualTo($layerQuantity)) {
                [$productId, $warehouseId] = array_map('intval', explode(':', $key));
                $differing[] = compact('productId', 'warehouseId', 'stockQuantity', 'layerQuantity');
            }
        }

        return $this->described($differing);
    }

    /**
     * @param  list<array{productId: int, warehouseId: int, stockQuantity: BigDecimal, layerQuantity: BigDecimal}>  $differing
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
            'stock_quantity' => $this->quantity($pair['stockQuantity']),
            'layer_quantity' => $this->quantity($pair['layerQuantity']),
            'difference' => $this->quantity($pair['layerQuantity']->minus($pair['stockQuantity'])),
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
