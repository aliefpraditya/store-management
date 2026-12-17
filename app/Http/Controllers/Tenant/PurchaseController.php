<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\CarrierType;
use App\Enums\PurchasePaymentMethod;
use App\Enums\PurchaseStatus;
use App\Enums\WarehouseType;
use App\Exceptions\PurchaseException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CancelPurchaseRequest;
use App\Http\Requests\Tenant\ConfirmPurchaseRequest;
use App\Http\Requests\Tenant\DateRangeRequest;
use App\Http\Requests\Tenant\PayPurchaseRequest;
use App\Http\Requests\Tenant\SavePurchaseRequest;
use App\Http\Requests\Tenant\SupplierProductsRequest;
use App\Http\Resources\OrderedBeforeProductResource;
use App\Http\Resources\PurchaseEditResource;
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
use Inertia\Inertia;
use Inertia\Response;

/**
 * Purchases (nota) from suppliers: the list, making and changing a draft with its lines and nota files, confirming it into
 * an order, marking a confirmed one as paid, and cancelling one.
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
            'payment' => $request->string('payment')->toString() ?: null,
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
     * What was ordered from one supplier before, to order it again, newest first. `has_more` says that older products were
     * left out at {@see self::SUPPLIER_PRODUCTS_LIMIT}, so the form can tell the person.
     */
    public function supplierProducts(SupplierProductsRequest $request): JsonResponse
    {
        $supplier = Supplier::query()->findOrFail($request->validated('supplier'));

        $orderedItems = $this->purchaseService->lastOrderedFrom($supplier, self::SUPPLIER_PRODUCTS_LIMIT + 1);
        $productsById = $this->productService->pickerProducts($orderedItems->pluck('product_id')->all())->keyBy('id');

        return response()->json([
            'data' => $orderedItems
                ->take(self::SUPPLIER_PRODUCTS_LIMIT)
                ->map(fn (PurchaseItem $orderedItem): array => OrderedBeforeProductResource::make($orderedItem, $productsById->get($orderedItem->product_id))->resolve())
                ->values(),
            'has_more' => $orderedItems->count() > self::SUPPLIER_PRODUCTS_LIMIT,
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

        $this->loadForResource($purchase);
        $productsById = $this->productService->pickerProducts($purchase->items->pluck('product_id')->all())->keyBy('id');

        return Inertia::render('Tenant/Purchases/Form', [
            'purchase' => PurchaseEditResource::make($purchase, $productsById)->resolve(),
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

    public function confirm(ConfirmPurchaseRequest $request, Purchase $purchase): RedirectResponse
    {
        try {
            $confirmedPurchase = $this->purchaseService->confirm($purchase, $request->user(), $request->paymentInput());
        } catch (PurchaseException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        $paidNote = $confirmedPurchase->isPaid() ? ' Nota tercatat dibayar.' : '';

        return back()->with('success', 'Nota dikonfirmasi. Barang dan harganya sekarang terkunci.'.$paidNote.$this->warehouseQueueNote($confirmedPurchase));
    }

    public function pay(PayPurchaseRequest $request, Purchase $purchase): RedirectResponse
    {
        try {
            $this->purchaseService->recordPayment($purchase, $request->user(), $request->validated());
        } catch (PurchaseException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'Nota ditandai dibayar.');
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
        return PurchaseResource::make($this->loadForResource($purchase))->resolve();
    }

    /** The relations {@see PurchaseResource} (and its edit variant) expects. */
    private function loadForResource(Purchase $purchase): Purchase
    {
        return $purchase->load(['supplier', 'carrier', 'shipment', 'warehouse', 'items.product.productUnits', 'attachments']);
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
            'search_limit' => ProductService::PICKER_MAX_LIMIT,
            'store_url' => route('tenant.purchases.store', ['tenant' => tenant('code')]),
            'index_url' => route('tenant.purchases.index', ['tenant' => tenant('code')]),
            'max_attachments' => PurchaseAttachmentService::MAX_PER_PURCHASE,
        ];
    }
}
