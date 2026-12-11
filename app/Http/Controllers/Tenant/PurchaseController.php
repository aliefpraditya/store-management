<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\CarrierType;
use App\Enums\PurchasePaymentMethod;
use App\Enums\PurchaseStatus;
use App\Enums\WarehouseType;
use App\Exceptions\PurchaseException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CancelPurchaseRequest;
use App\Http\Requests\Tenant\DateRangeRequest;
use App\Http\Requests\Tenant\PayPurchaseRequest;
use App\Http\Requests\Tenant\SavePurchaseRequest;
use App\Http\Resources\ProductPickerResource;
use App\Http\Resources\PurchaseListResource;
use App\Http\Resources\PurchaseResource;
use App\Models\Carrier;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Services\CarrierService;
use App\Services\ProductService;
use App\Services\PurchaseAttachmentService;
use App\Services\PurchaseService;
use App\Services\RegionSuggestions;
use App\Services\SupplierService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Purchases (nota) from suppliers: the list, making and changing a draft with its lines and nota files, confirming it into
 * an order, and cancelling one.
 */
class PurchaseController extends Controller
{
    private const LIST_PER_PAGE = 25;

    private const SUPPLIER_PRODUCTS_LIMIT = 200;

    public function __construct(
        private readonly PurchaseService $purchaseService,
        private readonly SupplierService $supplierService,
        private readonly CarrierService $carrierService,
        private readonly RegionSuggestions $regionSuggestions,
        private readonly ProductService $productService,
    ) {}

    public function index(DateRangeRequest $request): Response
    {
        $filters = [
            'from' => $request->fromDate()?->toDateString(),
            'to' => $request->toDate()?->toDateString(),
            'supplier' => $request->integer('supplier') ?: null,
            'carrier' => $request->integer('carrier') ?: null,
            'status' => $request->string('status')->toString() ?: null,
            'search' => $request->string('search')->trim()->toString() ?: null,
        ];

        return Inertia::render('Tenant/Purchases/Index', [
            'purchases' => $this->purchaseService->paginate($filters, self::LIST_PER_PAGE)
                ->through(fn (Purchase $purchase): array => PurchaseListResource::make($purchase)->resolve()),
            'filters' => $filters,
            'suppliers' => Supplier::query()->orderBy('name')->get(['id', 'name']),
            'carriers' => Carrier::query()->orderBy('name')->get(['id', 'name']),
            'statuses' => PurchaseStatus::options(),
            'create_url' => route('tenant.purchases.create', ['tenant' => tenant('code')]),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Tenant/Purchases/Form', [
            'purchase' => null,
            ...$this->formOptions(),
        ]);
    }

    /**
     * What was ordered from one supplier before, to order it again: each product as the pickers show it (with its stock),
     * plus the unit, price and date of its latest nota. A product that is no longer sold is left out.
     */
    public function supplierProducts(Request $request): JsonResponse
    {
        $supplier = Supplier::query()->findOrFail($request->integer('supplier'));

        $lastItems = $this->purchaseService->lastOrderedFrom($supplier, self::SUPPLIER_PRODUCTS_LIMIT);
        $products = $this->productService->pickerProducts($lastItems->pluck('product_id')->all())->keyBy('id');

        return response()->json([
            'data' => $lastItems
                ->filter(fn (PurchaseItem $item): bool => $products->get($item->product_id)?->is_active === true)
                ->map(fn (PurchaseItem $item): array => [
                    ...ProductPickerResource::make($products->get($item->product_id), true)->resolve(),
                    'last_unit_code' => $item->unit_code,
                    'last_unit_cost' => $item->unit_cost,
                    'last_purchased_on' => $item->purchase->purchase_date->toDateString(),
                ])
                ->values(),
        ]);
    }

