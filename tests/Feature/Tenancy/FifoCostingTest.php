<?php

namespace Tests\Feature\Tenancy;

use App\Enums\PurchaseStatus;
use App\Enums\StockLayerDirection;
use App\Enums\StockMovementType;
use App\Models\CashShift;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Sale;
use App\Models\Stock;
use App\Models\StockLayer;
use App\Models\StockLayerAllocation;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\User;
use App\Services\SaleService;
use App\Services\StockLayers\LayerCost;
use App\Services\StockLayers\StockLayerHint;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class FifoCostingTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_fifo_costing';

    private Store $store;

    private User $cashier;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_fifo_costing', 'receipt_prefix' => 'TFC']);
        $this->cashier = $this->storeUser();
        $this->product = $this->sellableProduct('Semen', '0');
    }

    private function stock(): StockService
    {
        return app(StockService::class);
    }

    /** Goods come onto the main shelf at a known cost per base unit. */
    private function receive(string $quantity, string $purchaseCost, string $freightCost = '0'): StockMovement
    {
        return $this->store->run(fn (): StockMovement => $this->stock()->record(
            $this->product->id,
            $this->mainWarehouse()->id,
            StockMovementType::OpeningBalance,
            $quantity,
            layerHint: StockLayerHint::cost(new LayerCost($purchaseCost, $freightCost)),
        ));
    }

    private function issue(string $quantity, ?string $fallbackUnitCost = null): StockMovement
    {
        return $this->store->run(fn (): StockMovement => $this->stock()->record(
            $this->product->id,
            $this->mainWarehouse()->id,
            StockMovementType::Sale,
            '-'.$quantity,
            layerHint: $fallbackUnitCost === null ? null : StockLayerHint::fallbackCost($fallbackUnitCost),
        ));
    }

    /** @return list<string> the remaining quantity of each layer of the main shelf, oldest first */
    private function remainingOfLayers(): array
    {
        return $this->store->run(fn (): array => StockLayer::query()
            ->where('warehouse_id', $this->mainWarehouse()->id)
            ->orderBy('entered_at')->orderBy('id')
            ->pluck('remaining_quantity')
            ->map(fn ($quantity): string => (string) $quantity)
            ->all());
    }

    private function stockQuantity(): string
    {
        return $this->store->run(fn (): string => (string) Stock::query()->where('product_id', $this->product->id)->where('warehouse_id', $this->mainWarehouse()->id)->value('quantity'));
    }

    private function layersTotal(): string
    {
        return $this->store->run(fn (): string => number_format((float) StockLayer::query()->where('product_id', $this->product->id)->where('warehouse_id', $this->mainWarehouse()->id)->sum('remaining_quantity'), 3, '.', ''));
    }

    public function test_goods_that_come_in_make_a_layer_with_the_purchase_price_and_freight_apart(): void
    {
        $movement = $this->receive('1000', '60000', '3000');

        $layer = $this->store->run(fn (): StockLayer => StockLayer::query()->sole());

        $this->assertSame(['60000.0000', '3000.0000', '63000.0000', '1000.000', '1000.000', false], [
            $layer->purchase_cost, $layer->freight_cost, $layer->unit_cost, $layer->original_quantity, $layer->remaining_quantity, $layer->is_cost_estimated,
        ]);
        $this->assertSame('63000000.00', $movement->cost_total);
        $this->assertFalse($movement->is_cost_estimated);
    }

    public function test_goods_that_come_in_without_a_cost_are_costed_at_the_products_cost_price_and_marked_estimated(): void
    {
        $movement = $this->store->run(fn (): StockMovement => $this->stock()->record($this->product->id, $this->mainWarehouse()->id, StockMovementType::OpeningBalance, '10'));

        $layer = $this->store->run(fn (): StockLayer => StockLayer::query()->sole());

        $this->assertSame('6000.0000', $layer->unit_cost);
        $this->assertTrue($layer->is_cost_estimated);
        $this->assertSame('60000.00', $movement->cost_total);
        $this->assertTrue($movement->is_cost_estimated);
    }

    /** @param  array<string, mixed>  $purchaseAttributes */
    private function purchaseWithLine(string $baseUnitCost, array $purchaseAttributes = [], bool $isConfirmed = true): Purchase
    {
        return $this->store->run(function () use ($baseUnitCost, $purchaseAttributes, $isConfirmed): Purchase {
            $purchase = $isConfirmed ? Purchase::factory()->ordered()->create($purchaseAttributes) : Purchase::factory()->create($purchaseAttributes);
            PurchaseItem::factory()->create(['purchase_id' => $purchase->id, 'product_id' => $this->product->id, 'base_unit_cost' => $baseUnitCost]);

            return $purchase;
        });
    }

    private function unitCostOfOpeningLayer(): string
    {
        $this->store->run(fn (): StockMovement => $this->stock()->record($this->product->id, $this->mainWarehouse()->id, StockMovementType::OpeningBalance, '10'));

        return $this->store->run(fn (): string => (string) StockLayer::query()->sole()->unit_cost);
    }

    public function test_goods_counted_in_are_costed_at_the_latest_purchase_of_the_product_when_there_is_one(): void
    {
        $this->purchaseWithLine('5000', ['purchase_date' => '2026-11-01']);
        $this->purchaseWithLine('7250', ['purchase_date' => '2026-11-10']);
        $this->purchaseWithLine('4000', ['purchase_date' => '2026-10-01']);

        $this->assertSame('7250.0000', $this->unitCostOfOpeningLayer());
        $this->assertTrue($this->store->run(fn (): bool => StockLayer::query()->sole()->is_cost_estimated));
    }

    public function test_a_draft_or_cancelled_purchase_does_not_set_the_cost_of_goods_counted_in(): void
    {
        $this->purchaseWithLine('9999', isConfirmed: false);
        $this->purchaseWithLine('8888', ['status' => PurchaseStatus::Cancelled]);

        $this->assertSame('6000.0000', $this->unitCostOfOpeningLayer());
    }

    public function test_goods_go_out_of_the_oldest_layer_first_and_what_they_cost_is_the_sum_of_what_was_taken(): void
    {
        $this->receive('8', '100000');
        $this->receive('22', '72875');

        $firstSale = $this->issue('10');

        $this->assertSame('945750.00', $firstSale->cost_total);
        $this->assertFalse($firstSale->is_cost_estimated);
        $this->assertSame(['0.000', '20.000'], $this->remainingOfLayers());
        $this->assertSame(
            [['consume', '8.000'], ['consume', '2.000']],
            $this->store->run(fn () => StockLayerAllocation::query()->where('stock_movement_id', $firstSale->id)->orderBy('id')->get()->map(fn (StockLayerAllocation $allocation): array => [$allocation->direction->value, $allocation->quantity])->all()),
        );

        $secondSale = $this->issue('5');

        $this->assertSame('364375.00', $secondSale->cost_total);
        $this->assertSame(['0.000', '15.000'], $this->remainingOfLayers());
        $this->assertSame($this->stockQuantity(), $this->layersTotal());
    }

    public function test_goods_that_no_layer_holds_are_costed_at_the_fallback_and_marked_estimated(): void
    {
        $product = $this->sellableProduct('Cat', '10');

        $movement = $this->store->run(fn (): StockMovement => $this->stock()->record($product->id, $this->mainWarehouse()->id, StockMovementType::Sale, '-4', layerHint: StockLayerHint::fallbackCost('5000')));

        $this->assertSame('20000.00', $movement->cost_total);
        $this->assertTrue($movement->is_cost_estimated);
        $this->assertSame(0, $this->store->run(fn (): int => StockLayerAllocation::query()->where('stock_movement_id', $movement->id)->count()));
        $this->assertSame('6.000', $this->store->run(fn (): string => (string) Stock::query()->where('product_id', $product->id)->value('quantity')));
    }

    public function test_a_take_that_is_partly_beyond_the_layers_costs_the_rest_at_the_fallback(): void
    {
        $this->receive('3', '7000');

        $movement = $this->issue('5', '6000');

        $this->assertSame('33000.00', $movement->cost_total);
        $this->assertTrue($movement->is_cost_estimated);
        $this->assertSame(['0.000'], $this->remainingOfLayers());
    }

    public function test_a_sale_is_costed_from_the_layers_and_remembers_the_movement_that_took_it_out(): void
    {
        $this->receive('8', '5000');
        $this->receive('22', '6000');
        $shift = $this->openShiftFor($this->cashier);

        $sale = $this->sell($shift, 10, 100000);

        $item = $this->store->run(fn () => $sale->items()->sole());
        $this->assertSame('52000.00', $item->cost_total);
        $this->assertFalse($item->is_cost_estimated);
        $this->assertNotNull($item->stock_movement_id);
        $this->assertSame(['0.000', '20.000'], $this->remainingOfLayers());

        $secondSale = $this->sell($shift, 15, 150000);

        $this->assertSame('90000.00', $this->store->run(fn () => $secondSale->items()->sole()->cost_total));
        $this->assertSame('5.000', $this->stockQuantity());
        $this->assertSame($this->stockQuantity(), $this->layersTotal());
    }

    public function test_putting_goods_back_refills_the_layers_they_came_from_the_last_taken_first(): void
    {
        $this->receive('8', '5000');
        $this->receive('22', '6000');
        $taken = $this->issue('10');

        $back = $this->store->run(fn (): StockMovement => $this->stock()->record(
            $this->product->id, $this->mainWarehouse()->id, StockMovementType::SaleReturn, '3', layerHint: StockLayerHint::restoring($taken->id),
        ));

        $this->assertSame(['1.000', '22.000'], $this->remainingOfLayers());
        $this->assertSame('17000.00', $back->cost_total);
        $this->assertSame(
            [StockLayerDirection::Restore->value],
            $this->store->run(fn () => StockLayerAllocation::query()->where('stock_movement_id', $back->id)->pluck('direction')->map(fn ($direction) => $direction->value)->unique()->values()->all()),
        );
        $this->assertSame($this->stockQuantity(), $this->layersTotal());
    }

    public function test_goods_can_only_be_put_back_up_to_what_was_taken_and_the_rest_makes_a_new_layer_at_the_average_cost(): void
    {
        $this->receive('8', '5000');
        $this->receive('22', '6000');
        $taken = $this->issue('10');

        $this->store->run(fn () => $this->stock()->record($this->product->id, $this->mainWarehouse()->id, StockMovementType::SaleReturn, '10', layerHint: StockLayerHint::restoring($taken->id)));
        $this->assertSame(['8.000', '22.000'], $this->remainingOfLayers());

        $extra = $this->store->run(fn (): StockMovement => $this->stock()->record($this->product->id, $this->mainWarehouse()->id, StockMovementType::SaleReturn, '2', layerHint: StockLayerHint::restoring($taken->id)));

        $this->assertSame(['8.000', '22.000', '2.000'], $this->remainingOfLayers());
        $this->assertSame('10400.00', $extra->cost_total);
        $this->assertTrue($extra->is_cost_estimated);
        $this->assertSame($this->stockQuantity(), $this->layersTotal());
    }

    public function test_goods_returned_to_another_warehouse_make_a_layer_there_at_the_average_cost_with_freight_kept_apart(): void
    {
        $this->receive('10', '60000', '3000');
        $taken = $this->issue('4');
        $returnsWarehouse = $this->returnsWarehouse();

        $this->store->run(fn () => $this->stock()->record($this->product->id, $returnsWarehouse->id, StockMovementType::SaleReturn, '4', layerHint: StockLayerHint::restoring($taken->id)));

        $layer = $this->store->run(fn (): StockLayer => StockLayer::query()->where('warehouse_id', $returnsWarehouse->id)->sole());

        $this->assertSame(['60000.0000', '3000.0000', '63000.0000', '4.000'], [$layer->purchase_cost, $layer->freight_cost, $layer->unit_cost, $layer->remaining_quantity]);
        $this->assertSame(['6.000'], $this->remainingOfLayers());
    }

    public function test_putting_back_goods_whose_movement_is_unknown_makes_a_layer_at_the_products_cost_price(): void
    {
        $this->store->run(fn () => $this->stock()->record($this->product->id, $this->mainWarehouse()->id, StockMovementType::SaleVoid, '5', layerHint: StockLayerHint::restoring(null)));

        $layer = $this->store->run(fn (): StockLayer => StockLayer::query()->sole());

        $this->assertSame('6000.0000', $layer->unit_cost);
        $this->assertTrue($layer->is_cost_estimated);
    }

    public function test_a_change_that_only_moves_packs_leaves_the_layers_alone(): void
    {
        $this->receive('10', '5000');

        $this->store->run(fn () => $this->stock()->record($this->product->id, $this->mainWarehouse()->id, StockMovementType::OpnameAdjustment, '0', note: 'packs only'));

        $this->assertSame(1, $this->store->run(fn (): int => StockLayer::query()->count()));
        $this->assertSame(['10.000'], $this->remainingOfLayers());
    }

    public function test_the_opening_layers_migration_turns_the_stock_on_the_shelves_into_estimated_layers(): void
    {
        $paint = $this->sellableProduct('Cat', '12');
        $empty = $this->sellableProduct('Kuas', '0');
        $migration = require database_path('migrations/tenant/2026_11_26_094958_create_opening_stock_layers.php');

        $this->store->run(fn () => $migration->up());

        $layers = $this->store->run(fn () => StockLayer::query()->get());

        $this->assertCount(1, $layers);
        $this->assertSame($paint->id, $layers[0]->product_id);
        $this->assertSame(['12.000', '6000.0000', '0.0000', true], [$layers[0]->remaining_quantity, $layers[0]->unit_cost, $layers[0]->freight_cost, $layers[0]->is_cost_estimated]);
        $this->assertNotContains($empty->id, $layers->pluck('product_id')->all());
    }

    /** One brush-sized sale of `$quantity` base pieces, paid in cash. */
    private function sell(CashShift $shift, int $quantity, int $amount): Sale
    {
        return $this->store->run(fn (): Sale => app(SaleService::class)->create($shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'items' => [['product_unit_id' => $this->unitOf($this->product, 'PCS')->id, 'quantity' => $quantity]],
            'payments' => [['method' => 'cash', 'amount' => $amount]],
        ]));
    }
}
