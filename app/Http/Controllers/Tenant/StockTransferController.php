<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\Permission;
use App\Enums\StockTransferStatus;
use App\Enums\StockTransferStep;
use App\Enums\StoreStatus;
use App\Exceptions\StockTransferException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Http\Requests\Tenant\CancelStockTransferRequest;
use App\Http\Requests\Tenant\DateRangeRequest;
use App\Http\Requests\Tenant\ReceiveStockTransferRequest;
use App\Http\Requests\Tenant\SendStockTransferRequest;
use App\Http\Resources\StockTransferListResource;
use App\Http\Resources\StockTransferResource;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Services\StockTransferService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Transfers of stock to and from other stores, in one place with two tabs: what this store sent (*Keluar*) and what was sent
 * to it (*Masuk*). Sending is for whoever holds `stock_transfers.manage`, receiving for `stock_transfers.receive`; both
 * sides of one document are visible to the two stores it involves and to nobody else.
 */
class StockTransferController extends Controller
{
    private const LIST_PER_PAGE = 25;

    public function __construct(private readonly StockTransferService $transfers) {}

    public function index(DateRangeRequest $request): Response
    {
        $store = $this->openStore();
        $canSend = EnsureUserCanAccessStore::grants($request, Permission::StockTransfersManage);
        $canReceive = EnsureUserCanAccessStore::grants($request, Permission::StockTransfersReceive);
        $isIncomingTab = $this->isIncomingTab($request->string('tab')->toString(), $canSend, $canReceive);
        $status = $request->string('status')->toString();
        $search = $request->string('search')->trim()->toString();

        $page = $isIncomingTab
            ? $this->transfers->paginateIncoming($store, $status, $search, $request->fromDate(), $request->toDate(), self::LIST_PER_PAGE)
            : $this->transfers->paginateOutgoing($store, $status, $search, $request->fromDate(), $request->toDate(), self::LIST_PER_PAGE);

        return Inertia::render('Tenant/StockTransfers/Index', [
            'tab' => $isIncomingTab ? 'in' : 'out',
            'transfers' => $page->through(fn (StockTransfer $transfer): array => StockTransferListResource::make($transfer->loadMissing(['fromStore', 'toStore']))->resolve()),
            'filters' => [
                'status' => $status,
                'search' => $search,
                'from' => $request->fromDate()?->toDateString(),
                'to' => $request->toDate()?->toDateString(),
            ],
            'statuses' => collect(StockTransferStatus::cases())->map(fn (StockTransferStatus $case): array => ['value' => $case->value, 'label' => $case->label()])->all(),
            'can_send' => $canSend,
            'can_receive' => $canReceive,
            'waiting_count' => $this->transfers->waitingCount($store),
            'create_url' => route('tenant.stock-transfers.create', ['tenant' => $store->code]),
        ]);
    }

    public function create(): Response
    {
        $store = $this->openStore();

        return Inertia::render('Tenant/StockTransfers/Create', [
            'stores' => Store::query()->where('status', StoreStatus::Active->value)->whereKeyNot($store->id)->orderBy('name')->get(['id', 'name']),
            'urls' => [
                'index' => route('tenant.stock-transfers.index', ['tenant' => $store->code, 'tab' => 'out']),
                'store' => route('tenant.stock-transfers.store', ['tenant' => $store->code]),
                'products' => route('tenant.products.search', ['tenant' => $store->code]),
            ],
        ]);
    }

