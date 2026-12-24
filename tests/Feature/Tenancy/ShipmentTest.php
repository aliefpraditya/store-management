<?php

namespace Tests\Feature\Tenancy;

use App\Enums\PurchaseStatus;
use App\Enums\ShipmentStatus;
use App\Enums\UserRole;
use App\Models\Carrier;
use App\Models\DailyClosing;
use App\Models\Expense;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Shipment;
use App\Models\ShipmentAttachment;
use App\Models\ShipmentLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class ShipmentTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_shipments';

    private Store $store;

    private User $admin;

    private User $cashier;

    private Supplier $supplier;

    private Carrier $carrier;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_shipments', 'receipt_prefix' => 'TSH']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
        $this->supplier = $this->store->run(fn (): Supplier => Supplier::factory()->create(['name' => 'PT Semen Kuat']));
        $this->carrier = $this->store->run(fn (): Carrier => Carrier::factory()->create(['name' => 'PT Lintas Papua Jaya', 'transit_days' => 10]));
        $this->product = $this->sellableProduct('Semen');
    }

    private function url(string $name, array $parameters = []): string
    {
        return route("tenant.shipments.{$name}", ['tenant' => $this->store->code, ...$parameters]);
    }

    /** A purchase that is confirmed, so it can be loaded: one line of `$quantity` pieces at 6.000. */
    private function orderedPurchase(string $quantity = '1000', string $documentNumber = 'INV-001'): Purchase
    {
        $purchasesUrl = fn (string $name, array $parameters = []) => route("tenant.purchases.{$name}", ['tenant' => $this->store->code, ...$parameters]);

        $this->actingAs($this->admin)->post($purchasesUrl('store'), [
            'client_uuid' => (string) Str::uuid(),
            'supplier_id' => $this->supplier->id,
            'supplier_document_number' => $documentNumber,
            'purchase_date' => today()->toDateString(),
            'warehouse_id' => $this->mainWarehouse()->id,
            'items' => [['product_id' => $this->product->id, 'unit_code' => 'PCS', 'quantity' => $quantity, 'unit_cost' => 6000]],
        ])->assertSessionHasNoErrors();

        $purchase = $this->store->run(fn (): Purchase => Purchase::query()->latest('id')->firstOrFail());

        $this->actingAs($this->admin)->post($purchasesUrl('confirm', ['purchase' => $purchase->id]))
            ->assertSessionHasNoErrors();

        return $purchase->fresh();
    }

    private function itemIdOf(Purchase $purchase): int
    {
        return $this->store->run(fn (): int => $purchase->items()->sole()->id);
    }

    /**
     * One packing list row.
     *
     * @return array<string, mixed>
     */
    private function row(Purchase $purchase, string $container, string $quantity = '1000', string $freightCost = '500000'): array
    {
        return ['purchase_item_id' => $this->itemIdOf($purchase), 'container_number' => $container, 'quantity' => $quantity, 'freight_cost' => $freightCost];
    }

    /**
     * A shipment as the form sends it; `$overrides` replaces any field.
     *
     * @param  list<Purchase>  $purchases
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function body(array $purchases, array $rows = [], array $overrides = []): array
    {
        return [
            'client_uuid' => (string) Str::uuid(),
            'carrier_id' => $this->carrier->id,
            'purchase_ids' => array_map(fn (Purchase $purchase): int => $purchase->id, $purchases),
            'allocations' => $rows,
            'containers' => $this->billsOf($rows),
            ...$overrides,
        ];
    }

    /**
     * The total ongkir the form must send for every container of the rows: here, what the rows of that container carry.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{number: string, freight_total: string}>
     */
    private function billsOf(array $rows): array
    {
        $totals = [];

        foreach ($rows as $row) {
            $number = Str::upper((string) preg_replace('/\s+/', ' ', trim((string) ($row['container_number'] ?? ''))));
            $totals[$number] = ($totals[$number] ?? 0) + (float) ($row['freight_cost'] ?? 0);
        }

        return array_map(fn (string $number, float $total): array => ['number' => $number, 'freight_total' => (string) $total], array_map('strval', array_keys($totals)), $totals);
    }

    private function draft(array $purchases, array $rows = [], array $overrides = []): Shipment
    {
        $this->actingAs($this->admin)->post($this->url('store'), $this->body($purchases, $rows, $overrides))->assertSessionHasNoErrors();

        return $this->store->run(fn (): Shipment => Shipment::query()->latest('id')->firstOrFail());
    }

    private function statusOf(Purchase $purchase): PurchaseStatus
    {
        return $this->store->run(fn (): PurchaseStatus => Purchase::query()->findOrFail($purchase->id)->status);
    }

    public function test_only_users_who_may_manage_shipments_can_open_them(): void
    {
        foreach (['index', 'create'] as $name) {
            $this->actingAs($this->cashier)->get($this->url($name))->assertForbidden();
            $this->actingAs($this->admin)->get($this->url($name))->assertOk();
        }
    }

    public function test_a_nota_does_not_need_to_be_paid_to_be_offered_and_shipped(): void
    {
        $purchase = $this->orderedPurchase();
        $this->assertFalse($this->store->run(fn (): bool => Purchase::query()->findOrFail($purchase->id)->isPaid()));

        $this->actingAs($this->admin)->get($this->url('create'))->assertInertia(fn (Assert $page) => $page
            ->where('available_purchases.0.id', $purchase->id));

        $shipment = $this->draft([$purchase], [$this->row($purchase, 'SPNU 1')], ['departure_date' => today()->toDateString()]);

        $this->assertSame(ShipmentStatus::Shipped, $shipment->status);
        $this->assertSame(PurchaseStatus::Shipped, $this->statusOf($purchase));
    }

    public function test_a_draft_keeps_its_notas_and_its_packing_list_without_shipping_them(): void
    {
        $purchase = $this->orderedPurchase();

        $shipment = $this->draft([$purchase], [$this->row($purchase, ' spnu  271.737-2 ', '1000', '650000')], ['vessel_name' => ' KM. Spil Hapsri ']);

        $this->assertSame(ShipmentStatus::Draft, $shipment->status);
        $this->assertMatchesRegularExpression('#^PG/TSH/\d{4}/0001$#', $shipment->number);
        $this->assertSame('KM. Spil Hapsri', $shipment->vessel_name);
        $this->assertSame($shipment->id, $purchase->fresh()->shipment_id);
        $this->assertSame(PurchaseStatus::Ordered, $this->statusOf($purchase));

        $container = $this->store->run(fn () => $shipment->containers()->with('lines')->sole());
        $this->assertSame('SPNU 271.737-2', $container->number);
        $this->assertSame(['1000.000', '1000.000', '650000.00'], [$container->lines[0]->quantity, $container->lines[0]->base_quantity, $container->lines[0]->freight_cost]);
    }

    public function test_a_row_without_a_freight_cost_costs_nothing(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $blankFreight = $this->row($purchase, 'SPNU 1', '400', '');
        $missingFreight = $this->row($purchase, 'SPNU 2', '600');
        unset($missingFreight['freight_cost']);

        $shipment = $this->draft([$purchase], [$blankFreight, $missingFreight]);

        $freightCosts = $this->store->run(fn (): array => $shipment->containers()->with('lines')->get()->flatMap->lines->pluck('freight_cost')->all());
        $this->assertSame(['0.00', '0.00'], $freightCosts);
    }

    /**
     * @return array{0: list<string>, 1: string|null} the freight of each line of the shipment's one container, and the bill itself
     */
    private function freightOf(Shipment $shipment): array
    {
        return $this->store->run(function () use ($shipment): array {
            $container = $shipment->containers()->with('lines')->sole();

            return [$container->lines->pluck('freight_cost')->all(), $container->freight_total];
        });
    }

    /**
     * What was booked as the carrier's freight expenses: category, source, status, amount, date, description and payee of each.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string, 4: string, 5: string, 6: string|null}>
     */
    private function freightExpenses(): array
    {
        return $this->store->run(fn (): array => Expense::query()->with('category')->orderBy('id')->get()
            ->map(fn (Expense $expense): array => [$expense->category->name, $expense->source->value, $expense->status->value, $expense->amount, $expense->business_date->toDateString(), $expense->description, $expense->paid_to])
            ->all());
    }

    public function test_a_containers_bill_is_kept_next_to_its_lines_and_never_shared_over_them(): void
    {
        $first = $this->orderedPurchase('1000', 'INV-001');
        $second = $this->orderedPurchase('500', 'INV-002');

        $shipment = $this->draft([$first, $second], [$this->row($first, 'SPNU 1', '1000', '200000'), $this->row($second, 'SPNU 1', '500', '')], ['containers' => [['number' => 'spnu  1', 'freight_total' => '900000']]]);

        $this->assertSame([['200000.00', '0.00'], '900000.00'], $this->freightOf($shipment));
        $this->assertSame([], $this->freightExpenses());
    }

    public function test_every_container_needs_its_total_ongkir_while_the_ongkir_of_each_line_stays_optional(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $rows = [$this->row($purchase, 'SPNU 1', '400', ''), $this->row($purchase, 'SPNU 2', '600', '')];
        $store = fn (array $containers) => $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], $rows, ['containers' => $containers, 'departure_date' => today()->toDateString()]));

        $store([['number' => 'SPNU 1', 'freight_total' => '100000']])->assertSessionHas('error', 'Isi total ongkir kontainer SPNU 2.');
        $store([['number' => 'SPNU 1', 'freight_total' => '100000'], ['number' => 'SPNU 2', 'freight_total' => null]])->assertSessionHas('error', 'Isi total ongkir kontainer SPNU 2.');
        $this->assertSame(0, $this->store->run(fn (): int => Shipment::query()->count()));
        $this->assertSame([], $this->freightExpenses());

        $store([['number' => 'SPNU 1', 'freight_total' => '100000'], ['number' => 'SPNU 2', 'freight_total' => '0']])->assertSessionHasNoErrors();
        $this->assertSame(['100000.00'], array_column($this->freightExpenses(), 3));
    }

    public function test_a_bill_smaller_than_the_prices_given_is_refused(): void
    {
        $first = $this->orderedPurchase('1000', 'INV-001');
        $second = $this->orderedPurchase('500', 'INV-002');

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$first, $second], [$this->row($first, 'SPNU 1', '1000', '600000'), $this->row($second, 'SPNU 1', '500', '400000')], ['containers' => [['number' => 'SPNU 1', 'freight_total' => '900000']]]))
            ->assertSessionHas('error', 'Ongkir barang di kontainer SPNU 1 melebihi total ongkirnya. Betulkan ongkir barangnya atau total ongkirnya.');

        $this->assertSame(0, $this->store->run(fn (): int => Shipment::query()->count()));
    }

    public function test_the_freight_the_lines_do_not_carry_is_booked_as_an_expense_when_the_shipment_departs(): void
    {
        $first = $this->orderedPurchase('1000', 'INV-001');
        $second = $this->orderedPurchase('500', 'INV-002');
        $rows = [$this->row($first, 'SPNU 1', '999.5', '200000'), $this->row($second, 'SPNU 1', '500', ''), $this->row($first, 'SPNU 2', '0.5', '50000')];
        $containers = [['number' => 'SPNU 1', 'freight_total' => '900000'], ['number' => 'SPNU 2', 'freight_total' => '50000']];

        $shipment = $this->draft([$first, $second], $rows, ['containers' => $containers, 'departure_date' => today()->toDateString()]);

        $number = $shipment->number;
        $this->assertSame(
            [['Ongkir', 'other', 'recorded', '700000.00', today()->toDateString(), "Sisa ongkir {$number}, Kontainer SPNU 1", 'PT Lintas Papua Jaya']],
            $this->freightExpenses(),
        );
        $this->assertSame(['200000.00', '0.00'], $this->store->run(fn (): array => $shipment->containers()->with('lines')->orderBy('id')->first()->lines->pluck('freight_cost')->all()));
    }

    public function test_a_draft_books_nothing_until_it_departs_and_the_expense_is_booked_once(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $body = fn (array $overrides = []) => $this->body([$purchase], [$this->row($purchase, 'SPNU 1', '1000', '200000')], ['containers' => [['number' => 'SPNU 1', 'freight_total' => '900000']], ...$overrides]);

        $shipment = $this->draft([$purchase], [$this->row($purchase, 'SPNU 1', '1000', '200000')], ['containers' => [['number' => 'SPNU 1', 'freight_total' => '900000']]]);
        $this->assertSame([], $this->freightExpenses());

        $update = $body(['containers' => [['number' => 'SPNU 1', 'freight_total' => '1000000']]]);
        unset($update['client_uuid']);
        $this->actingAs($this->admin)->put($this->url('update', ['shipment' => $shipment->id]), $update)->assertSessionHasNoErrors();
        $this->assertSame([], $this->freightExpenses());

        $update['departure_date'] = today()->toDateString();
        $this->actingAs($this->admin)->put($this->url('update', ['shipment' => $shipment->id]), $update)->assertSessionHasNoErrors();
        $this->assertSame(['800000.00'], array_column($this->freightExpenses(), 3));

        $this->actingAs($this->admin)->put($this->url('update', ['shipment' => $shipment->id]), $update)->assertSessionHas('error', 'Pengiriman ini sudah berangkat atau dibatalkan, jadi tidak bisa diubah lagi.');
        $this->assertCount(1, $this->freightExpenses());
    }

    public function test_the_freight_expense_is_booked_even_when_today_has_been_closed(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $this->store->run(fn () => DailyClosing::query()->create(['business_date' => today(), 'status' => 'closed', 'closed_by' => $this->admin->id, 'closed_at' => now()]));

        $this->draft([$purchase], [$this->row($purchase, 'SPNU 1', '1000', '200000')], ['containers' => [['number' => 'SPNU 1', 'freight_total' => '900000']], 'departure_date' => today()->toDateString()]);

        $this->assertSame([['Ongkir', today()->toDateString(), '700000.00']], array_map(fn (array $expense): array => [$expense[0], $expense[4], $expense[3]], $this->freightExpenses()));
    }

    public function test_a_shipment_that_cannot_depart_books_no_expense(): void
    {
        $purchase = $this->orderedPurchase('1000');

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], [], ['containers' => [['number' => 'SPNU 1', 'freight_total' => '900000']], 'departure_date' => today()->toDateString()]))
            ->assertSessionHas('error', 'Isi packing list dulu: belum ada barang yang dimuat.');

        $this->assertSame([], $this->freightExpenses());
    }

    public function test_editing_a_draft_gives_back_the_lines_as_they_were_saved_and_the_bill(): void
    {
        $first = $this->orderedPurchase('1000', 'INV-001');
        $second = $this->orderedPurchase('500', 'INV-002');
        $shipment = $this->draft([$first, $second], [$this->row($first, 'SPNU 1', '1000', '200000'), $this->row($second, 'SPNU 1', '500', '')], ['containers' => [['number' => 'SPNU 1', 'freight_total' => '900000']]]);

        $this->actingAs($this->admin)->get($this->url('edit', ['shipment' => $shipment->id]))->assertInertia(fn (Assert $page) => $page
            ->where('shipment.allocations.0.freight_cost', '200000.00')
            ->where('shipment.allocations.1.freight_cost', '0.00')
            ->where('shipment.container_freights', [['number' => 'SPNU 1', 'freight_total' => '900000.00']])
            ->where('shipment.containers.0.unallocated_freight_cost', '700000.00'));
    }

    public function test_one_purchase_line_can_be_split_over_several_containers_and_departing_ships_the_notas(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $rows = array_map(fn (int $number): array => $this->row($purchase, "SPNU 000.00{$number}-1", '100', '100000'), range(1, 10));

        $shipment = $this->draft([$purchase], $rows, ['departure_date' => today()->toDateString()]);

        $this->assertSame(ShipmentStatus::Shipped, $shipment->status);
        $this->assertNotNull($shipment->shipped_at);
        $this->assertSame(10, $this->store->run(fn (): int => $shipment->containers()->count()));
        $this->assertSame('1000000.00', $this->store->run(fn (): string => (string) ShipmentLine::query()->sum('freight_cost')));

        $purchase = $purchase->fresh();
        $this->assertSame(PurchaseStatus::Shipped, $purchase->status);
        $this->assertSame($this->carrier->id, $purchase->carrier_id);
    }

    public function test_rows_for_the_same_container_and_line_are_added_together(): void
    {
        $purchase = $this->orderedPurchase('1000');

        $shipment = $this->draft([$purchase], [$this->row($purchase, 'SPNU 1', '400', '100000'), $this->row($purchase, 'spnu 1', '600', '200000')]);

        $line = $this->store->run(fn () => ShipmentLine::query()->where('shipment_container_id', $shipment->containers()->sole()->id)->sole());
        $this->assertSame(['1000.000', '300000.00'], [$line->quantity, $line->freight_cost]);
    }

    public function test_the_load_number_is_optional_and_the_rows_without_one_are_a_single_load(): void
    {
        $first = $this->orderedPurchase('10', 'INV-A');
        $second = $this->orderedPurchase('20', 'INV-B');
        $third = $this->orderedPurchase('30', 'INV-C');

        $shipment = $this->draft([$first, $second, $third], [$this->row($first, '', '10', '1000'), $this->row($second, '', '20', '2000'), $this->row($third, 'SPNU 1', '30', '3000')]);

        $containers = $this->store->run(fn () => $shipment->containers()->withCount('lines')->get());
        $this->assertSame([null, 'SPNU 1'], $containers->pluck('number')->all());
        $this->assertSame([2, 1], $containers->pluck('lines_count')->all());

        $this->actingAs($this->admin)->get($this->url('show', ['shipment' => $shipment->id]))->assertInertia(fn (Assert $page) => $page
            ->where('shipment.containers.0.number', '(tanpa nomor)')
            ->where('shipment.containers.1.number', 'SPNU 1')
            ->where('shipment.allocations.0.container_number', null));
    }

    public function test_a_row_that_leaves_out_the_load_number_altogether_is_taken_and_can_depart(): void
    {
        $purchase = $this->orderedPurchase('10');
        $row = $this->row($purchase, '', '10', '1000');
        unset($row['container_number']);

        $shipment = $this->draft([$purchase], [$row], ['departure_date' => today()->toDateString()]);

        $this->assertSame(ShipmentStatus::Shipped, $shipment->status);
        $this->assertNull($this->store->run(fn () => $shipment->containers()->sole()->number));
    }

    public function test_a_shipment_by_land_has_no_vessel_and_words_its_load_as_a_truck(): void
    {
        $landCarrier = $this->store->run(fn (): Carrier => Carrier::factory()->byLand()->create(['name' => 'Truk Pak Ali']));
        $purchase = $this->orderedPurchase('10');

        $shipment = $this->draft([$purchase], [$this->row($purchase, 'ps 1234 ab', '10', '50000')], ['carrier_id' => $landCarrier->id, 'vessel_name' => 'KM. Tidak Ada']);

        $this->assertNull($shipment->vessel_name);
        $this->actingAs($this->admin)->get($this->url('show', ['shipment' => $shipment->id]))->assertInertia(fn (Assert $page) => $page
            ->where('shipment.carrier_type.value', 'land')
            ->where('shipment.carrier_type.load_name', 'Truk')
            ->where('shipment.carrier_type.load_number_label', 'No. polisi')
            ->where('shipment.carrier_type.has_vessel', false)
            ->where('shipment.containers.0.number', 'PS 1234 AB'));
    }

    public function test_the_form_tells_each_carriers_type_so_the_screen_can_word_itself(): void
    {
        $this->store->run(fn (): Carrier => Carrier::factory()->byLand()->create(['name' => 'Truk Pak Ali']));

        $this->actingAs($this->admin)->get($this->url('create'))->assertInertia(fn (Assert $page) => $page
            ->where('carriers', fn ($carriers) => collect($carriers)->pluck('type.value', 'name')->all() === ['PT Lintas Papua Jaya' => 'container', 'Truk Pak Ali' => 'land']));
    }

    public function test_a_shipment_needs_a_packing_list_and_goods_of_every_nota_to_depart(): void
    {
        $purchase = $this->orderedPurchase('1000', 'INV-A');
        $untouched = $this->orderedPurchase('10', 'INV-B');

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], [], ['departure_date' => today()->toDateString()]))
            ->assertSessionHas('error', 'Isi packing list dulu: belum ada barang yang dimuat.');
        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase, $untouched], [$this->row($purchase, 'SPNU 1', '1000')], ['departure_date' => today()->toDateString()]))
            ->assertSessionHas('error', "Nota {$untouched->number} belum punya barang di packing list. Isi dulu, atau keluarkan nota ini dari pengiriman.");

        $this->assertSame(0, $this->store->run(fn (): int => Shipment::query()->count()));
        $this->assertSame(PurchaseStatus::Ordered, $this->statusOf($purchase));
    }

    public function test_less_than_the_nota_says_may_be_shipped_and_the_difference_is_shown_as_a_shortage(): void
    {
        $purchase = $this->orderedPurchase('1000');

        $shipment = $this->draft([$purchase], [$this->row($purchase, 'SPNU 1', '900')], ['departure_date' => today()->toDateString()]);

        $this->assertSame(ShipmentStatus::Shipped, $shipment->status);
        $this->assertSame(PurchaseStatus::Shipped, $this->statusOf($purchase));
        $this->actingAs($this->admin)->get($this->url('show', ['shipment' => $shipment->id]))->assertInertia(fn (Assert $page) => $page
            ->has('shipment.shortages', 1)
            ->where('shipment.shortages.0.purchase_number', $purchase->number)
            ->where('shipment.shortages.0.product_name', 'Semen')
            ->where('shipment.shortages.0.ordered_quantity', '1000.000')
            ->where('shipment.shortages.0.shipped_quantity', '900.000')
            ->where('shipment.shortages.0.shortage_quantity', '100.000'));
    }

    public function test_there_is_no_shortage_when_everything_on_the_nota_is_in_containers(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $shipment = $this->draft([$purchase], [$this->row($purchase, 'SPNU 1', '600'), $this->row($purchase, 'SPNU 2', '400')], ['departure_date' => today()->toDateString()]);

        $this->actingAs($this->admin)->get($this->url('show', ['shipment' => $shipment->id]))->assertInertia(fn (Assert $page) => $page->has('shipment.shortages', 0));
    }

    public function test_a_container_cannot_hold_more_than_the_nota_says(): void
    {
        $purchase = $this->orderedPurchase('1000');

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], [$this->row($purchase, 'SPNU 1', '600'), $this->row($purchase, 'SPNU 2', '600')]))
            ->assertSessionHas('error', 'Jumlah Semen di packing list melebihi jumlah di nota (1000.000).');
    }

    public function test_the_packing_list_rows_are_validated(): void
    {
        $purchase = $this->orderedPurchase();

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], [['purchase_item_id' => $this->itemIdOf($purchase), 'container_number' => str_repeat('A', 51), 'quantity' => 0, 'freight_cost' => -1]]))
            ->assertSessionHasErrors([
                'allocations.0.container_number' => 'Nomor kontainer atau polisi terlalu panjang.',
                'allocations.0.quantity' => 'Jumlah harus lebih dari nol.',
                'allocations.0.freight_cost' => 'Ongkir tidak boleh negatif.',
            ]);
        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], [], ['departure_date' => 'kemarin']))
            ->assertSessionHasErrors(['departure_date' => 'Tanggal berangkat tidak valid.']);
        $this->actingAs($this->admin)->post($this->url('store'), $this->body([], []))->assertSessionHasErrors(['purchase_ids' => 'Tambahkan minimal satu nota.']);
    }

    public function test_the_departure_date_on_the_packing_list_may_still_be_ahead_and_still_ships_the_notas(): void
    {
        $purchase = $this->orderedPurchase('10');
        $plannedDeparture = today()->addDays(3)->toDateString();

        $shipment = $this->draft([$purchase], [$this->row($purchase, 'SPNU 1', '10')], ['departure_date' => $plannedDeparture]);

        $this->assertSame(ShipmentStatus::Shipped, $shipment->status);
        $this->assertSame($plannedDeparture, $shipment->departure_date->toDateString());
        $this->assertSame(PurchaseStatus::Shipped, $this->statusOf($purchase));
    }

    public function test_the_estimated_arrival_is_optional_and_otherwise_comes_from_the_carriers_usual_days(): void
    {
        $first = $this->orderedPurchase('10', 'INV-A');
        $second = $this->orderedPurchase('10', 'INV-B');
        $typed = today()->addDays(25)->toDateString();
        $withoutEstimate = $this->draft([$first], [$this->row($first, 'SPNU 1', '10')], ['departure_date' => today()->toDateString()]);
        $withEstimate = $this->draft([$second], [], ['estimated_arrival_date' => $typed]);
        $show = fn (Shipment $shipment) => $this->actingAs($this->admin)->get($this->url('show', ['shipment' => $shipment->id]));

        $show($withoutEstimate)->assertInertia(fn (Assert $page) => $page
            ->where('shipment.estimated_arrival_date', null)
            ->where('shipment.expected_arrival_date', today()->addDays(10)->toDateString()));
        $show($withEstimate)->assertInertia(fn (Assert $page) => $page
            ->where('shipment.estimated_arrival_date', $typed)
            ->where('shipment.expected_arrival_date', $typed));
    }

    public function test_the_estimated_arrival_cannot_be_before_the_departure(): void
    {
        $purchase = $this->orderedPurchase('10');

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], [], ['departure_date' => today()->toDateString(), 'estimated_arrival_date' => today()->subDay()->toDateString()]))
            ->assertSessionHasErrors(['estimated_arrival_date' => 'Estimasi sampai tidak boleh sebelum tanggal berangkat.']);
    }

    public function test_only_ordered_notas_that_are_in_no_other_shipment_can_be_loaded(): void
    {
        $ordered = $this->orderedPurchase('10', 'INV-A');
        $this->draft([$ordered]);
        $draftPurchase = $this->store->run(fn (): Purchase => Purchase::factory()->create(['supplier_id' => $this->supplier->id]));

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$ordered]))
            ->assertSessionHas('error', "Nota {$ordered->number} tidak bisa dimuat: notanya harus sudah dikonfirmasi (berstatus Dipesan, boleh belum dibayar) dan belum masuk pengiriman lain.");
        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$draftPurchase]))
            ->assertSessionHas('error', "Nota {$draftPurchase->number} tidak bisa dimuat: notanya harus sudah dikonfirmasi (berstatus Dipesan, boleh belum dibayar) dan belum masuk pengiriman lain.");
        $this->assertSame(1, $this->store->run(fn (): int => Shipment::query()->count()));
    }

    public function test_a_row_for_a_line_that_is_not_on_the_shipments_notas_is_refused(): void
    {
        $inShipment = $this->orderedPurchase('10', 'INV-A');
        $other = $this->orderedPurchase('10', 'INV-B');

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$inShipment], [$this->row($other, 'SPNU 1', '10')]))
            ->assertSessionHas('error', 'Ada baris packing list yang barangnya bukan dari nota di pengiriman ini. Muat ulang layar lalu coba lagi.');
    }

    public function test_a_draft_can_be_changed_and_its_packing_list_and_notas_are_replaced(): void
    {
        $first = $this->orderedPurchase('10', 'INV-A');
        $second = $this->orderedPurchase('20', 'INV-B');
        $shipment = $this->draft([$first], [$this->row($first, 'SPNU 1', '10')]);

        $body = $this->body([$second], [$this->row($second, 'SPNU 9', '20', '70000')]);
        unset($body['client_uuid']);
        $this->actingAs($this->admin)->put($this->url('update', ['shipment' => $shipment->id]), $body)->assertSessionHasNoErrors()->assertRedirect($this->url('show', ['shipment' => $shipment->id]));

        $this->assertNull($first->fresh()->shipment_id);
        $this->assertSame($shipment->id, $second->fresh()->shipment_id);
        $this->assertSame(['SPNU 9'], $this->store->run(fn (): array => $shipment->containers()->pluck('number')->all()));
    }

    public function test_a_shipment_that_has_departed_is_locked_and_cannot_be_cancelled(): void
    {
        $purchase = $this->orderedPurchase('10');
        $shipment = $this->draft([$purchase], [$this->row($purchase, 'SPNU 1', '10')], ['departure_date' => today()->toDateString()]);

        $body = $this->body([$purchase], [$this->row($purchase, 'SPNU 1', '10')]);
        unset($body['client_uuid']);
        $this->actingAs($this->admin)->put($this->url('update', ['shipment' => $shipment->id]), $body)->assertSessionHas('error', 'Pengiriman ini sudah berangkat atau dibatalkan, jadi tidak bisa diubah lagi.');
        $this->actingAs($this->admin)->get($this->url('edit', ['shipment' => $shipment->id]))->assertRedirect($this->url('show', ['shipment' => $shipment->id]));
        $this->actingAs($this->admin)->post($this->url('cancel', ['shipment' => $shipment->id]), ['reason' => 'Salah'])->assertSessionHas('error', 'Hanya pengiriman yang belum berangkat yang bisa dibatalkan.');
    }

    public function test_cancelling_a_draft_frees_its_notas_for_another_shipment(): void
    {
        $purchase = $this->orderedPurchase('10');
        $shipment = $this->draft([$purchase]);

        $this->actingAs($this->admin)->post($this->url('cancel', ['shipment' => $shipment->id]), ['reason' => ''])->assertSessionHasErrors(['reason' => 'Isi alasan pembatalan.']);
        $this->actingAs($this->admin)->post($this->url('cancel', ['shipment' => $shipment->id]), ['reason' => ' Ganti ekspedisi '])->assertSessionHasNoErrors();

        $cancelled = $this->store->run(fn (): Shipment => Shipment::query()->findOrFail($shipment->id));
        $this->assertSame(ShipmentStatus::Cancelled, $cancelled->status);
        $this->assertSame('Ganti ekspedisi', $cancelled->cancel_reason);
        $this->assertNull($purchase->fresh()->shipment_id);

        $this->draft([$purchase]);
    }

    public function test_a_nota_in_a_shipment_cannot_be_cancelled_until_it_is_taken_out(): void
    {
        $purchase = $this->orderedPurchase('10');
        $shipment = $this->draft([$purchase]);
        $cancelPurchase = fn () => $this->actingAs($this->admin)->post(route('tenant.purchases.cancel', ['tenant' => $this->store->code, 'purchase' => $purchase->id]), ['reason' => 'Salah']);

        $cancelPurchase()->assertSessionHas('error', "Nota ini sudah masuk pengiriman {$shipment->number}. Keluarkan dulu dari pengiriman itu sebelum dibatalkan.");
        $this->actingAs($this->admin)->get(route('tenant.purchases.show', ['tenant' => $this->store->code, 'purchase' => $purchase->id]))
            ->assertInertia(fn (Assert $page) => $page->where('purchase.is_cancellable', false)->where('purchase.shipment_number', $shipment->number));

        $this->actingAs($this->admin)->post($this->url('cancel', ['shipment' => $shipment->id]), ['reason' => 'Salah']);
        $cancelPurchase()->assertSessionHasNoErrors();
    }

    public function test_a_switched_off_carrier_cannot_be_chosen_for_a_new_shipment(): void
    {
        $purchase = $this->orderedPurchase('10');
        $this->store->run(fn () => $this->carrier->update(['is_active' => false]));

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase]))->assertSessionHas('error', 'Ekspedisi ini sudah dinonaktifkan. Pilih ekspedisi lain.');
    }

    public function test_the_form_offers_the_ordered_notas_that_are_free_and_the_ones_the_draft_already_holds(): void
    {
        $free = $this->orderedPurchase('10', 'INV-A');
        $held = $this->orderedPurchase('20', 'INV-B');
        $taken = $this->orderedPurchase('30', 'INV-C');
        $this->draft([$taken]);
        $shipment = $this->draft([$held]);
        $this->store->run(fn () => Purchase::factory()->create(['supplier_id' => $this->supplier->id]));
        $numbers = fn (array $expected) => fn (Assert $page) => $page->where('available_purchases', fn ($rows) => collect($rows)->pluck('number')->all() === $expected);

        $this->actingAs($this->admin)->get($this->url('create'))->assertInertia($numbers([$free->number]));
        $this->actingAs($this->admin)->get($this->url('edit', ['shipment' => $shipment->id]))->assertInertia($numbers([$free->number, $held->number]));
        $this->actingAs($this->admin)->get($this->url('create'))->assertInertia(fn (Assert $page) => $page
            ->where('available_purchases.0.supplier_name', 'PT Semen Kuat')
            ->where('available_purchases.0.items.0.name', 'Semen')
            ->where('available_purchases.0.items.0.quantity', '10.000'));
    }

    public function test_the_detail_shows_each_container_with_its_lines_and_what_the_carrier_charged(): void
    {
        $purchase = $this->orderedPurchase('1000');
        $shipment = $this->draft([$purchase], [$this->row($purchase, 'SPNU 1', '600', '300000'), $this->row($purchase, 'SPNU 2', '400', '200000')], ['departure_date' => today()->toDateString()]);

        $this->actingAs($this->admin)->get($this->url('show', ['shipment' => $shipment->id]))->assertInertia(fn (Assert $page) => $page
            ->component('Tenant/Shipments/Show')
            ->where('shipment.status', 'shipped')
            ->where('shipment.total_freight_cost', '500000.00')
            ->where('shipment.expected_arrival_date', today()->addDays(10)->toDateString())
            ->where('shipment.containers.0.number', 'SPNU 1')
            ->where('shipment.containers.0.total_freight_cost', '300000.00')
            ->where('shipment.containers.0.lines.0.quantity', '600.000')
            ->where('shipment.containers.1.lines.0.product_name', 'Semen'));
    }

    public function test_the_list_shows_the_total_charged_and_can_be_searched_by_container_and_narrowed(): void
    {
        $first = $this->orderedPurchase('10', 'INV-A');
        $second = $this->orderedPurchase('20', 'INV-B');
        $this->draft([$first], [$this->row($first, 'SPNU 111', '10', '70000')]);
        $this->draft([$second], [$this->row($second, 'SPNU 222', '20', '90000')], ['departure_date' => today()->toDateString()]);
        $numbers = fn (array $expected) => fn (Assert $page) => $page->where('shipments.data', fn ($rows) => collect($rows)->pluck('containers_count')->all() === $expected);

        $this->actingAs($this->admin)->get($this->url('index'))->assertInertia(fn (Assert $page) => $page
            ->where('shipments.data.0.total_freight_cost', '90000.00')
            ->where('shipments.data.1.total_freight_cost', '70000.00'));
        $this->actingAs($this->admin)->get($this->url('index', ['search' => '111']))->assertInertia(fn (Assert $page) => $page->has('shipments.data', 1)->where('shipments.data.0.total_freight_cost', '70000.00'));
        $this->actingAs($this->admin)->get($this->url('index', ['status' => 'shipped']))->assertInertia($numbers([1]));
        $this->actingAs($this->admin)->get($this->url('index', ['carrier' => $this->carrier->id]))->assertInertia(fn (Assert $page) => $page->has('shipments.data', 2));
    }

    public function test_packing_list_files_sent_with_a_shipment_are_kept_on_the_private_disk_and_opened_through_the_route(): void
    {
        Storage::fake('local');
        $purchase = $this->orderedPurchase('10');

        $shipment = $this->draft([$purchase], [], ['attachments' => [UploadedFile::fake()->create('packing-list.pdf', 100, 'application/pdf'), UploadedFile::fake()->create('packing-list.xlsx', 50, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet')]]);

        $attachments = $this->store->run(fn () => $shipment->attachments()->orderBy('id')->get());

        $this->assertSame(['packing-list.pdf', 'packing-list.xlsx'], $attachments->pluck('original_name')->all());
        $this->assertStringStartsWith('shipments/test_shipments/'.$shipment->id.'/', $attachments[0]->path);
        Storage::disk('local')->assertExists($attachments[0]->path);

        $this->actingAs($this->admin)->get($this->url('attachments.show', ['shipment' => $shipment->id, 'attachment' => $attachments[0]->id]))->assertOk();
        $this->actingAs($this->cashier)->get($this->url('attachments.show', ['shipment' => $shipment->id, 'attachment' => $attachments[0]->id]))->assertForbidden();
        $this->actingAs($this->admin)->get($this->url('show', ['shipment' => $shipment->id]))->assertInertia(fn (Assert $page) => $page
            ->where('shipment.attachments.0.name', 'packing-list.pdf')
            ->where('shipment.attachments.1.name', 'packing-list.xlsx'));
    }

    public function test_only_pdf_excel_word_and_photo_files_up_to_ten_megabytes_are_taken(): void
    {
        Storage::fake('local');
        $purchase = $this->orderedPurchase('10');

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], [], ['attachments' => [UploadedFile::fake()->create('virus.exe', 10, 'application/octet-stream')]]))
            ->assertSessionHasErrors(['attachments.0' => 'File harus berupa PDF, Excel, Word, atau foto (JPG, PNG, WebP).']);
        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], [], ['attachments' => [UploadedFile::fake()->create('besar.pdf', 11000, 'application/pdf')]]))
            ->assertSessionHasErrors(['attachments.0' => 'Satu file paling besar 10 MB.']);

        $this->assertSame(0, $this->store->run(fn (): int => Shipment::query()->count()));
    }

    public function test_files_can_be_added_after_departure_and_removed_but_a_shipment_has_at_most_ten(): void
    {
        Storage::fake('local');
        $purchase = $this->orderedPurchase('10');
        $shipment = $this->draft([$purchase], [$this->row($purchase, 'SPNU 1', '10')], ['departure_date' => today()->toDateString()]);

        $this->actingAs($this->admin)->post($this->url('attachments.store', ['shipment' => $shipment->id]), ['attachments' => [UploadedFile::fake()->create('pl.pdf', 10, 'application/pdf')]])->assertSessionHasNoErrors();

        $attachment = $this->store->run(fn (): ShipmentAttachment => ShipmentAttachment::query()->sole());
        $this->actingAs($this->admin)->delete($this->url('attachments.destroy', ['shipment' => $shipment->id, 'attachment' => $attachment->id]))->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($attachment->path);

        $files = fn (int $count) => array_map(fn (int $number) => UploadedFile::fake()->create("pl{$number}.pdf", 10, 'application/pdf'), range(1, $count));
        $this->actingAs($this->admin)->post($this->url('attachments.store', ['shipment' => $shipment->id]), ['attachments' => $files(10)])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url('attachments.store', ['shipment' => $shipment->id]), ['attachments' => $files(1)])
            ->assertSessionHas('error', 'Satu pengiriman paling banyak punya 10 file.');

        $this->assertSame(10, $this->store->run(fn (): int => ShipmentAttachment::query()->count()));
    }

    public function test_the_files_of_another_shipment_cannot_be_opened_through_this_one(): void
    {
        Storage::fake('local');
        $first = $this->orderedPurchase('10', 'INV-A');
        $second = $this->orderedPurchase('10', 'INV-B');
        $firstShipment = $this->draft([$first]);
        $secondShipment = $this->draft([$second]);

        $this->actingAs($this->admin)->post($this->url('attachments.store', ['shipment' => $firstShipment->id]), ['attachments' => [UploadedFile::fake()->create('pl.pdf', 10, 'application/pdf')]]);
        $attachment = $this->store->run(fn (): ShipmentAttachment => ShipmentAttachment::query()->sole());

        $this->actingAs($this->admin)->get($this->url('attachments.show', ['shipment' => $secondShipment->id, 'attachment' => $attachment->id]))->assertNotFound();
    }

    public function test_a_cancelled_shipment_keeps_its_files_as_they_are(): void
    {
        Storage::fake('local');
        $shipment = $this->draft([$this->orderedPurchase('10')]);
        $this->actingAs($this->admin)->post($this->url('attachments.store', ['shipment' => $shipment->id]), ['attachments' => [UploadedFile::fake()->create('pl.pdf', 10, 'application/pdf')]]);
        $attachment = $this->store->run(fn (): ShipmentAttachment => ShipmentAttachment::query()->sole());
        $this->actingAs($this->admin)->post($this->url('cancel', ['shipment' => $shipment->id]), ['reason' => 'Salah']);

        $this->actingAs($this->admin)->post($this->url('attachments.store', ['shipment' => $shipment->id]), ['attachments' => [UploadedFile::fake()->create('b.pdf', 10, 'application/pdf')]])
            ->assertSessionHas('error', 'Pengiriman yang dibatalkan tidak bisa diubah file-nya.');
        $this->actingAs($this->admin)->delete($this->url('attachments.destroy', ['shipment' => $shipment->id, 'attachment' => $attachment->id]))
            ->assertSessionHas('error', 'Pengiriman yang dibatalkan tidak bisa diubah file-nya.');

        $this->assertSame(1, $this->store->run(fn (): int => ShipmentAttachment::query()->count()));
    }

    public function test_a_shipment_saves_when_the_browser_sends_an_empty_attachments_field(): void
    {
        $purchase = $this->orderedPurchase('10');

        $this->actingAs($this->admin)->post($this->url('store'), $this->body([$purchase], [], ['attachments' => '', 'vessel_name' => '', 'departure_date' => '']))->assertSessionHasNoErrors();

        $this->assertSame(1, $this->store->run(fn (): int => Shipment::query()->count()));
    }

    public function test_a_double_submit_returns_the_first_shipment(): void
    {
        $purchase = $this->orderedPurchase('10');
        $body = $this->body([$purchase]);

        $this->actingAs($this->admin)->post($this->url('store'), $body)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post($this->url('store'), $body)->assertSessionHasNoErrors();

        $this->assertSame(1, $this->store->run(fn (): int => Shipment::query()->count()));
    }
}
