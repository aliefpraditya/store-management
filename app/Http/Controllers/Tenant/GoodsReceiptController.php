<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\GoodsReceiptStatus;
use App\Enums\StockReferenceType;
use App\Exceptions\GoodsReceiptException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\CancelGoodsReceiptRequest;
use App\Http\Requests\Tenant\SaveGoodsReceiptRequest;
use App\Http\Resources\GoodsReceiptListResource;
use App\Http\Resources\GoodsReceiptResource;
use App\Http\Resources\ReceivingContainerResource;
use App\Http\Resources\ServedOrdersResource;
use App\Models\GoodsReceipt;
use App\Models\ShipmentContainer;
use App\Models\Warehouse;
use App\Services\CustomerOrderArrivalService;
use App\Services\GoodsReceiptPostingService;
use App\Services\GoodsReceiptService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Receiving at the warehouse, one container at a time: the containers waiting and the receipts made, checking a container into a
 * draft, submitting it, and what the approver does with a submitted one (approve it, send it back) or an approved one (take it
 * back).
 */
class GoodsReceiptController extends Controller
{
    private const LIST_PER_PAGE = 25;

    public function __construct(
        private readonly GoodsReceiptService $receiptService,
        private readonly GoodsReceiptPostingService $postingService,
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'search' => $request->string('search')->trim()->toString() ?: null,
            'status' => $request->string('status')->toString() ?: null,
        ];