    public function store(SendStockTransferRequest $request): RedirectResponse
    {
        try {
            $transfer = $this->transfers->send($request->user(), $this->openStore(), $request->validated());
        } catch (StockTransferException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()->route('tenant.stock-transfers.show', ['tenant' => $this->openStore()->code, 'stock_transfer' => $transfer->id])->with('success', 'Transfer dikirim. Stok toko ini sudah berkurang.');
    }

    public function show(Request $request, StockTransfer $stockTransfer): Response
    {
        $store = $this->openStore();

        abort_unless($stockTransfer->involves($store), 404);
        abort_if($stockTransfer->isReceivedBy($store) && ! $stockTransfer->isSentBy($store) && $stockTransfer->status === StockTransferStatus::Draft, 404);

        $isSender = $stockTransfer->isSentBy($store);
        $isReceiver = $stockTransfer->isReceivedBy($store);
        $canSend = EnsureUserCanAccessStore::grants($request, Permission::StockTransfersManage);
        $canReceive = EnsureUserCanAccessStore::grants($request, Permission::StockTransfersReceive);
        $isSentAndFree = $stockTransfer->status === StockTransferStatus::Sent && $stockTransfer->pending_action === null;
        $pendingStep = $stockTransfer->pending_action;

        return Inertia::render('Tenant/StockTransfers/Show', [
            'transfer' => [
                ...StockTransferResource::make($stockTransfer->load(['items', 'fromStore', 'toStore']))->resolve(),
                'can_receive' => $isReceiver && $canReceive && $isSentAndFree,
                'can_cancel' => $isSender && $canSend && $isSentAndFree,
                'can_resume' => $pendingStep !== null && match ($pendingStep) {
                    StockTransferStep::Receive => $isReceiver && $canReceive,
                    default => $isSender && $canSend,
                },
                'urls' => [
                    'index' => route('tenant.stock-transfers.index', ['tenant' => $store->code, 'tab' => $isSender ? 'out' : 'in']),
                    'receive' => route('tenant.stock-transfers.receive', ['tenant' => $store->code, 'stock_transfer' => $stockTransfer->id]),
                    'cancel' => route('tenant.stock-transfers.cancel', ['tenant' => $store->code, 'stock_transfer' => $stockTransfer->id]),
                    'resume' => route('tenant.stock-transfers.resume', ['tenant' => $store->code, 'stock_transfer' => $stockTransfer->id]),
                    'products' => route('tenant.products.search', ['tenant' => $store->code]),
                ],
            ],
        ]);
    }

    public function receive(ReceiveStockTransferRequest $request, StockTransfer $stockTransfer): RedirectResponse
    {
        return $this->redirectWithOutcome(function () use ($request, $stockTransfer): string {
            $this->transfers->receive($request->user(), $this->openStore(), $stockTransfer, $request->validated('lines'));

            return 'Transfer diterima. Stok sudah masuk.';
        });
    }

    public function cancel(CancelStockTransferRequest $request, StockTransfer $stockTransfer): RedirectResponse
    {
        return $this->redirectWithOutcome(function () use ($request, $stockTransfer): string {
            $this->transfers->cancel($request->user(), $this->openStore(), $stockTransfer, $request->validated('reason'));

            return 'Transfer dibatalkan. Barang sudah kembali ke stok toko ini.';
        });
    }

    public function resume(Request $request, StockTransfer $stockTransfer): RedirectResponse
    {
        return $this->redirectWithOutcome(function () use ($request, $stockTransfer): string {
            $this->transfers->resume($request->user(), $this->openStore(), $stockTransfer);

            return 'Transfer dilanjutkan sampai selesai.';
        });
    }

    /**
     * The tab to show: the one asked for when the user may use it, otherwise the other one.
     */
    private function isIncomingTab(string $requestedTab, bool $canSend, bool $canReceive): bool
    {
        if (! $canReceive) {
            return false;
        }

        return $requestedTab === 'in' || ! $canSend;
    }

    /**
     * @param  Closure(): string  $action  returns the success message
     */
    private function redirectWithOutcome(Closure $action): RedirectResponse
    {
        try {
            return back()->with('success', $action());
        } catch (StockTransferException $exception) {
            return back()->with('error', $exception->getMessage());
        }
    }

    private function openStore(): Store
    {
        /** @var Store $store */
        $store = tenant();

        return $store;
    }
}
