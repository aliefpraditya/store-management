<?php

namespace Tests\Unit;

use App\Models\Product;
use App\Models\ProductUnit;
use App\Services\SellingPriceMarginCheck;
use Brick\Math\BigDecimal;
use Tests\TestCase;

class SellingPriceMarginCheckTest extends TestCase
{
    /**
     * @param  list<array<string, mixed>>  $units
     */
    private function productSoldIn(array $units): Product
    {
        $product = new Product;
        $product->setRelation('productUnits', collect($units)->map(fn (array $attributes): ProductUnit => new ProductUnit([
            'is_sellable' => true,
            'is_conversion_confirmed' => true,
            ...$attributes,
        ])));

        return $product;
    }

    private function check(Product $product, string $oldCost, string $newCost): ?array
    {
        return (new SellingPriceMarginCheck)->thinnestMarginAfterRise($product, BigDecimal::of($oldCost), BigDecimal::of($newCost));
    }

    public function test_a_cost_that_did_not_rise_has_nothing_to_tell(): void
    {
        $product = $this->productSoldIn([['unit_code' => 'PCS', 'conversion_factor' => 1, 'selling_price' => 10000]]);

        $this->assertNull($this->check($product, '6000', '6000'));
        $this->assertNull($this->check($product, '6000', '5000'));
    }

    public function test_the_unit_with_the_thinnest_margin_is_the_one_reported_with_the_margin_before_and_after(): void
    {
        $product = $this->productSoldIn([
            ['unit_code' => 'PCS', 'conversion_factor' => 1, 'selling_price' => 10000],
            ['unit_code' => 'DUS', 'conversion_factor' => 12, 'selling_price' => 110000],
        ]);

        $this->assertSame([
            'unit_code' => 'DUS',
            'selling_price' => '110000.00',
            'unit_cost' => '84000.00',
            'margin_before' => '34.5',
            'margin_after' => '23.6',
            'is_below_cost' => false,
        ], $this->check($product, '6000', '7000'));
    }

    public function test_a_price_under_the_new_cost_is_below_cost_and_has_a_negative_margin(): void
    {
        $product = $this->productSoldIn([['unit_code' => 'PCS', 'conversion_factor' => 1, 'selling_price' => 6500]]);

        $alert = $this->check($product, '6000', '7000');

        $this->assertTrue($alert['is_below_cost']);
        $this->assertSame(['7.7', '-7.7'], [$alert['margin_before'], $alert['margin_after']]);
    }

    public function test_a_unit_that_cannot_be_sold_is_not_confirmed_or_has_no_price_is_left_out(): void
    {
        $product = $this->productSoldIn([
            ['unit_code' => 'PCS', 'conversion_factor' => 1, 'selling_price' => 10000],
            ['unit_code' => 'DUS', 'conversion_factor' => 12, 'selling_price' => 90000, 'is_sellable' => false],
            ['unit_code' => 'BOX', 'conversion_factor' => 6, 'selling_price' => 50000, 'is_conversion_confirmed' => false],
            ['unit_code' => 'PAK', 'conversion_factor' => 3, 'selling_price' => 0],
        ]);

        $this->assertSame('PCS', $this->check($product, '6000', '7000')['unit_code']);
    }

    public function test_a_product_with_no_unit_to_compare_has_nothing_to_tell(): void
    {
        $product = $this->productSoldIn([['unit_code' => 'PCS', 'conversion_factor' => 1, 'selling_price' => 0]]);

        $this->assertNull($this->check($product, '6000', '7000'));
    }

    public function test_a_first_cost_has_no_margin_before_to_compare_with(): void
    {
        $product = $this->productSoldIn([['unit_code' => 'PCS', 'conversion_factor' => 1, 'selling_price' => 10000]]);

        $alert = $this->check($product, '0', '7000');

        $this->assertNull($alert['margin_before']);
        $this->assertSame('30.0', $alert['margin_after']);
    }
}
