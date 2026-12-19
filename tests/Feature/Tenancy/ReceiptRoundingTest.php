<?php

namespace Tests\Feature\Tenancy;

use App\Exceptions\SaleException;
use App\Models\CashShift;
use App\Models\CustomerOrder;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\Store;
use App\Models\StoreSetting;
use App\Models\User;
use App\Services\CustomerOrderArrivalService;
use App\Services\CustomerOrderService;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use App\Services\SalesReportService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

/**
 * The total of a receipt or order is rounded up to the store's selling price step. The difference is kept on the sale
 * and counted as profit, and is shown nowhere on the receipt.
 */
class ReceiptRoundingTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_receipt_rounding';

    private Store $store;

    private User $cashier;

    private CashShift $shift;

    private Product $brush;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_receipt_rounding', 'receipt_prefix' => 'TRR']);
        $this->cashier = $this->storeUser();
        $this->shift = $this->openShiftFor($this->cashier);
        $this->brush = $this->sellableProduct('Kuas', '100');
        $this->store->run(fn () => $this->unitOf($this->brush, 'PCS')->forceFill(['selling_price' => '6700'])->save());
    }

    private function setSellingPriceStep(int $step): void
    {
        $this->store->run(fn () => StoreSetting::query()->updateOrCreate(['key' => 'selling_price_step'], ['value' => (string) $step]));
    }

    /**
     * @return list<array{product_unit_id: int, quantity: int}>
     */
    private function brushes(int $pieces): array
    {
        return [['product_unit_id' => $this->unitOf($this->brush, 'PCS')->id, 'quantity' => $pieces]];
    }

    private function sell(int $pieces, string $paid): Sale
    {
        return $this->store->run(fn (): Sale => app(SaleService::class)->create($this->shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'items' => $this->brushes($pieces),
            'payments' => [['method' => 'cash', 'amount' => $paid]],
        ])->load('items'));
    }

    public function test_the_total_is_rounded_up_and_the_difference_is_kept_on_the_sale(): void
    {
        $this->setSellingPriceStep(1000);

        $sale = $this->sell(4, '27000');

        $this->assertSame('26800.00', (string) $sale->subtotal);
        $this->assertSame('27000.00', (string) $sale->total);
        $this->assertSame('200.00', (string) $sale->rounding_amount);
        $this->assertSame('0.00', (string) $sale->change_amount);
    }

    public function test_the_change_is_worked_out_from_the_rounded_total(): void
    {
        $this->setSellingPriceStep(1000);

        $sale = $this->sell(4, '30000');

        $this->assertSame('27000.00', (string) $sale->total);
        $this->assertSame('3000.00', (string) $sale->change_amount);
    }

    public function test_paying_only_the_sum_of_the_lines_is_not_enough(): void
    {
        $this->setSellingPriceStep(1000);

        $this->expectException(SaleException::class);

        $this->sell(4, '26800');
    }

    public function test_a_total_already_on_the_step_has_no_rounding(): void
    {
        $this->setSellingPriceStep(100);

        $sale = $this->sell(4, '26800');

        $this->assertSame('26800.00', (string) $sale->total);
        $this->assertSame('0.00', (string) $sale->rounding_amount);
    }

    public function test_nothing_is_rounded_while_the_store_has_no_step(): void
    {
        $sale = $this->sell(4, '26800');

        $this->assertSame('26800.00', (string) $sale->total);
        $this->assertSame('0.00', (string) $sale->rounding_amount);
    }

    public function test_the_lines_of_the_receipt_keep_their_own_amounts(): void
    {
        $this->setSellingPriceStep(1000);

        $sale = $this->sell(4, '27000');

        $this->assertSame(['26800.00'], $sale->items->pluck('subtotal')->map(fn ($subtotal): string => (string) $subtotal)->all());
    }

    public function test_an_exchange_quote_is_rounded_like_the_receipt_it_will_become(): void
    {
        $this->setSellingPriceStep(1000);

        $quote = $this->store->run(fn (): array => app(SaleService::class)->quote($this->brushes(4)));

        $this->assertSame('27000.00', $quote['total']);
        $this->assertSame('26800.00', $quote['lines'][0]['subtotal']);
    }

    public function test_the_rounding_counts_as_profit_of_the_day(): void
    {
        $this->setSellingPriceStep(1000);
        $sale = $this->sell(4, '27000');
        $profitOfItems = $sale->items->reduce(fn (float $sum, $item): float => $sum + (float) $item->subtotal - (float) $item->cost_total, 0.0);
        $day = $this->store->run(fn (): CarbonImmutable => CarbonImmutable::parse($sale->business_date));

        $totals = $this->store->run(fn (): array => app(SalesReportService::class)->periodTotals($day, $day));

        $this->assertSame('27000.00', $totals['gross_total']);
        $this->assertEqualsWithDelta($profitOfItems + 200, (float) $totals['gross_profit'], 0.001);
    }

    public function test_a_return_gives_back_the_price_of_the_goods_and_not_the_rounding(): void
    {
        $this->setSellingPriceStep(1000);
        $sale = $this->sell(4, '27000');

        $saleReturn = $this->store->run(fn (): SaleReturn => app(SaleReturnService::class)->create($sale, $this->shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'refund_method' => 'cash',
            'items' => [['sale_item_id' => $sale->items[0]->id, 'quantity' => '4']],
        ])->load('items'));

        $this->assertSame('26800.00', (string) $saleReturn->items[0]->refund_subtotal);
    }

    public function test_an_order_total_is_rounded_so_a_deposit_in_full_covers_the_receipt_made_from_it(): void
    {
        $this->setSellingPriceStep(1000);

        $order = $this->store->run(function (): CustomerOrder {
            $order = app(CustomerOrderService::class)->create($this->shift, $this->cashier, [
                'client_uuid' => (string) Str::uuid(),
                'customer_name' => 'Pak Budi',
                'customer_phone' => '08123456789',
                'items' => $this->brushes(4),
                'deposits' => [['method' => 'cash', 'amount' => '27000']],
            ]);

            app(CustomerOrderArrivalService::class)->allocateAllWaiting();

            return $order->refresh();
        });

        $this->assertSame('27000.00', (string) $order->total);

        $sale = $this->store->run(fn (): Sale => app(SaleService::class)->create($this->shift, $this->cashier, [
            'client_uuid' => (string) Str::uuid(),
            'customer_order_id' => $order->id,
            'payments' => [],
        ]));

        $this->assertSame('27000.00', (string) $sale->total);
        $this->assertSame('200.00', (string) $sale->rounding_amount);
    }

    public function test_the_screen_is_told_the_step_to_work_out_the_same_total(): void
    {
        $this->setSellingPriceStep(1000);

        $this->actingAs($this->cashier)->get(route('tenant.cashier.index', ['tenant' => $this->store->code]))
            ->assertInertia(fn (Assert $page) => $page->where('store.selling_price_step', 1000));
    }
}
