<?php

namespace Tests\Feature\Tenancy;

use App\Enums\StockMovementType;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Store;
use App\Services\StockMovementTypeColumn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class StockMovementTypeColumnTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_movement_type_column';

    private const EXTRA_TYPES = ['legacy_sale', 'transfer_out'];

    private Store $store;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_movement_type_column', 'receipt_prefix' => 'TMT']);
    }

    /**
     * @return list<string>
     */
    private function currentTypes(): array
    {
        return $this->store->run(fn (): array => app(StockMovementTypeColumn::class)->currentTypes());
    }

    public function test_the_column_accepts_every_type_the_application_knows(): void
    {
        $knownTypes = array_map(fn (StockMovementType $type): string => $type->value, StockMovementType::cases());

        $this->assertEqualsCanonicalizing($knownTypes, $this->currentTypes());
    }

    public function test_adding_types_keeps_the_ones_already_there_and_ignores_a_type_added_twice(): void
    {
        $typesBefore = $this->currentTypes();

        $this->store->run(fn () => app(StockMovementTypeColumn::class)->addTypes([...self::EXTRA_TYPES, 'transfer_in']));

        $this->assertEqualsCanonicalizing($typesBefore, $this->currentTypes());
    }

    public function test_removing_a_type_nothing_uses_takes_it_off_the_column_and_adding_it_puts_it_back(): void
    {
        $typesBefore = $this->currentTypes();

        $this->store->run(fn () => app(StockMovementTypeColumn::class)->removeTypes(self::EXTRA_TYPES));

        $this->assertEqualsCanonicalizing(array_values(array_diff($typesBefore, self::EXTRA_TYPES)), $this->currentTypes());

        $this->store->run(fn () => app(StockMovementTypeColumn::class)->addTypes(self::EXTRA_TYPES));

        $this->assertEqualsCanonicalizing($typesBefore, $this->currentTypes());
    }

    public function test_a_type_that_a_movement_still_uses_cannot_be_removed(): void
    {
        $typesBefore = $this->currentTypes();
        $warehouse = $this->mainWarehouse();
        $this->store->run(function () use ($warehouse): void {
            $product = Product::factory()->create();
            StockMovement::factory()->create(['product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'type' => StockMovementType::TransferOut]);
        });

        try {
            $this->store->run(fn () => app(StockMovementTypeColumn::class)->removeTypes(self::EXTRA_TYPES));
            $this->fail('A type that is still in use must not be removed.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('transfer_out', $exception->getMessage());
            $this->assertStringNotContainsString('legacy_sale', $exception->getMessage());
        }

        $this->assertEqualsCanonicalizing($typesBefore, $this->currentTypes());
    }
}
