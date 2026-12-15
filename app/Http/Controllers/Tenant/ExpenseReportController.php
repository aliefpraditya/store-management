<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\DateRangeRequest;
use App\Services\ExpenseReportService;
use App\Services\ExpenseReportSheetRows;
use App\Services\ReportWorkbook;
use App\Services\SalesReportService;
use App\Services\StoreSettingService;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * What the store spent on running costs in a period: the figures with the categories and the days, and the biggest single
 * expenses, as deferred props in a group each so the page shows at once and they load side by side; and a spreadsheet with every
 * expense. The period is made one the report can give, the same as for the sales report.
 */
class ExpenseReportController extends Controller
{
    public function __construct(
        private readonly ExpenseReportService $expenseReport,
        private readonly ExpenseReportSheetRows $sheets,
        private readonly SalesReportService $salesReport,
        private readonly ReportWorkbook $workbook,
        private readonly StoreSettingService $settings,
    ) {}

    public function index(DateRangeRequest $request): Response
    {
        $period = $this->salesReport->period($request->fromDate(), $request->toDate());

        return Inertia::render('Tenant/Reports/Expenses', [
            'period' => ['from' => $period['from']->toDateString(), 'to' => $period['to']->toDateString()],
            'summary' => Inertia::defer(fn (): array => $this->expenseReport->summary($period['from'], $period['to']), 'summary'),
            'largest' => Inertia::defer(fn (): array => $this->expenseReport->largest($period['from'], $period['to']), 'largest'),
            'is_period_cut_back' => $period['is_cut_back'],
            'max_days' => SalesReportService::MAX_DAYS,
        ]);
    }

    public function export(DateRangeRequest $request): StreamedResponse
    {
        $period = $this->salesReport->period($request->fromDate(), $request->toDate());
        $fileName = $this->workbook->fileName('Laporan Pengeluaran', $this->settings->letterhead()['name'], "{$period['from']->toDateString()} - {$period['to']->toDateString()}");

        return $this->workbook->download(
            $this->sheets->sheets($this->expenseReport->summary($period['from'], $period['to']), $period['from'], $period['to']),
            $fileName,
        );
    }
}
