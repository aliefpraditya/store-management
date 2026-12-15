<?php

namespace App\Http\Controllers\Central;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\DateRangeRequest;
use App\Services\CrossStoreReportService;
use App\Services\CrossStoreReportSheetRows;
use App\Services\ReportWorkbook;
use App\Services\SalesReportService;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The sales of all the stores side by side, for the head office. The figures come from each store's database, so they are one
 * deferred prop and the page shows at once. The period is made one the report can give, the same as for a store's sales report.
 */
class CrossStoreReportController extends Controller
{
    public function __construct(
        private readonly CrossStoreReportService $report,
        private readonly CrossStoreReportSheetRows $sheets,
        private readonly SalesReportService $salesReport,
        private readonly ReportWorkbook $workbook,
    ) {}

    public function index(DateRangeRequest $request): Response
    {
        $period = $this->salesReport->period($request->fromDate(), $request->toDate());

        return Inertia::render('Central/Reports/Index', [
            'period' => ['from' => $period['from']->toDateString(), 'to' => $period['to']->toDateString()],
            'report' => Inertia::defer(fn (): array => $this->withStoreUrls($this->report->report($period['from'], $period['to']), $period['from']->toDateString(), $period['to']->toDateString()), 'report'),
            'is_period_cut_back' => $period['is_cut_back'],
            'max_days' => SalesReportService::MAX_DAYS,
            'export_url' => route('central.reports.export'),
        ]);
    }

    public function export(DateRangeRequest $request): StreamedResponse
    {
        $period = $this->salesReport->period($request->fromDate(), $request->toDate());

        return $this->workbook->download(
            $this->sheets->sheets($this->report->report($period['from'], $period['to'])),
            $this->workbook->fileName('Laporan Gabungan', 'Semua Toko', "{$period['from']->toDateString()} - {$period['to']->toDateString()}"),
        );
    }

    /**
     * Each store with the address of its own sales report on the same period, for the page to link the store's name to.
     *
     * @param  array{stores: list<array<string, mixed>>}&array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function withStoreUrls(array $report, string $from, string $to): array
    {
        $report['stores'] = array_map(fn (array $store): array => [
            ...$store,
            'sales_report_url' => route('tenant.reports.sales', ['tenant' => $store['code'], 'from' => $from, 'to' => $to]),
        ], $report['stores']);

        return $report;
    }
}
