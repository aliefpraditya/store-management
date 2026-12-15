<?php

namespace Tests\Feature\Tenancy;

use App\Enums\SalesGrouping;
use App\Enums\StockMovementType;
use App\Enums\UserRole;
use App\Exceptions\CodSaleException;
use App\Exceptions\SaleException;
use App\Exceptions\SaleReturnException;
use App\Http\Resources\SaleDetailResource;
use App\Models\CashShift;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockLayer;
use App\Models\StockMovement;
use App\Models\Store;
use App\Models\TintingTemplate;
use App\Models\TintingTemplateComponent;
use App\Models\User;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use App\Services\SalesReportService;
use App\Services\SaleVoidService;
use App\Services\StockLayers\LayerCost;
use App\Services\StockLayers\StockLayerHint;
use App\Services\StockService;
use App\Services\TintingTemplateService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

/**
 * A tinted paint: one receipt line priced from the Nippon system, with the base on the line and the colorants as components
 * that take stock and cost but are not sold. Every item here costs 6.000 a piece (see {@see BuildsCashierFixtures::sellableProduct()}).
 */
class TintingSaleTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_tinting_sale';

    private Store $store;

    private User $cashier;

    private CashShift $shift;

    private Product $base;

    private Product $colorantA;

    private Product $colorantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_tinting_sale', 'receipt_prefix' => 'TTS']);
        $this->cashier = $this->storeUser();
        $this->shift = $this->openShiftFor($this->cashier);
        $this->base = $this->sellableProduct('Cat Dasar', '10');
        $this->colorantA = $this->sellableProduct('Pewarna A', '100');
        $this->colorantB = $this->sellableProduct('Pewarna B', '100');
        $this->keepInTintingCategory($this->base, $this->colorantA, $this->colorantB);
    }

    /**
     * `$cans` cans of a mix that takes half a piece of base, 0.6 of colorant A and 0.1 of colorant B each, which the Nippon
     * system priced at 180.000 a can.
     *
     * @param  array<string, mixed>  $tinting
     * @return array<string, mixed>
     */
    private function tintedLine(array $tinting = [], string $cans = '1'): array
    {
        return [
            'product_unit_id' => $this->unitOf($this->base, 'PCS')->id,
            'quantity' => $cans,
            'tinting' => [
                'color_code' => '12 34',
                'color_name' => 'Biru Laut',
                'price' => '180000',
                'base_quantity' => '0.5',
                'components' => [
                    ['product_unit_id' => $this->unitOf($this->colorantA, 'PCS')->id, 'quantity' => '0.6'],
                    ['product_unit_id' => $this->unitOf($this->colorantB, 'PCS')->id, 'quantity' => '0.1'],
                ],
                ...$tinting,
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array<string, mixed>  $extra
     */
    private function sell(array $items, array $extra = []): Sale
    {
        return $this->store->run(fn (): Sale => app(SaleService::class)->create($this->shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'items' => $items,
            'payments' => [['method' => 'cash', 'amount' => 180000]],
            ...$extra,
        ]));
    }

    /** Goods come onto the main shelf as a FIFO layer at a known cost per base unit. */
    private function receiveLayer(Product $product, string $quantity, string $purchaseCost): void
    {
        $this->store->run(fn (): StockMovement => app(StockService::class)->record(
            $product->id,
            $this->mainWarehouse()->id,
            StockMovementType::OpeningBalance,
            $quantity,
            layerHint: StockLayerHint::cost(new LayerCost($purchaseCost, '0')),
        ));
    }

    /** @return list<string> the remaining quantity of each layer of the product on the main shelf, oldest first */
    private function remainingOfLayers(Product $product): array
    {
        return $this->store->run(fn (): array => StockLayer::query()
            ->where('product_id', $product->id)
            ->where('warehouse_id', $this->mainWarehouse()->id)
            ->orderBy('entered_at')->orderBy('id')
            ->pluck('remaining_quantity')
            ->map(fn ($quantity): string => (string) $quantity)
            ->all());
    }

    private function saleCount(): int
    {
        return $this->store->run(fn (): int => Sale::query()->count());
    }

    public function test_a_tinted_paint_is_one_line_at_the_nippon_price_with_the_colour_noted(): void
    {
        $sale = $this->sell([$this->tintedLine()]);

        $item = $sale->items->sole();
        $this->assertSame('180000.00', $sale->total);
        $this->assertSame(['180000.00', '180000.00', true, '1234', 'Biru Laut', '1.000', 'Kaleng'], [$item->subtotal, $item->unit_price, $item->is_manual_price, $item->color_code, $item->color_name, $item->quantity, $item->unit_name]);
        $this->assertSame(['0.500', '0.500'], [$item->conversion_snapshot, $item->base_quantity]);
    }

    public function test_several_cans_of_a_mix_multiply_the_price_the_stock_and_the_cost(): void
    {
        $sale = $this->sell([$this->tintedLine(cans: '3')], ['payments' => [['method' => 'cash', 'amount' => 540000]]]);

        $item = $sale->items->sole();
        $components = $this->store->run(fn () => $item->components()->orderBy('id')->get());

        $this->assertSame(['540000.00', '180000.00', '3.000', '1.500', '21600.00'], [$sale->total, $item->unit_price, $item->quantity, $item->base_quantity, $item->cost_total]);
        $this->assertSame([['1.800', '10800.00'], ['0.300', '1800.00']], $components->map(fn ($component): array => [$component->quantity, $component->cost_total])->all());
        $this->assertSame(['8.500', '98.200', '99.700'], [$this->stockInPieces($this->base), $this->stockInPieces($this->colorantA), $this->stockInPieces($this->colorantB)]);
    }

    public function test_the_cans_of_a_mix_must_be_a_whole_number(): void
    {
        $this->expectException(SaleException::class);
        $this->expectExceptionMessage('harus bilangan bulat');

        $this->sell([$this->tintedLine(cans: '1.5')]);
    }

    public function test_the_colorants_are_kept_on_the_line_and_the_cost_adds_the_base_and_every_colorant(): void
    {
        $sale = $this->sell([$this->tintedLine()]);

        $item = $sale->items->sole();
        $components = $this->store->run(fn () => $item->components()->orderBy('id')->get());

        $this->assertSame(['Pewarna A', '0.600', '3600.00'], [$components[0]->product_name, $components[0]->quantity, $components[0]->cost_total]);
        $this->assertSame(['Pewarna B', '0.100', '600.00'], [$components[1]->product_name, $components[1]->quantity, $components[1]->cost_total]);
        $this->assertSame('7200.00', $item->cost_total);
    }

    public function test_the_cost_of_a_tinted_line_is_what_the_layers_of_the_base_and_each_colorant_cost(): void
    {
        $this->receiveLayer($this->base, '5', '8000');
        $this->receiveLayer($this->colorantA, '100', '2000');

        $sale = $this->sell([$this->tintedLine()]);

        $item = $sale->items->sole();
        $components = $this->store->run(fn () => $item->components()->orderBy('id')->get());
        $baseMovement = $this->store->run(fn (): StockMovement => StockMovement::query()->findOrFail($item->stock_movement_id));

        $this->assertSame([$this->base->id, 'sale'], [$baseMovement->product_id, $baseMovement->type->value]);
        $this->assertSame(['1200.00', '600.00'], $components->map(fn ($component): string => $component->cost_total)->all());
        $this->assertSame('5800.00', $item->cost_total);
        $this->assertTrue($item->is_cost_estimated, 'colorant B has no layer, so its cost is a stand-in');
    }

    public function test_cans_that_empty_a_layer_of_the_base_cost_the_next_layer_too_and_are_not_an_estimate_when_every_part_has_layers(): void
    {
        $this->receiveLayer($this->base, '1', '8000');
        $this->receiveLayer($this->base, '2', '10000');
        $this->receiveLayer($this->colorantA, '100', '2000');
        $this->receiveLayer($this->colorantB, '50', '1000');

        $sale = $this->sell([$this->tintedLine(cans: '3')], ['payments' => [['method' => 'cash', 'amount' => 540000]]]);

        $costedLine = $sale->items->sole();
        $colorantCosts = $this->store->run(fn () => $costedLine->components()->orderBy('id')->pluck('cost_total')->all());

        $this->assertSame(['3600.00', '300.00'], $colorantCosts);
        $this->assertSame('16900.00', $costedLine->cost_total, '1 of the base at 8.000, 0.5 at 10.000, and the colorants from their own layers');
        $this->assertFalse($costedLine->is_cost_estimated);
        $this->assertSame(['0.000', '1.500'], $this->remainingOfLayers($this->base));
        $this->assertSame(['98.200'], $this->remainingOfLayers($this->colorantA));
        $this->assertSame(['49.700'], $this->remainingOfLayers($this->colorantB));
    }

    public function test_the_base_and_every_colorant_come_off_the_stock(): void
    {
        $this->sell([$this->tintedLine()]);

        $this->assertSame(['9.500', '99.400', '99.900'], [$this->stockInPieces($this->base), $this->stockInPieces($this->colorantA), $this->stockInPieces($this->colorantB)]);
        $this->assertSame(3, $this->store->run(fn (): int => StockMovement::query()->where('type', 'sale')->count()));
    }

    public function test_a_colorant_without_enough_stock_stops_the_whole_sale(): void
    {
        $line = $this->tintedLine(['components' => [['product_unit_id' => $this->unitOf($this->colorantA, 'PCS')->id, 'quantity' => '150']]]);

        try {
            $this->sell([$line]);
            $this->fail('The sale should have been refused.');
        } catch (SaleException $exception) {
            $this->assertStringContainsString('Stok Pewarna A tidak cukup', $exception->getMessage());
        }

        $this->assertSame(0, $this->saleCount());
        $this->assertSame(['10.000', '100.000'], [$this->stockInPieces($this->base), $this->stockInPieces($this->colorantA)]);
    }

    public function test_a_colorant_sold_on_its_own_and_mixed_in_counts_as_one_demand_on_its_stock(): void
    {
        $scarce = $this->sellableProduct('Pewarna Tipis', '1');
        $this->keepInTintingCategory($scarce);
        $scarceUnit = $this->unitOf($scarce, 'PCS');
        $tintedLine = $this->tintedLine(['components' => [['product_unit_id' => $scarceUnit->id, 'quantity' => '0.5']]]);

        $this->expectException(SaleException::class);
        $this->expectExceptionMessage('Stok Pewarna Tipis tidak cukup');

        $this->sell([$tintedLine, ['product_unit_id' => $scarceUnit->id, 'quantity' => '0.8']]);
    }

    public function test_a_colorant_with_a_sealed_pack_unit_is_refused(): void
    {
        $wire = $this->wireProduct();
        $this->keepInTintingCategory($wire);
        $line = $this->tintedLine(['components' => [['product_unit_id' => $this->unitOf($wire, 'MTR')->id, 'quantity' => '2']]]);

        $this->expectException(SaleException::class);
        $this->expectExceptionMessage('Kawat dijual per kemasan utuh');

        $this->sell([$line]);
    }

    public function test_the_report_adds_up_each_colour_by_its_code_and_splits_the_cost_into_base_and_colorants(): void
    {
        $this->sell([$this->tintedLine()]);
        $this->sell([$this->tintedLine(['color_code' => '1234', 'price' => '200000'])], ['payments' => [['method' => 'cash', 'amount' => 200000]]]);
        $this->sell([$this->tintedLine(['color_code' => '1021', 'color_name' => 'Krem', 'price' => '100000'])], ['payments' => [['method' => 'cash', 'amount' => 100000]]]);

        $today = CarbonImmutable::today();
        $rows = $this->store->run(fn (): array => app(SalesReportService::class)->colorRows($today, $today));

        $this->assertCount(2, $rows);
        $this->assertSame(
            ['1234', 'Biru Laut', 2, '380000.00', '6000.00', '8400.00', '14400.00', '365600.00', '96.2'],
            [$rows[0]['color_code'], $rows[0]['name'], $rows[0]['can_count'], $rows[0]['revenue'], $rows[0]['base_cost'], $rows[0]['colorant_cost'], $rows[0]['cost'], $rows[0]['profit'], $rows[0]['margin_percent']],
        );
        $this->assertSame(['1021', '100000.00', '92800.00'], [$rows[1]['color_code'], $rows[1]['revenue'], $rows[1]['profit']]);
    }

    private function stopSellingDirectly(Product ...$products): void
    {
        $this->store->run(fn () => ProductUnit::query()->whereIn('product_id', array_map(fn (Product $product): int => $product->id, $products))->update(['is_sellable' => false]));
    }

    public function test_every_store_has_the_tinting_category(): void
    {
        $this->assertSame(1, $this->store->run(fn (): int => Category::query()->where('name', Category::TINTING_NAME)->count()));
    }

    public function test_the_old_category_is_renamed_and_what_is_kept_in_it_is_put_out_of_sale(): void
    {
        $this->store->run(function (): void {
            Category::query()->where('name', Category::TINTING_NAME)->update(['name' => 'Cat Campur']);
            Product::query()->whereKey($this->base->id)->update(['category_id' => Category::query()->where('name', 'Cat Campur')->value('id')]);
            ProductUnit::query()->where('product_id', $this->base->id)->update(['is_sellable' => true, 'is_default_sale' => true]);

            (require database_path('migrations/tenant/2026_12_08_110000_rename_mixed_paint_category_to_nippon_paint_tinting.php'))->up();
        });

        $this->store->run(function (): void {
            $this->assertSame('NIPPON PAINT TINTING', Category::query()->findOrFail($this->base->fresh()->category_id)->name);
            $this->assertSame(0, Category::query()->where('name', 'Cat Campur')->count());
            $this->assertSame(0, ProductUnit::query()->where('product_id', $this->base->id)->where('is_sellable', true)->count());
        });
    }

    public function test_a_base_that_is_not_sold_directly_can_still_be_tinted_but_not_sold_plain(): void
    {
        $this->stopSellingDirectly($this->base, $this->colorantA, $this->colorantB);

        $sale = $this->sell([$this->tintedLine()]);
        $this->assertSame('180000.00', $sale->total);

        $this->expectException(SaleException::class);
        $this->expectExceptionMessage('tidak bisa dijual dengan satuan itu');

        $this->sell([['product_unit_id' => $this->unitOf($this->base, 'PCS')->id, 'quantity' => 1]]);
    }

    public function test_only_what_is_kept_in_the_tinting_category_can_be_sold_as_a_mix(): void
    {
        $this->store->run(fn () => Product::query()->whereKey($this->base->id)->update(['category_id' => Category::query()->firstOrCreate(['name' => 'Cat Tembok'])->id]));

        try {
            $this->sell([$this->tintedLine()]);
            $this->fail('A base outside the tinting category was sold as a mix.');
        } catch (SaleException $exception) {
            $this->assertSame(SaleException::notTintingItem('Cat Dasar')->getMessage(), $exception->getMessage());
        }

        $this->keepInTintingCategory($this->base);
        $this->store->run(fn () => Product::query()->whereKey($this->colorantA->id)->update(['category_id' => Category::query()->firstOrCreate(['name' => 'Cat Tembok'])->id]));

        try {
            $this->sell([$this->tintedLine()]);
            $this->fail('A colorant outside the tinting category was sold in a mix.');
        } catch (SaleException $exception) {
            $this->assertSame(SaleException::notTintingItem('Pewarna A')->getMessage(), $exception->getMessage());
        }

        $this->assertSame(0, $this->saleCount());
    }

    public function test_two_tinted_cans_of_different_colours_are_not_taken_for_the_same_cart_rung_up_twice(): void
    {
        $this->freezeTime();
        $url = route('tenant.cashier.sales.store', ['tenant' => $this->store->code]);
        $ringUp = fn (string $colorCode): TestResponse => $this->actingAs($this->cashier)->post($url, [
            'client_uuid' => (string) Str::uuid(),
            'items' => [$this->tintedLine(['color_code' => $colorCode])],
            'payments' => [['method' => 'cash', 'amount' => 180000]],
        ]);

        $ringUp('12 34')->assertSessionHas('last_sale');
        $ringUp('56 78')->assertSessionHas('last_sale')->assertSessionHasNoErrors();
        $ringUp('1234')->assertSessionHasErrors('repeated_sale');

        $this->assertSame(2, $this->saleCount());
    }

    private function keepInTintingCategory(Product ...$products): void
    {
        $this->store->run(function () use ($products): void {
            $tintingCategoryId = Category::query()->where('name', Category::TINTING_NAME)->value('id');

            Product::query()->whereKey(array_map(fn (Product $product): int => $product->id, $products))->update(['category_id' => $tintingCategoryId]);
        });
    }

    public function test_the_tinting_lookup_offers_what_is_not_sold_directly_and_the_till_does_not(): void
    {
        $this->keepInTintingCategory($this->base);
        $this->stopSellingDirectly($this->base);
        $url = route('tenant.cashier.products', ['tenant' => $this->store->code]);
        $unitId = $this->unitOf($this->base, 'PCS')->id;

        $this->actingAs($this->cashier)->getJson($url.'?q=Cat Dasar')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->cashier)->getJson($url.'?q=Cat Dasar&for=tinting')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Cat Dasar');
        $this->actingAs($this->cashier)->getJson($url.'?units[]='.$unitId)->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->cashier)->getJson($url.'?units[]='.$unitId.'&for=tinting')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_tinting_search_finds_only_the_tinting_category(): void
    {
        $this->store->run(fn () => Product::query()->whereKey($this->colorantB->id)->update(['category_id' => Category::query()->firstOrCreate(['name' => 'Cat Tembok'])->id]));
        $url = route('tenant.cashier.products', ['tenant' => $this->store->code]);

        $this->actingAs($this->cashier)->getJson($url.'?q=Pewarna&for=tinting')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Pewarna A');
        $this->actingAs($this->cashier)->getJson($url.'?q=Pewarna B')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($this->cashier)->getJson($url.'?q=Pewarna B&for=tinting')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_the_sales_of_tinted_paint_are_the_sales_of_the_tinting_category(): void
    {
        $this->store->run(function (): void {
            $tintingCategory = Category::query()->where('name', Category::TINTING_NAME)->firstOrFail();
            Product::query()->whereKey($this->base->id)->update(['category_id' => $tintingCategory->id]);
        });
        $this->sell([$this->tintedLine()]);

        $today = CarbonImmutable::today();
        $groups = $this->store->run(fn (): array => app(SalesReportService::class)->groupsPage($today, $today, SalesGrouping::Category, 'revenue', 'desc', 1, 10));

        $this->assertSame([Category::TINTING_NAME, '180000.00'], [$groups['data'][0]['name'], $groups['data'][0]['revenue']]);
    }

    private function saveTemplate(string $colorCode, string $baseQuantity): TintingTemplate
    {
        return $this->store->run(fn (): TintingTemplate => app(TintingTemplateService::class)->save([
            'color_code' => $colorCode,
            'color_name' => 'Warna '.$colorCode,
            'base_product_unit_id' => $this->unitOf($this->base, 'PCS')->id,
            'base_quantity' => $baseQuantity,
            'last_price' => '180000',
            'components' => [['product_unit_id' => $this->unitOf($this->colorantA, 'PCS')->id, 'quantity' => '0.6']],
        ]));
    }

    private function templatesPageUrl(): string
    {
        return route('tenant.tinting-templates.index', ['tenant' => $this->store->code]);
    }

    public function test_only_who_may_manage_templates_opens_the_page(): void
    {
        $this->actingAs($this->cashier)->get($this->templatesPageUrl())->assertForbidden();

        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->get($this->templatesPageUrl())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('Tenant/TintingTemplates/Index')->has('templates', 0));
    }

    public function test_the_page_counts_what_each_mix_sold_and_lists_the_unsold_first(): void
    {
        $sold = $this->saveTemplate('1234', '0.5');
        $this->saveTemplate('1234', '2.5');
        $this->saveTemplate('1021', '2.5');
        $this->sell([$this->tintedLine()]);
        $this->sell([$this->tintedLine(cans: '2')], ['payments' => [['method' => 'cash', 'amount' => 360000]]]);

        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->get($this->templatesPageUrl())
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('templates.0.color_code', '1021')
                ->where('templates.0.sold_count', 0)
                ->where('templates.0.last_sold_at', null)
                ->where('templates.1.color_code', '1234')
                ->where('templates.1.base.quantity', '2.500')
                ->where('templates.1.sold_count', 0)
                ->where('templates.2.id', $sold->id)
                ->where('templates.2.sold_count', 3)
                ->whereNot('templates.2.last_sold_at', null)
                ->where('templates.2.components.0.name', 'Pewarna A'));
    }

    public function test_deleting_a_template_leaves_the_receipts_alone(): void
    {
        $template = $this->saveTemplate('1234', '0.5');
        $this->sell([$this->tintedLine()]);
        $url = route('tenant.tinting-templates.destroy', ['tenant' => $this->store->code, 'template' => $template->id]);

        $this->actingAs($this->cashier)->delete($url)->assertForbidden();
        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->delete($url)->assertRedirect()->assertSessionHas('success', 'Template dihapus.');

        $this->assertSame([0, 0, 1], $this->store->run(fn (): array => [TintingTemplate::query()->count(), TintingTemplateComponent::query()->count(), SaleItem::query()->count()]));
    }

    private function updateUrl(TintingTemplate $template): string
    {
        return route('tenant.tinting-templates.update', ['tenant' => $this->store->code, 'template' => $template->id]);
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function templateChange(array $changes = []): array
    {
        return [
            'color_code' => '1234',
            'color_name' => 'Biru Laut',
            'base_product_unit_id' => $this->unitOf($this->base, 'PCS')->id,
            'base_quantity' => '0.5',
            'last_price' => '180000',
            'components' => [['product_unit_id' => $this->unitOf($this->colorantA, 'PCS')->id, 'quantity' => '0.6']],
            ...$changes,
        ];
    }

    public function test_a_template_can_be_changed_as_a_whole(): void
    {
        $template = $this->saveTemplate('1234', '0.5');

        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->put($this->updateUrl($template), $this->templateChange([
            'color_code' => ' b 12 ',
            'color_name' => ' Biru Muda ',
            'base_quantity' => '1.25',
            'last_price' => '',
            'components' => [
                ['product_unit_id' => $this->unitOf($this->colorantB, 'PCS')->id, 'quantity' => '0.3'],
                ['product_unit_id' => $this->unitOf($this->colorantA, 'PCS')->id, 'quantity' => '0.05'],
            ],
        ]))->assertSessionHasNoErrors()->assertSessionHas('success', 'Template disimpan.');

        $saved = $this->store->run(fn (): TintingTemplate => TintingTemplate::query()->with('components')->findOrFail($template->id));
        $this->assertSame(['B12', 'Biru Muda', '1.250', null], [$saved->color_code, $saved->color_name, $saved->base_quantity, $saved->last_price]);
        $this->assertSame(['0.300', '0.050'], $saved->components->pluck('quantity')->all());
        $this->assertSame(1, $this->store->run(fn (): int => TintingTemplate::query()->count()));
    }

    public function test_a_template_can_move_to_another_base_and_keep_its_receipts_alone(): void
    {
        $template = $this->saveTemplate('1234', '0.5');
        $this->sell([$this->tintedLine()]);

        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->put($this->updateUrl($template), $this->templateChange([
            'base_product_unit_id' => $this->unitOf($this->colorantB, 'PCS')->id,
        ]))->assertSessionHasNoErrors();

        $this->assertSame($this->unitOf($this->colorantB, 'PCS')->id, $this->store->run(fn (): int => TintingTemplate::query()->findOrFail($template->id)->base_product_unit_id));
        $this->assertSame(1, $this->store->run(fn (): int => SaleItem::query()->count()));
    }

    public function test_a_template_cannot_become_the_colour_base_and_size_of_another(): void
    {
        $this->saveTemplate('1234', '0.5');
        $other = $this->saveTemplate('1234', '2.5');

        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->put($this->updateUrl($other), $this->templateChange(['color_code' => '12 34']))
            ->assertSessionHasErrors(['color_code' => 'Sudah ada template dengan kode warna, base, dan ukuran yang sama.']);

        $this->assertSame('2.500', $this->store->run(fn (): string => TintingTemplate::query()->findOrFail($other->id)->base_quantity));
    }

    public function test_a_template_saved_with_its_own_colour_base_and_size_is_not_a_clash(): void
    {
        $template = $this->saveTemplate('1234', '0.5');

        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->put($this->updateUrl($template), $this->templateChange(['color_name' => 'Biru Tua']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Biru Tua', $this->store->run(fn (): string => TintingTemplate::query()->findOrFail($template->id)->color_name));
    }

    public function test_a_changed_template_is_checked_like_one_saved_at_the_till(): void
    {
        $template = $this->saveTemplate('1234', '0.5');

        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->put($this->updateUrl($template), $this->templateChange([
            'color_name' => '',
            'base_quantity' => '0',
            'components' => [['product_unit_id' => $this->unitOf($this->colorantA, 'PCS')->id, 'quantity' => '0']],
        ]))->assertSessionHasErrors(['color_name', 'base_quantity', 'components.0.quantity']);
    }

    public function test_only_who_may_manage_templates_can_change_one(): void
    {
        $template = $this->saveTemplate('1234', '0.5');

        $this->actingAs($this->cashier)->put($this->updateUrl($template), $this->templateChange(['color_name' => 'Diubah']))->assertForbidden();

        $this->assertSame('Warna 1234', $this->store->run(fn (): string => TintingTemplate::query()->findOrFail($template->id)->color_name));
    }

    public function test_the_page_gives_each_template_its_change_address_and_the_item_lookup(): void
    {
        $template = $this->saveTemplate('1234', '0.5');

        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->get($this->templatesPageUrl())->assertInertia(fn (Assert $page) => $page
            ->where('templates.0.update_url', $this->updateUrl($template))
            ->where('products_url', route('tenant.tinting-templates.products', ['tenant' => $this->store->code])));
    }

    public function test_the_template_item_lookup_finds_the_tinting_category_without_an_open_shift(): void
    {
        $this->store->run(fn () => Product::query()->whereKey($this->colorantB->id)->update(['category_id' => Category::query()->firstOrCreate(['name' => 'Cat Tembok'])->id]));
        $url = route('tenant.tinting-templates.products', ['tenant' => $this->store->code]);
        $admin = $this->storeUser(UserRole::StoreAdmin);

        $this->actingAs($admin)->getJson($url.'?q=Pewarna')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Pewarna A');
        $this->actingAs($admin)->getJson($url.'?q=Pewarna')->assertJsonPath('data.0.unit_options.0.code', 'PCS');
        $this->actingAs($admin)->getJson($url)->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->cashier)->getJson($url.'?q=Pewarna')->assertForbidden();
    }

    public function test_the_template_item_lookup_brings_back_the_items_of_given_units_even_when_switched_off(): void
    {
        $this->store->run(fn () => Product::query()->whereKey($this->colorantA->id)->update(['is_active' => false]));
        $url = route('tenant.tinting-templates.products', ['tenant' => $this->store->code]);

        $this->actingAs($this->storeUser(UserRole::StoreAdmin))->getJson($url.'?units[]='.$this->unitOf($this->colorantA, 'PCS')->id)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Pewarna A');
    }

    public function test_a_tinted_paint_without_colorants_is_just_the_base_at_the_typed_price(): void
    {
        $sale = $this->sell([$this->tintedLine(['components' => []])]);

        $this->assertSame('3000.00', $sale->items->sole()->cost_total);
        $this->assertSame('9.500', $this->stockInPieces($this->base));
    }

    public function test_the_receipt_shows_the_colour_with_the_paint(): void
    {
        $sale = $this->sell([$this->tintedLine()]);

        $this->assertSame('1234 - Biru Laut', SaleDetailResource::itemsOf($sale)[0]['name']);
    }

    public function test_a_tinted_paint_cannot_be_returned_and_a_receipt_of_only_paint_is_not_offered_for_return(): void
    {
        $sale = $this->sell([$this->tintedLine()]);
        $item = $sale->items->sole();

        $lines = $this->store->run(fn (): array => app(SaleReturnService::class)->returnableLines($sale->load('items')));
        $this->assertSame([true, '0.000'], [$lines[0]['is_tinted'], $lines[0]['remaining']]);
        $this->assertCount(0, $this->store->run(fn () => app(SaleReturnService::class)->returnableSales($sale->number, 10)));

        $this->expectException(SaleReturnException::class);
        $this->expectExceptionMessage('tidak bisa diretur');

        $this->store->run(fn () => app(SaleReturnService::class)->create($sale, $this->shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'sale_id' => $sale->id,
            'refund_method' => 'cash',
            'reason' => 'Salah warna',
            'items' => [['sale_item_id' => $item->id, 'quantity' => '0.5']],
        ]));
    }

    public function test_a_receipt_with_tinted_paint_cannot_be_voided_even_when_it_is_cod(): void
    {
        $sale = $this->sell(
            [$this->tintedLine()],
            ['payments' => [['method' => 'cod', 'amount' => 180000]], 'delivery_note' => ['recipient_name' => 'Pak Budi', 'recipient_address' => 'Jl. Mawar 5']],
        );

        $blocker = $this->store->run(fn () => app(SaleVoidService::class)->voidBlocker($sale->load(['payments', 'deliveryNotes'])));

        $this->assertSame(CodSaleException::hasTintedPaint()->getMessage(), $blocker?->getMessage());
    }

    public function test_the_till_rings_up_a_tinted_paint_and_asks_for_the_nippon_price(): void
    {
        $url = route('tenant.cashier.sales.store', ['tenant' => $this->store->code]);
        $payload = fn (array $tinting): array => [
            'client_uuid' => (string) Str::uuid(),
            'items' => [$this->tintedLine($tinting)],
            'payments' => [['method' => 'cash', 'amount' => 180000]],
        ];

        $this->actingAs($this->cashier)->post($url, $payload(['price' => null]))->assertSessionHasErrors('items.0.tinting.price');
        $this->assertSame(0, $this->saleCount());

        $this->actingAs($this->cashier)->post($url, $payload([]))->assertSessionHasNoErrors();
        $this->assertSame('1234', $this->store->run(fn (): string => (string) SaleItem::query()->sole()->color_code));
    }

    public function test_saving_the_same_mix_again_replaces_its_colorants_instead_of_adding_a_template(): void
    {
        $url = route('tenant.cashier.tinting-templates.store', ['tenant' => $this->store->code]);
        $baseUnit = $this->unitOf($this->base, 'PCS');
        $mix = fn (string $quantity): array => [
            'color_code' => ' 12 34 ',
            'color_name' => 'Biru Laut',
            'base_product_unit_id' => $baseUnit->id,
            'base_quantity' => '0.5',
            'last_price' => '180000',
            'components' => [['product_unit_id' => $this->unitOf($this->colorantA, 'PCS')->id, 'quantity' => $quantity]],
        ];

        $this->actingAs($this->cashier)->postJson($url, $mix('0.6'))->assertCreated();
        $this->actingAs($this->cashier)->postJson($url, $mix('0.7'))->assertCreated();

        $template = $this->store->run(fn (): TintingTemplate => TintingTemplate::query()->with('components')->sole());
        $this->assertSame(['1234', '0.500', '180000.00', 1, '0.700'], [$template->color_code, $template->base_quantity, $template->last_price, $template->components->count(), $template->components[0]->quantity]);
    }

    public function test_another_size_of_the_same_colour_is_its_own_template_and_templates_are_found_by_code_or_name(): void
    {
        $saveUrl = route('tenant.cashier.tinting-templates.store', ['tenant' => $this->store->code]);
        $searchUrl = route('tenant.cashier.tinting-templates.index', ['tenant' => $this->store->code]);
        $baseUnit = $this->unitOf($this->base, 'PCS');
        $mix = fn (string $code, string $name, string $baseQuantity): array => [
            'color_code' => $code, 'color_name' => $name, 'base_product_unit_id' => $baseUnit->id, 'base_quantity' => $baseQuantity,
            'components' => [['product_unit_id' => $this->unitOf($this->colorantA, 'PCS')->id, 'quantity' => '0.6']],
        ];

        $this->actingAs($this->cashier)->postJson($saveUrl, $mix('1234', 'Biru Laut', '0.5'));
        $this->actingAs($this->cashier)->postJson($saveUrl, $mix('1234', 'Biru Laut', '2.5'));
        $this->actingAs($this->cashier)->postJson($saveUrl, $mix('1021', 'Krem', '2.5'));

        $this->actingAs($this->cashier)->getJson($searchUrl.'?q=12')->assertOk()->assertJsonCount(2, 'data');
        $this->actingAs($this->cashier)->getJson($searchUrl)->assertOk()->assertJsonCount(3, 'data');
        $this->actingAs($this->cashier)->getJson($searchUrl.'?q=krem')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.color_code', '1021')
            ->assertJsonPath('data.0.base.name', 'Cat Dasar')
            ->assertJsonPath('data.0.components.0.name', 'Pewarna A');
    }
}
