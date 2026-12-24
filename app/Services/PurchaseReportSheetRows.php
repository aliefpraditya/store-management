<?php

namespace App\Services;

use App\Services\Concerns\BuildsSheets;

/**
 * The two purchase reports as sheets for a spreadsheet, with the figures {@see PurchaseReportService} worked out for the
 * screen, so the file and the screen cannot disagree. The last row of each sheet holds the totals.
 *
 * @phpstan-import-type SupplierPurchaseRow from PurchaseReportService
 * @phpstan-import-type SupplierReceivingRow from PurchaseReportService
 */
class PurchaseReportSheetRows
{
    use BuildsSheets;

    /**
     * @param  array{totals: array<string, mixed>, suppliers: list<SupplierPurchaseRow>}  $report  See {@see PurchaseReportService::bySupplier()}.
     * @return array<string, \Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>
     */
    public function bySupplier(array $report): array
    {
        $totals = $report['totals'];

        return ['Pembelian per supplier' => $this->sheet(
            ['Supplier', 'Nota', 'Dipesan', 'Diterima', 'Belum datang', 'Rusak dan kurang', 'Ongkir'],
            array_map(fn (array $row): array => [
                $row['supplier_name'], $this->number($row['purchase_count']), $this->number($row['ordered_total']), $this->number($row['received_total']),
                $this->number($row['pending_total']), $this->number($row['shortfall_total']), $this->number($row['freight_total']),
            ], $report['suppliers']),
            ['Jumlah', $this->number($totals['purchase_count']), $this->number($totals['ordered_total']), $this->number($totals['received_total']), $this->number($totals['pending_total']), $this->number($totals['shortfall_total']), $this->number($totals['freight_total'])],
        )];
    }

    /**
     * @param  array{totals: array<string, mixed>, suppliers: list<SupplierReceivingRow>}  $report  See {@see PurchaseReportService::receivingBySupplier()}.
     * @return array<string, \Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>
     */
    public function receivingBySupplier(array $report): array
    {
        $totals = $report['totals'];

        return ['Penerimaan per supplier' => $this->sheet(
            ['Supplier', 'Penerimaan', 'Nilai barang', 'Ongkos ekspedisi', 'Modal', 'Barang rusak', 'Klaim ekspedisi', 'Klaim supplier'],
            array_map(fn (array $row): array => [
                $row['supplier_name'], $this->number($row['receipt_count']), $this->number($row['goods_total']), $this->number($row['freight_total']), $this->number($row['cost_total']),
                $this->number($row['damaged_total']), $this->number($row['carrier_refund_total']), $this->number($row['supplier_refund_total']),
            ], $report['suppliers']),
            ['Jumlah', $this->number($totals['receipt_count']), $this->number($totals['goods_total']), $this->number($totals['freight_total']), $this->number($totals['cost_total']), $this->number($totals['damaged_total']), $this->number($totals['carrier_refund_total']), $this->number($totals['supplier_refund_total'])],
        )];
    }
}
