<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\StockValuationFilter;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\StockValuationRequest;
use App\Http\Resources\StockLayerResource;
use App\Http\Resources\StockValuationResource;
use App\Models\Category;
use App\Models\Product;
use App\Services\ReportWorkbook;
use App\Services\StockValuationService;
use App\Services\StockValuationSheetRows;
use App\Services\StoreSettingService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The stock valuation report: what the stock is worth by its FIFO layers, product by product, the layers behind one product, and a
 * spreadsheet of the table. It is worked out for now only: a layer knows what is left of it today, not what was left on a past day.
 */
class StockValuationController extends Controller
{
    public function __construct(
        private readonly StockValuationService $valuation,
        private readonly StockValuationSheetRows $sheets,
        private readonly ReportWorkbook $workbook,
        private readonly StoreSettingService $settings,
    ) {}

    /**
     * The summary and the table are deferred props, each in a group of its own, so the page shows at once and they load side by
     * side. Narrowing or turning the table asks for that part alone.
     */
    public function index(StockValuationRequest $request): Response
    {
        return Inertia::render('Tenant/Reports/StockValuation', [
            'filters' => [
                'search' => $request->search(),
                'category' => $request->categoryId(),
                'filter' => $request->filter()?->value ?? '',
            ],
            'summary' => Inertia::defer(fn (): array => $this->valuation->summary(), 'summary'),
            'products' => Inertia::defer(function () use ($request): array {
                $products = $this->valuation->productsPage($request->search(), $request->categoryId(), $request->filter(), $request->productsSort(), $request->productsDirection(), $request->productsPage(), $request->productsPerPage());

                return [
                    'sort' => $request->productsSort(),
                    'direction' => $request->productsDirection(),
                    'data' => StockValuationResource::collection($products->items())->resolve(),
                    'current_page' => $products->currentPage(),
                    'last_page' => $products->lastPage(),
                    'per_page' => $products->perPage(),
                    'from' => $products->firstItem(),
                    'to' => $products->lastItem(),
                    'total' => $products->total(),
                ];
            }, 'products'),
            'filter_options' => StockValuationFilter::options(),
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'per_page_options' => StockValuationService::PER_PAGE_OPTIONS,
        ]);
    }

    /**
     * The table as an xlsx file: every product under the filters and in the order the screen has (its page and size are ignored,
     * the file holds every page), after a sheet with the figures of the whole store.
     */
    public function export(StockValuationRequest $request): StreamedResponse
    {
        $sheets = $this->sheets->sheets(
            $this->valuation->summary(),
            fn (int $page, int $perPage): LengthAwarePaginator => $this->valuation->productsPage($request->search(), $request->categoryId(), $request->filter(), $request->productsSort(), $request->productsDirection(), $page, $perPage),
        );

        return $this->workbook->download($sheets, $this->workbook->fileName('Laporan Nilai Persediaan', $this->settings->letterhead()['name'], today()->toDateString()));
    }

    /**
     * The layers of one product in the order they are taken, with what the product's layers come to and, per warehouse, the stock
     * against what the layers hold. Layers used up are listed only when asked for.
     */
    public function show(Request $request, Product $product): Response
    {
        $isIncludingUsedUp = $request->boolean('include_used_up');
        $layers = $this->valuation->layersPage($product, $isIncludingUsedUp, max($request->integer('page'), 1))
            ->withQueryString()
            ->through(fn ($layer): array => StockLayerResource::make($layer)->resolve());

        $product->load(['category', 'brand']);

        return Inertia::render('Tenant/Reports/StockLayers', [
            'product' => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'category' => $product->category->name,
                'brand' => $product->brand?->name,
                'base_unit' => $product->base_unit_code,
                ...$this->valuation->productFigures($product),
            ],
            'layers' => $layers,
            'is_including_used_up' => $isIncludingUsedUp,
            'urls' => [
                'valuation' => route('tenant.reports.stock.valuation', ['tenant' => tenant('code')]),
            ],
        ]);
    }
}
