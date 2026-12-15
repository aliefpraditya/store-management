<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\DateRangeRequest;
use App\Services\PurchaseReportService;
use App\Services\PurchaseReportSheetRows;
use App\Services\ReportWorkbook;
use App\Services\SalesReportService;
use App\Services\StoreSettingService;
use Carbon\CarbonImmutable;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The purchase reports of the store: what was bought from each supplier and how much of it arrived, and what the goods that came
 * in were worth. Each is a page of its own, with the figures as one deferred prop so the page shows at once, and a spreadsheet
 * of the same figures. The period is made one the report can give, the same as for the sales report.
 */
class PurchaseReportController extends Controller
{
    public function __construct(
        private readonly PurchaseReportService $purchaseReport,
        private readonly PurchaseReportSheetRows $sheets,
        private readonly SalesReportService $salesReport,
        private readonly ReportWorkbook $workbook,
        private readonly StoreSettingService $settings,
    ) {}

    public function suppliers(DateRangeRequest $request): Response
    {
        $period = $this->salesReport->period($request->fromDate(), $request->toDate());

        return Inertia::render('Tenant/Reports/PurchaseSuppliers', [
            ...$this->periodProps($period),
            'report' => Inertia::defer(fn (): array => $this->purchaseReport->bySupplier($period['from'], $period['to']), 'report'),
        ]);
    }

    public function receiving(DateRangeRequest $request): Response
    {
        $period = $this->salesReport->period($request->fromDate(), $request->toDate());

        return Inertia::render('Tenant/Reports/PurchaseReceiving', [
            ...$this->periodProps($period),
            'report' => Inertia::defer(fn (): array => $this->purchaseReport->receivingBySupplier($period['from'], $period['to']), 'report'),
        ]);
    }

    public function suppliersExport(DateRangeRequest $request): StreamedResponse
    {
        $period = $this->salesReport->period($request->fromDate(), $request->toDate());

        return $this->workbook->download(
            $this->sheets->bySupplier($this->purchaseReport->bySupplier($period['from'], $period['to'])),
            $this->fileName('Laporan Pembelian', $period),
        );
    }

    public function receivingExport(DateRangeRequest $request): StreamedResponse
    {
        $period = $this->salesReport->period($request->fromDate(), $request->toDate());

        return $this->workbook->download(
            $this->sheets->receivingBySupplier($this->purchaseReport->receivingBySupplier($period['from'], $period['to'])),
            $this->fileName('Laporan Penerimaan', $period),
        );
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, is_cut_back: bool}  $period
     * @return array{period: array{from: string, to: string}, is_period_cut_back: bool, max_days: int}
     */
    private function periodProps(array $period): array
    {
        return [
            'period' => ['from' => $period['from']->toDateString(), 'to' => $period['to']->toDateString()],
            'is_period_cut_back' => $period['is_cut_back'],
            'max_days' => SalesReportService::MAX_DAYS,
        ];
    }

    /**
     * @param  array{from: CarbonImmutable, to: CarbonImmutable, is_cut_back: bool}  $period
     */
    private function fileName(string $reportName, array $period): string
    {
        return $this->workbook->fileName($reportName, $this->settings->letterhead()['name'], "{$period['from']->toDateString()} - {$period['to']->toDateString()}");
    }
}
