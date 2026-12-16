<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\IdleStockRequest;
use App\Http\Requests\Tenant\RestockRequest;
use App\Http\Requests\Tenant\StockMovementRequest;
use App\Http\Requests\Tenant\StockReportRequest;
use App\Http\Resources\ReportExportResource;
use App\Services\IdleStockService;
use App\Services\ReportExportService;
use App\Services\ReportWorkbook;
use App\Services\RestockReportService;
use App\Services\SalesReportService;
use App\Services\StockMovementReportService;
use App\Services\StockReportService;
use App\Services\StockReportSheetRows;
use App\Services\StoreSettingService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Starts the tables of the stock report as xlsx files, one file per tab, each made in the background (see {@see ReportExportService}). Each takes the same filters and ordering as the tab's
 * page (the page and its size are ignored: the file holds every page), so what is on the screen is what is in the file.
 */
class StockReportExportController extends Controller
{
    public function __construct(
        private readonly StockReportService $stockReport,
        private readonly RestockReportService $restockReport,
        private readonly IdleStockService $idleStock,
        private readonly StockMovementReportService $stockMovements,
        private readonly SalesReportService $salesReport,
        private readonly StockReportSheetRows $sheetRows,
        private readonly ReportExportService $exports,
        private readonly ReportWorkbook $workbook,
        private readonly StoreSettingService $settings,
    ) {}

    public function positions(StockReportRequest $request): JsonResponse
    {
        $asOf = $request->asOf();

        return $this->start($request, 'Laporan Posisi Stok', ($asOf ?? today())->toDateString(), $this->sheetRows->positions(
            fn (int $page, int $perPage): LengthAwarePaginator => $this->stockReport->positionsPage($request->search(), $request->categoryId(), $request->brandId(), $request->status(), $request->positionsSort(), $request->positionsDirection(), $page, $perPage, $asOf),
        ));
    }

    public function restock(RestockRequest $request): JsonResponse
    {
        return $this->start($request, 'Laporan Perputaran Stok', today()->toDateString(), $this->sheetRows->restock(
            fn (int $page, int $perPage): LengthAwarePaginator => $this->restockReport->page($request->window(), $request->cover(), $request->categoryId(), $request->sort(), $request->direction(), $page, $perPage, $request->isListingAllProducts()),
        ));
    }

    public function idle(IdleStockRequest $request): JsonResponse
    {
        return $this->start($request, 'Laporan Stok Tidak Terjual', today()->toDateString(), $this->sheetRows->idle(
            fn (int $page, int $perPage): LengthAwarePaginator => $this->idleStock->page($request->days(), $request->categoryId(), $page, $perPage),
        ));
    }

    public function movements(StockMovementRequest $request): JsonResponse
    {
        $period = $this->salesReport->period($request->fromDate(), $request->toDate());

        return $this->start($request, 'Laporan Pergerakan Stok', "{$period['from']->toDateString()} - {$period['to']->toDateString()}", $this->sheetRows->movements(
            fn (int $page, int $perPage): LengthAwarePaginator => $this->stockMovements->page($period['from'], $period['to'], $request->search(), $request->categoryId(), $request->sort(), $request->direction(), $page, $perPage),
        ));
    }

    /**
     * @param  array<string, \Generator>  $sheets
     */
    private function start(Request $request, string $reportName, string $subject, array $sheets): JsonResponse
    {
        $fileName = $this->workbook->fileName($reportName, $this->settings->letterhead()['name'], $subject);

        return ReportExportResource::make($this->exports->start($request->user(), $reportName, $fileName, $sheets))->startedResponse();
    }
}