    public function store(SavePurchaseRequest $request): RedirectResponse
    {
        try {
            $purchase = $this->purchaseService->create($request->user(), $request->safe()->except('attachments'), $request->file('attachments', []));
        } catch (PurchaseException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('tenant.purchases.show', ['tenant' => tenant('code'), 'purchase' => $purchase->id])
            ->with('success', 'Nota dibuat sebagai draft. Periksa lalu konfirmasi bila sudah benar.');
    }

    public function show(Purchase $purchase): Response
    {
        return Inertia::render('Tenant/Purchases/Show', [
            'purchase' => $this->resourceOf($purchase),
            'payment_methods' => PurchasePaymentMethod::options(),
        ]);
    }

    public function edit(Purchase $purchase): Response|RedirectResponse
    {
        if (! $purchase->status->isEditable()) {
            return redirect()
                ->route('tenant.purchases.show', ['tenant' => tenant('code'), 'purchase' => $purchase->id])
                ->with('error', PurchaseException::notEditable()->getMessage());
        }

        return Inertia::render('Tenant/Purchases/Form', [
            'purchase' => $this->withStockOnItems($this->resourceOf($purchase), $purchase),
            ...$this->formOptions($purchase),
        ]);
    }

    public function update(SavePurchaseRequest $request, Purchase $purchase): RedirectResponse
    {
        try {
            $this->purchaseService->update($purchase, $request->user(), $request->safe()->except('attachments'), $request->file('attachments', []));
        } catch (PurchaseException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('tenant.purchases.show', ['tenant' => tenant('code'), 'purchase' => $purchase->id])
            ->with('success', 'Nota disimpan.');
    }

    public function confirm(Request $request, Purchase $purchase): RedirectResponse
    {
        try {
            $confirmedPurchase = $this->purchaseService->confirm($purchase, $request->user());
        } catch (PurchaseException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Nota dikonfirmasi. Barang dan harganya sekarang terkunci.'.$this->warehouseQueueNote($confirmedPurchase));
    }

    public function pay(PayPurchaseRequest $request, Purchase $purchase): RedirectResponse
    {
        try {
            $paidPurchase = $this->purchaseService->confirmAndPay($purchase, $request->user(), $request->validated());
        } catch (PurchaseException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Nota dikonfirmasi dan dibayar. Barang dan harganya sekarang terkunci.'.$this->warehouseQueueNote($paidPurchase));
    }

    public function cancel(CancelPurchaseRequest $request, Purchase $purchase): RedirectResponse
    {
        try {
            $this->purchaseService->cancel($purchase, $request->validated('reason'));
        } catch (PurchaseException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Nota dibatalkan.');
    }

    /** A purchase the store delivers itself waits at the warehouse as soon as it is confirmed, which is worth saying. */
    private function warehouseQueueNote(Purchase $purchase): string
    {
        return $purchase->is_delivered_by_store ? ' Barang menunggu diterima di Penerimaan Gudang.' : '';
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceOf(Purchase $purchase): array
    {
        return PurchaseResource::make($purchase->load(['supplier', 'carrier', 'shipment', 'warehouse', 'items.product.productUnits', 'attachments']))->resolve();
    }

    /**
     * The edit form shows each line's current stock beside its quantity, so its products come as the pickers show them
     * (units and stock) instead of the plain product of the detail screen.
     *
     * @param  array<string, mixed>  $purchaseResource
     * @return array<string, mixed>
     */
    private function withStockOnItems(array $purchaseResource, Purchase $purchase): array
    {
        $products = $this->productService->pickerProducts($purchase->items->pluck('product_id')->all())->keyBy('id');

        $purchaseResource['items'] = collect($purchaseResource['items'])
            ->map(fn (array $item): array => [...$item, 'product' => ProductPickerResource::make($products->get($item['product']['id']), true)->resolve()])
            ->values()
            ->all();

        return $purchaseResource;
    }

    /**
     * What the form offers to choose from: the suppliers that can still be bought from, the carriers the goods can be sent
     * with (plus the one a purchase being edited already has), and the sellable warehouses a nota can be meant for (the
     * default one first). Suppliers and carriers carry their city, so the form can suggest the carrier in the supplier's city, and
     * a supplier says whether the store delivers its goods itself, which the form ticks for the nota. The region suggestions,
     * carrier types and store URLs feed the windows that add a supplier or a carrier typed in the nota without leaving it.
     *
     * @return array<string, mixed>
     */
    private function formOptions(?Purchase $editedPurchase = null): array
    {
        return [
            'suppliers' => $this->supplierService->active()->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name, 'city' => $supplier->city, 'is_delivered_by_store' => $supplier->is_delivered_by_store])->values(),
            'carriers' => $this->carrierService->selectable($editedPurchase?->carrier_id)->map(fn (Carrier $carrier): array => ['id' => $carrier->id, 'name' => $carrier->name, 'city' => $carrier->city])->values(),
            'warehouses' => Warehouse::query()->where('type', WarehouseType::Sellable)->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name']),
            'regions' => $this->regionSuggestions->all(),
            'carrier_types' => CarrierType::options(),
            'supplier_store_url' => route('tenant.suppliers.store', ['tenant' => tenant('code')]),
            'carrier_store_url' => route('tenant.carriers.store', ['tenant' => tenant('code')]),
            'supplier_products_url' => route('tenant.purchases.supplier-products', ['tenant' => tenant('code')]),
            'search_url' => route('tenant.products.search', ['tenant' => tenant('code')]),
            'store_url' => route('tenant.purchases.store', ['tenant' => tenant('code')]),
            'index_url' => route('tenant.purchases.index', ['tenant' => tenant('code')]),
            'max_attachments' => PurchaseAttachmentService::MAX_PER_PURCHASE,
        ];
    }
}
