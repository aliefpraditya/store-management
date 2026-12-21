<?php

namespace App\Services;

use App\Services\Concerns\BuildsSheets;

/**
 * The report across the stores as one sheet for a spreadsheet, a row per store and the totals at the end. A store whose
 * database could not be reached has its name and empty figures, as on the screen.
 *
 * @phpstan-import-type StoreRow from CrossStoreReportService
 * @phpstan-import-type StoreFigures from CrossStoreReportService
 */
class CrossStoreReportSheetRows
{
    use BuildsSheets;

    /**
     * @param  array{stores: list<StoreRow>, totals: StoreFigures}  $report  See {@see CrossStoreReportService::report()}.
     * @return array<string, \Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>
     */
    public function sheets(array $report): array
    {
        return ['Per toko' => $this->sheet(
            ['Toko', 'Penjualan kotor', 'Retur', 'Penjualan bersih', 'Nota', 'Laba kotor', 'Selisih stok', 'Pengeluaran', 'Laba bersih'],
            array_map(fn (array $store): array => [$store['name'], ...$this->figures($store['figures'])], $report['stores']),
            ['Jumlah', ...$this->figures($report['totals'])],
        )];
    }

    /**
     * @param  StoreFigures|null  $figures
     * @return list<float|null>
     */
    private function figures(?array $figures): array
    {
        if ($figures === null) {
            return array_fill(0, 8, null);
        }

        return [
            $this->number($figures['gross_total']), $this->number($figures['returns_total']), $this->number($figures['net_total']), $this->number($figures['receipt_count']),
            $this->number($figures['gross_profit']), $this->number($figures['stock_variance_loss']), $this->number($figures['expenses_total']), $this->number($figures['net_profit']),
        ];
    }
}