        return Inertia::render('Tenant/GoodsReceipts/Index', [
            'receipts' => $this->receiptService->paginate($filters, self::LIST_PER_PAGE)
                ->through(fn (GoodsReceipt $receipt): array => GoodsReceiptListResource::make($receipt)->resolve()),
            'waiting_containers' => ReceivingContainerResource::collection($this->receiptService->waitingContainers())->resolve(),
            'filters' => $filters,
            'statuses' => GoodsReceiptStatus::options(),
        ]);
    }

    public function create(Request $request): Response|RedirectResponse
    {
        $container = ShipmentContainer::query()
            ->with(['shipment.carrier', 'lines.purchaseItem.purchase.supplier', 'lines.purchaseItem.product'])
            ->find($request->integer('container'));

        if ($container === null) {
            return redirect()->route('tenant.goods-receipts.index', ['tenant' => tenant('code')])->with('error', 'Pilih muatan yang mau diterima dari daftar.');
        }

        $holdingReceipt = $container->receipts()->where('status', '!=', GoodsReceiptStatus::Cancelled)->first();

        if ($holdingReceipt !== null) {
            return redirect()
                ->route('tenant.goods-receipts.show', ['tenant' => tenant('code'), 'goodsReceipt' => $holdingReceipt->id])
                ->with('error', GoodsReceiptException::containerAlreadyReceived($holdingReceipt->number)->getMessage());
        }

        return Inertia::render('Tenant/GoodsReceipts/Form', [
            'receipt' => null,
            'container' => ReceivingContainerResource::make($container)->resolve(),
            ...$this->formOptions(),
        ]);
    }

    public function store(SaveGoodsReceiptRequest $request): RedirectResponse
    {
        try {
            $receipt = $this->receiptService->create($request->user(), $request->validated());
        } catch (GoodsReceiptException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('tenant.goods-receipts.show', ['tenant' => tenant('code'), 'goodsReceipt' => $receipt->id])
            ->with('success', 'Penerimaan disimpan sebagai draft. Ajukan bila pengecekan muatan sudah selesai.');
    }

    /**
     * `served_orders` says which customer orders the goods are set aside for: the ones they were set aside for once the
     * receipt is approved, an estimate of the ones they would be while it still waits for approval.
     */
    public function show(Request $request, GoodsReceipt $goodsReceipt, CustomerOrderArrivalService $orderArrivals): Response
    {
        $isExpected = in_array($goodsReceipt->status, [GoodsReceiptStatus::Draft, GoodsReceiptStatus::Submitted], true);

        $arrivals = match (true) {
            $isExpected => $orderArrivals->previewArrival($goodsReceipt->warehouse_id, $this->postingService->expectedIncrease($goodsReceipt)),
            $goodsReceipt->status === GoodsReceiptStatus::Received => $orderArrivals->arrivalsOf(StockReferenceType::GoodsReceipt, $goodsReceipt->id),
            default => collect(),
        };

        return Inertia::render('Tenant/GoodsReceipts/Show', [
            'receipt' => $this->resourceOf($goodsReceipt),
            'served_orders' => ServedOrdersResource::of($arrivals, $request),
            'is_served_orders_expected' => $isExpected,
        ]);
    }

    public function edit(GoodsReceipt $goodsReceipt): Response|RedirectResponse
    {
        if (! $goodsReceipt->status->isEditable()) {
            return redirect()
                ->route('tenant.goods-receipts.show', ['tenant' => tenant('code'), 'goodsReceipt' => $goodsReceipt->id])
                ->with('error', GoodsReceiptException::notEditable()->getMessage());
        }

        $resource = $this->resourceOf($goodsReceipt);

        return Inertia::render('Tenant/GoodsReceipts/Form', [
            'receipt' => $resource,
            'container' => $resource['container'],
            ...$this->formOptions(),
        ]);
    }

    public function update(SaveGoodsReceiptRequest $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        try {
            $this->receiptService->update($goodsReceipt, $request->validated());
        } catch (GoodsReceiptException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('tenant.goods-receipts.show', ['tenant' => tenant('code'), 'goodsReceipt' => $goodsReceipt->id])
            ->with('success', 'Penerimaan disimpan.');
    }

    public function submit(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        return $this->respondTo(
            fn () => $this->receiptService->submit($goodsReceipt, $request->user()),
            'Penerimaan diajukan. Menunggu persetujuan sebelum barangnya masuk stok.',
        );
    }

    public function cancel(CancelGoodsReceiptRequest $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        return $this->respondTo(
            fn () => $this->receiptService->cancel($goodsReceipt, $request->validated('reason')),
            'Penerimaan dibatalkan. Muatannya bisa diterima lagi.',
        );
    }

    public function approve(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        return $this->respondTo(
            fn () => $this->postingService->receive($goodsReceipt, $request->user()),
            'Penerimaan disetujui. Barang yang diterima sudah masuk stok.',
        );
    }

    public function reopen(GoodsReceipt $goodsReceipt): RedirectResponse
    {
        return $this->respondTo(
            fn () => $this->receiptService->reopen($goodsReceipt),
            'Penerimaan dikembalikan ke draft untuk diperbaiki.',
        );
    }

    public function reverse(CancelGoodsReceiptRequest $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        return $this->respondTo(
            fn () => $this->postingService->reverse($goodsReceipt, $request->user(), $request->validated('reason')),
            'Penerimaan dibatalkan. Barangnya sudah keluar dari stok lagi.',
        );
    }

    /**
     * Runs a step of the receipt and goes back to the screen with what happened.
     */
    private function respondTo(callable $step, string $successMessage): RedirectResponse
    {
        try {
            $step();
        } catch (GoodsReceiptException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', $successMessage);
    }

    /**
     * @return array<string, mixed>
     */
    private function resourceOf(GoodsReceipt $receipt): array
    {
        return GoodsReceiptResource::make($receipt->load([
            'warehouse',
            'container.shipment.carrier',
            'container.lines.purchaseItem.purchase.supplier',
            'container.lines.purchaseItem.product',
            'lines.shipmentLine.purchaseItem.purchase.supplier',
            'lines.shipmentLine.purchaseItem.product.productUnits',
        ]))->resolve();
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(): array
    {
        return [
            'warehouses' => $this->receiptService->receivingWarehouses()->map(fn (Warehouse $warehouse): array => ['id' => $warehouse->id, 'name' => $warehouse->name, 'is_default' => $warehouse->is_default])->values(),
            'store_url' => route('tenant.goods-receipts.store', ['tenant' => tenant('code')]),
            'index_url' => route('tenant.goods-receipts.index', ['tenant' => tenant('code')]),
            'today' => today()->toDateString(),
        ];
    }
}
