<?php

namespace App\Services;

use App\Services\Concerns\BuildsSheets;
use Carbon\CarbonImmutable;

/**
 * The expense report as sheets for a spreadsheet: per category, per day, and every expense of the period with its number, for
 * whoever keeps the books. The figures are those of {@see ExpenseReportService}, so the file and the screen cannot disagree.
 *
 * @phpstan-import-type ExpenseReportTotals from ExpenseReportService
 * @phpstan-import-type ExpenseReportCategory from ExpenseReportService
 * @phpstan-import-type ExpenseReportDay from ExpenseReportService
 */
class ExpenseReportSheetRows
{
    use BuildsSheets;

    public function __construct(private readonly ExpenseReportService $report) {}

    /**
     * @param  array{totals: ExpenseReportTotals, categories: list<ExpenseReportCategory>, days: list<ExpenseReportDay>}  $summary  See {@see ExpenseReportService::summary()}.
     * @return array<string, \Generator<int, list<string|float|null>, mixed, list<string|float|null>|null>>
     */
    public function sheets(array $summary, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $totals = $summary['totals'];

        return [
            'Per kategori' => $this->sheet(
                ['Kategori', 'Jumlah catatan', 'Pengeluaran', 'Dari laci kasir', 'Dari sumber lain', 'Porsi (%)'],
                array_map(fn (array $row): array => [
                    $row['name'], $this->number($row['expense_count']), $this->number($row['amount']), $this->number($row['drawer_amount']), $this->number($row['other_amount']), $this->number($row['share_percent']),
                ], $summary['categories']),
                ['Jumlah', $this->number($totals['expense_count']), $this->number($totals['total']), $this->number($totals['drawer_total']), $this->number($totals['other_total']), null],
            ),
            'Per hari' => $this->sheet(
                ['Tanggal', 'Jumlah catatan', 'Pengeluaran'],
                array_map(fn (array $row): array => [$row['date'], $this->number($row['expense_count']), $this->number($row['amount'])], $summary['days']),
                ['Jumlah', $this->number($totals['expense_count']), $this->number($totals['total'])],
            ),
            'Rincian' => $this->sheet(
                ['Tanggal', 'No. pengeluaran', 'Kategori', 'Sumber', 'Dibayar ke', 'Keterangan', 'Jumlah'],
                $this->report->lines($from, $to)->map(fn (array $line): array => [
                    $line['business_date'], $line['number'], $line['category_name'], $line['source_label'], $line['paid_to'], $line['description'], $this->number($line['amount']),
                ]),
                ['Jumlah', null, null, null, null, null, $this->number($totals['total'])],
            ),
        ];
    }
}
