<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\ProductListRequest;
use App\Http\Resources\ReportExportResource;
use App\Services\ProductService;
use App\Services\ProductSheetRows;
use App\Services\ReportExportService;
use App\Services\ReportWorkbook;
use App\Services\StoreSettingService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;

/**
 * Starts the item list as an xlsx file, made in the background (see {@see ReportExportService}). It takes the same search,
 * filters and ordering as the list's page (the page is ignored: the file holds every page), so what is on the screen is what is
 * in the file.
 */
class ProductExportController extends Controller
{
    public function __construct(
        private readonly ProductService $products,
        private readonly ProductSheetRows $sheetRows,
        private readonly ReportExportService $exports,
        private readonly ReportWorkbook $workbook,
        private readonly StoreSettingService $settings,
    ) {}

    public function __invoke(ProductListRequest $request): JsonResponse
    {
        $sheets = $this->sheetRows->sheets(
            fn (int $page, int $perPage): LengthAwarePaginator => $this->products->paginateProducts($request->search(), $request->categoryId(), $request->brandId(), $request->status(), $request->condition(), $request->sort(), $request->direction(), $perPage, $page),
        );
        $fileName = $this->workbook->fileName('Daftar Barang', $this->settings->letterhead()['name'], today()->toDateString());

        return ReportExportResource::make($this->exports->start($request->user(), 'Daftar Barang', $fileName, $sheets))->startedResponse();
    }
}
