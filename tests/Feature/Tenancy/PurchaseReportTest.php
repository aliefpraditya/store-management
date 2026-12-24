<?php

namespace Tests\Feature\Tenancy;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseStatus;
use App\Enums\UserRole;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptLine;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Shipment;
use App\Models\ShipmentContainer;
use App\Models\ShipmentLine;
use App\Models\Store;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use Tests\Concerns\BuildsCashierFixtures;
use Tests\Concerns\PreparesStoreDatabase;
use Tests\TestCase;

class PurchaseReportTest extends TestCase
{
    use BuildsCashierFixtures, PreparesStoreDatabase, RefreshDatabase;

    private const STORE_DATABASE = 'store_test_purchase_report';

    private Store $store;

    private User $admin;

    private User $cashier;

    private Supplier $supplierA;

    private Supplier $supplierB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->prepareStoreDatabase(['code' => 'test_purchase_report', 'receipt_prefix' => 'TPR', 'name' => 'Toko Uji']);
        $this->admin = $this->storeUser(UserRole::StoreAdmin);
        $this->cashier = $this->storeUser();
        $this->supplierA = $this->store->run(fn (): Supplier => Supplier::factory()->create(['name' => 'PT Alfa']));
        $this->supplierB = $this->store->run(fn (): Supplier => Supplier::factory()->create(['name' => 'CV Beta']));
    }

    /**
     * @param  array<string, string|int>  $query
     */
    private function url(string $name, array $query = []): string
    {
        return route("tenant.{$name}", ['tenant' => $this->store->code, 'from' => today()->subDays(6)->toDateString(), 'to' => today()->toDateString(), ...$query]);
    }

    /**
     * A nota of one line (PCS, so the quantity is the base quantity too) with its total worked out from it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function purchase(Supplier $supplier, PurchaseStatus $status, int $quantity, int $unitCost, array $attributes = []): PurchaseItem
    {
        return $this->store->run(function () use ($supplier, $status, $quantity, $unitCost, $attributes): PurchaseItem {
            $purchase = Purchase::factory()->create(['supplier_id' => $supplier->id, 'status' => $status, 'total_amount' => $quantity * $unitCost, ...$attributes]);

            return PurchaseItem::factory()->create([
                'purchase_id' => $purchase->id, 'quantity' => $quantity, 'base_quantity' => $quantity,
                'unit_cost' => $unitCost, 'base_unit_cost' => $unitCost, 'subtotal' => $quantity * $unitCost,
            ]);
        });
    }

    private function container(): ShipmentContainer
    {
        return $this->store->run(function (): ShipmentContainer {
            $shipment = Shipment::factory()->create();

            return $shipment->containers()->create(['number' => 'CONT-'.fake()->unique()->numerify('####')]);
        });
    }

    private function packingLine(ShipmentContainer $container, PurchaseItem $item, int $quantity, int $freightCost = 0): ShipmentLine
    {
        return $this->store->run(fn (): ShipmentLine => $container->lines()->create([
            'purchase_item_id' => $item->id, 'quantity' => $quantity, 'base_quantity' => $quantity, 'freight_cost' => $freightCost,
        ]));
    }

    private function receipt(ShipmentContainer $container, GoodsReceiptStatus $status = GoodsReceiptStatus::Received, ?string $arrivalDate = null): GoodsReceipt
    {
        return $this->store->run(fn (): GoodsReceipt => GoodsReceipt::query()->create([
            'client_uuid' => fake()->uuid(), 'number' => 'PN/TST/'.fake()->unique()->numerify('####'), 'shipment_container_id' => $container->id,
            'warehouse_id' => Warehouse::query()->orderBy('id')->value('id'), 'arrival_date' => $arrivalDate ?? today()->toDateString(), 'status' => $status,
            'created_by' => 1, 'created_by_name' => 'Gudang',
        ]));
    }

    /**
     * What the warehouse booked for a packing line: the costs are per base unit, as approving a receipt writes them.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function receiptLine(GoodsReceipt $receipt, ShipmentLine $packingLine, string $received, string $damaged, string $purchaseCost, string $freightCost, array $attributes = []): GoodsReceiptLine
    {
        return $this->store->run(fn (): GoodsReceiptLine => $receipt->lines()->create([
            'shipment_line_id' => $packingLine->id, 'received_quantity' => $received, 'damaged_quantity' => $damaged,
            'purchase_cost' => $purchaseCost, 'freight_cost' => $freightCost, ...$attributes,
        ]));
    }

    /**
     * The notas of the two suppliers the reports are tested on:
     * - Alfa: a completed nota of 10 at 5.000 that came 8 good and 2 damaged (freight 2.000 a piece, 14.000 refunded by the carrier),
     *   and a nota of 20 at 3.000 that was ordered and has not come;
     * - Beta: a nota of 10 at 4.000 on its way, of which 6 are received in a first container;
     * and the ones that must not count: a draft, a cancelled nota and a nota of last year.
     */
    private function buildPurchases(): void
    {
        $completed = $this->purchase($this->supplierA, PurchaseStatus::Completed, 10, 5000);
        $container = $this->container();
        $receipt = $this->receipt($container);
        $this->receiptLine($receipt, $this->packingLine($container, $completed, 10, 20000), '8', '2', '5000', '2000', ['carrier_refund_amount' => '14000']);

        $this->purchase($this->supplierA, PurchaseStatus::Ordered, 20, 3000);
        $this->purchase($this->supplierA, PurchaseStatus::Draft, 5, 1000);
        $this->purchase($this->supplierA, PurchaseStatus::Cancelled, 5, 1000);
        $this->purchase($this->supplierA, PurchaseStatus::Ordered, 50, 1000, ['purchase_date' => today()->subYear()->toDateString()]);

        $onItsWay = $this->purchase($this->supplierB, PurchaseStatus::Shipped, 10, 4000);
        $firstContainer = $this->container();
        $this->receiptLine($this->receipt($firstContainer), $this->packingLine($firstContainer, $onItsWay, 6, 6000), '6', '0', '4000', '1000');
        $this->packingLine($this->container(), $onItsWay, 4, 4000);
    }

    private function loaded(string $name, callable $assertions): void
    {
        $this->actingAs($this->admin)->get($this->url($name))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $assertions($reload)));
    }

    /**
     * @return list<list<string|float|null>>
     */
    private function rowsOf(TestResponse $response): array
    {
        $path = tempnam(sys_get_temp_dir(), 'purchase-export').'.xlsx';
        file_put_contents($path, $response->streamedContent());
        $reader = new XlsxReader;
        $reader->open($path);
        $rows = [];

        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }

        $reader->close();
        unlink($path);

        return $rows;
    }

    public function test_only_someone_with_the_purchase_report_permission_may_open_it(): void
    {
        foreach (['purchases', 'purchases.receiving', 'purchases.export', 'purchases.receiving.export'] as $name) {
            $this->actingAs($this->cashier)->get($this->url("reports.{$name}"))->assertForbidden();
        }

        $this->actingAs($this->admin)->get($this->url('reports.purchases'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Tenant/Reports/PurchaseSuppliers'));
        $this->actingAs($this->admin)->get($this->url('reports.purchases.receiving'))->assertOk()->assertInertia(fn (Assert $page) => $page->component('Tenant/Reports/PurchaseReceiving'));
    }

    public function test_the_reports_menu_has_a_permission_of_its_own(): void
    {
        $warehouseClerk = $this->storeUser(UserRole::WarehouseStaff);

        $this->actingAs($warehouseClerk)->get($this->url('reports.purchases'))->assertForbidden();
        $this->actingAs($warehouseClerk)->get($this->url('reports.expenses'))->assertForbidden();
    }

    public function test_each_supplier_shows_what_was_ordered_what_came_and_what_did_not(): void
    {
        $this->buildPurchases();

        $this->loaded('reports.purchases', fn (Assert $reload) => $reload
            ->has('report.suppliers', 2)
            ->where('report.suppliers.0.supplier_name', 'PT Alfa')
            ->where('report.suppliers.0.purchase_count', 2)
            ->where('report.suppliers.0.ordered_total', '110000.00')
            ->where('report.suppliers.0.received_total', '40000.00')
            ->where('report.suppliers.0.pending_total', '60000.00')
            ->where('report.suppliers.0.shortfall_total', '10000.00')
            ->where('report.suppliers.0.freight_total', '20000.00')
            ->where('report.suppliers.1.supplier_name', 'CV Beta')
            ->where('report.suppliers.1.purchase_count', 1)
            ->where('report.suppliers.1.ordered_total', '40000.00')
            ->where('report.suppliers.1.received_total', '24000.00')
            ->where('report.suppliers.1.pending_total', '16000.00')
            ->where('report.suppliers.1.shortfall_total', '0.00')
            ->where('report.suppliers.1.freight_total', '10000.00')
            ->where('report.totals', ['purchase_count' => 3, 'ordered_total' => '150000.00', 'received_total' => '64000.00', 'pending_total' => '76000.00', 'shortfall_total' => '10000.00', 'freight_total' => '30000.00']));
    }

    public function test_what_was_ordered_is_never_less_than_what_came_plus_what_is_pending_plus_what_fell_short(): void
    {
        $this->buildPurchases();

        $this->loaded('reports.purchases', function (Assert $reload): void {
            $totals = $reload->toArray()['props']['report']['totals'];

            $this->assertSame(
                $totals['ordered_total'],
                number_format((float) $totals['received_total'] + (float) $totals['pending_total'] + (float) $totals['shortfall_total'], 2, '.', ''),
            );
        });
    }

    public function test_a_receipt_that_was_cancelled_does_not_count_as_received(): void
    {
        $item = $this->purchase($this->supplierA, PurchaseStatus::Shipped, 10, 5000);
        $container = $this->container();
        $this->receiptLine($this->receipt($container, GoodsReceiptStatus::Cancelled), $this->packingLine($container, $item, 10), '10', '0', '5000', '0');

        $this->loaded('reports.purchases', fn (Assert $reload) => $reload
            ->where('report.suppliers.0.received_total', '0.00')
            ->where('report.suppliers.0.pending_total', '50000.00'));
    }

    public function test_a_period_without_purchases_lists_no_supplier(): void
    {
        $this->loaded('reports.purchases', fn (Assert $reload) => $reload
            ->has('report.suppliers', 0)
            ->where('report.totals.ordered_total', '0.00'));
    }

    public function test_the_receiving_report_values_the_goods_that_came_in_and_their_freight_per_supplier(): void
    {
        $this->buildPurchases();

        $this->loaded('reports.purchases.receiving', fn (Assert $reload) => $reload
            ->has('report.suppliers', 2)
            ->where('report.suppliers.0.supplier_name', 'PT Alfa')
            ->where('report.suppliers.0.receipt_count', 1)
            ->where('report.suppliers.0.goods_total', '40000.00')
            ->where('report.suppliers.0.freight_total', '16000.00')
            ->where('report.suppliers.0.cost_total', '56000.00')
            ->where('report.suppliers.0.damaged_total', '10000.00')
            ->where('report.suppliers.0.carrier_refund_total', '14000.00')
            ->where('report.suppliers.0.supplier_refund_total', '0.00')
            ->where('report.suppliers.1.supplier_name', 'CV Beta')
            ->where('report.suppliers.1.goods_total', '24000.00')
            ->where('report.suppliers.1.freight_total', '6000.00')
            ->where('report.suppliers.1.cost_total', '30000.00')
            ->where('report.totals.cost_total', '86000.00')
            ->where('report.totals.receipt_count', 2));
    }

    public function test_a_container_with_goods_of_two_suppliers_counts_once_in_the_total_and_once_for_each_supplier(): void
    {
        $alfaItem = $this->purchase($this->supplierA, PurchaseStatus::Shipped, 10, 5000);
        $betaItem = $this->purchase($this->supplierB, PurchaseStatus::Shipped, 10, 4000);
        $container = $this->container();
        $receipt = $this->receipt($container);
        $this->receiptLine($receipt, $this->packingLine($container, $alfaItem, 10), '10', '0', '5000', '0');
        $this->receiptLine($receipt, $this->packingLine($container, $betaItem, 10), '10', '0', '4000', '0');

        $this->loaded('reports.purchases.receiving', fn (Assert $reload) => $reload
            ->where('report.suppliers.0.receipt_count', 1)
            ->where('report.suppliers.1.receipt_count', 1)
            ->where('report.totals.receipt_count', 1)
            ->where('report.totals.goods_total', '90000.00'));
    }

    public function test_receipts_are_counted_by_the_day_the_goods_arrived_not_the_day_of_the_nota(): void
    {
        $item = $this->purchase($this->supplierA, PurchaseStatus::Completed, 10, 5000, ['purchase_date' => today()->subMonths(2)->toDateString()]);
        $container = $this->container();
        $this->receiptLine($this->receipt($container, arrivalDate: today()->toDateString()), $this->packingLine($container, $item, 10), '10', '0', '5000', '0');

        $this->loaded('reports.purchases.receiving', fn (Assert $reload) => $reload->where('report.suppliers.0.goods_total', '50000.00'));
        $this->loaded('reports.purchases', fn (Assert $reload) => $reload->has('report.suppliers', 0));
    }

    public function test_the_purchase_export_holds_the_rows_and_totals_of_the_screen(): void
    {
        $this->buildPurchases();

        $response = $this->actingAs($this->admin)->get($this->url('reports.purchases.export'))->assertOk();
        $rows = $this->rowsOf($response);

        $this->assertEquals(['Supplier', 'Nota', 'Dipesan', 'Diterima', 'Belum datang', 'Rusak dan kurang', 'Ongkir'], $rows[0]);
        $this->assertEquals(['PT Alfa', 2.0, 110000.0, 40000.0, 60000.0, 10000.0, 20000.0], $rows[1]);
        $this->assertEquals(['Jumlah', 3.0, 150000.0, 64000.0, 76000.0, 10000.0, 30000.0], $rows[3]);
        $this->assertStringContainsString('Laporan Pembelian Toko Uji', $response->headers->get('content-disposition'));
    }

    public function test_the_receiving_export_holds_the_rows_and_totals_of_the_screen(): void
    {
        $this->buildPurchases();

        $rows = $this->rowsOf($this->actingAs($this->admin)->get($this->url('reports.purchases.receiving.export'))->assertOk());

        $this->assertEquals(['Supplier', 'Penerimaan', 'Nilai barang', 'Ongkos ekspedisi', 'Modal', 'Barang rusak', 'Klaim ekspedisi', 'Klaim supplier'], $rows[0]);
        $this->assertEquals(['PT Alfa', 1.0, 40000.0, 16000.0, 56000.0, 10000.0, 14000.0, 0.0], $rows[1]);
        $this->assertEquals(['Jumlah', 2.0, 64000.0, 22000.0, 86000.0, 10000.0, 14000.0, 0.0], $rows[3]);
    }
}
