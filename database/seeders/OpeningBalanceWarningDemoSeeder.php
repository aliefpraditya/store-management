<?php

namespace Database\Seeders;

use App\Enums\StockOpnameReason;
use App\Enums\StockOpnameScope;
use App\Models\Product;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ProductService;
use App\Services\StockOpnameService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Sample data to see the warning of an opening-balance opname that replaces stock an item already has. Development data
 * only; run it on a test store, not on a store with real data. Safe to run again: it does nothing when its items exist.
 *
 * Three items, then one opname of "Stok awal" left open for counting:
 *  - DEMO-OPN-1 has 5 from an earlier opening balance and is already counted 10: the screen says it becomes 10, not 15.
 *  - DEMO-OPN-2 has 8 from an earlier opening balance and is not counted yet: the screen says it will be replaced.
 *  - DEMO-OPN-3 has no stock: no warning.
 *
 * Run it for one store: php artisan tenants:seed --tenants=mitra_bangunan_tamir --class='Database\Seeders\OpeningBalanceWarningDemoSeeder'
 */
class OpeningBalanceWarningDemoSeeder extends Seeder
{
    /** @var list<array{sku: string, name: string, earlierOpeningStock: int, countedNow: int|null}> */
    private const ITEMS = [
        ['sku' => 'DEMO-OPN-1', 'name' => 'Contoh Stok Awal: sudah 5, dihitung 10', 'earlierOpeningStock' => 5, 'countedNow' => 10],
        ['sku' => 'DEMO-OPN-2', 'name' => 'Contoh Stok Awal: sudah 8, belum dihitung', 'earlierOpeningStock' => 8, 'countedNow' => null],
        ['sku' => 'DEMO-OPN-3', 'name' => 'Contoh Stok Awal: belum ada stok', 'earlierOpeningStock' => 0, 'countedNow' => 4],
    ];

    public function run(ProductService $products, StockOpnameService $opnames): void
    {
        if (Product::withTrashed()->whereIn('sku', array_column(self::ITEMS, 'sku'))->exists()) {
            return;
        }

        $userId = User::query()->where('is_super_admin', true)->value('id') ?? throw new \RuntimeException('Create a super admin first: the opname needs a user.');
        Unit::query()->firstOrCreate(['code' => 'PCS'], ['name' => 'Pieces']);

        foreach (self::ITEMS as $item) {
            $products->create([
                'sku' => $item['sku'],
                'name' => $item['name'],
                'category' => ['name' => 'Contoh'],
                'brand' => null,
                'min_stock' => 0,
                'is_active' => true,
                'units' => [['unit' => ['code' => 'PCS'], 'conversion_factor' => 1, 'is_sellable' => true, 'cost_price' => 1000, 'selling_price' => 1500, 'is_default_sale' => true, 'is_sealed_pack' => false]],
            ]);
        }

        $warehouseId = Warehouse::query()->where('is_default', true)->value('id');
        $productsBySku = Product::query()->whereIn('sku', array_column(self::ITEMS, 'sku'))->get()->keyBy('sku');

        $this->postEarlierOpeningBalance($opnames, $userId, $warehouseId, $productsBySku);
        $this->openNewOpeningBalanceCount($opnames, $userId, $warehouseId, $productsBySku);
    }

    /**
     * @param  Collection<string, Product>  $productsBySku
     */
    private function postEarlierOpeningBalance(StockOpnameService $opnames, int $userId, int $warehouseId, $productsBySku): void
    {
        $items = array_values(array_filter(self::ITEMS, fn (array $item): bool => $item['earlierOpeningStock'] > 0));

        $opname = $this->newOpeningBalanceOpname($opnames, $userId, $warehouseId);

        foreach ($items as $item) {
            $opnames->addProduct($opname, $productsBySku[$item['sku']]);
        }

        $opnames->saveCounts($opname, array_map(fn (array $item): array => $this->countRow($opname, $productsBySku[$item['sku']], $item['earlierOpeningStock']), $items));
        $opnames->finishCounting($opname);
        $opnames->post($opname, $userId);
    }

    /**
     * @param  Collection<string, Product>  $productsBySku
     */
    private function openNewOpeningBalanceCount(StockOpnameService $opnames, int $userId, int $warehouseId, $productsBySku): void
    {
        $opname = $this->newOpeningBalanceOpname($opnames, $userId, $warehouseId);

        foreach (self::ITEMS as $item) {
            $opnames->addProduct($opname, $productsBySku[$item['sku']]);
        }

        $counted = array_values(array_filter(self::ITEMS, fn (array $item): bool => $item['countedNow'] !== null));

        $opnames->saveCounts($opname, array_map(fn (array $item): array => $this->countRow($opname, $productsBySku[$item['sku']], $item['countedNow']), $counted));
    }

    private function newOpeningBalanceOpname(StockOpnameService $opnames, int $userId, int $warehouseId): StockOpname
    {
        return $opnames->create([
            'client_uuid' => Str::uuid()->toString(),
            'warehouse_id' => $warehouseId,
            'opname_date' => now()->toDateString(),
            'scope' => StockOpnameScope::Selected->value,
            'reason_code' => StockOpnameReason::OpeningBalance->value,
        ], $userId)['opname'];
    }

    /**
     * @return array{item_id: int, parts: list<array{unit_code: string, quantity: string}>, reason_id: null, note: null}
     */
    private function countRow(StockOpname $opname, Product $product, int $quantity): array
    {
        return [
            'item_id' => StockOpnameItem::query()->where('stock_opname_id', $opname->id)->where('product_id', $product->id)->value('id'),
            'parts' => [['unit_code' => 'PCS', 'quantity' => (string) $quantity]],
            'reason_id' => null,
            'note' => null,
        ];
    }
}
