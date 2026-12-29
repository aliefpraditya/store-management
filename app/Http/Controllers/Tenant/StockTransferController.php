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
use App\Http\Requests\Tenant\PrepareStockTransferRequest;
use App\Http\Requests\Tenant\ReceiveStockTransferRequest;
use App\Http\Requests\Tenant\RejectStockTransferRequest;
use App\Http\Requests\Tenant\RequestStockTransferRequest;
use App\Http\Resources\ProductPickerResource;
use App\Http\Resources\StockTransferListResource;
use App\Http\Resources\StockTransferResource;
use App\Models\Category;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\Store;
use App\Services\ProductService;
use App\Services\StockTransferService;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Transfers of stock between stores, in one place with two tabs: what this store asked of others (*Permintaan Saya*) and
 * what others asked of it (*Permintaan Masuk*). The store that needs goods asks, the store that has them prepares and sends,
 * and the asking store receives. Asking, preparing, rejecting and receiving are for `stock_transfers.receive`; sending and
 * cancelling a sent transfer are for `stock_transfers.manage`. Both sides of one document are visible to the two stores it
 * involves and to nobody else.
 */
class StockTransferController extends Controller
{
    private const LIST_PER_PAGE = 25;

    private const TAB_MINE = 'mine';

    private const TAB_INCOMING = 'incoming';

    public function __construct(private readonly StockTransferService $transfers) {}

    public function index(DateRangeRequest $request): Response
    {
        $store = $this->openStore();
        $isIncomingTab = $request->string('tab')->toString() === self::TAB_INCOMING;
        $status = $request->string('status')->toString();
        $search = $request->string('search')->trim()->toString();

        $page = $isIncomingTab
            ? $this->transfers->paginateRequestedFrom($store, $status, $search, $request->fromDate(), $request->toDate(), self::LIST_PER_PAGE)
            : $this->transfers->paginateRequestedBy($store, $status, $search, $request->fromDate(), $request->toDate(), self::LIST_PER_PAGE);

        return Inertia::render('Tenant/StockTransfers/Index', [
            'tab' => $isIncomingTab ? self::TAB_INCOMING : self::TAB_MINE,
            'transfers' => $page->through(fn (StockTransfer $transfer): array => StockTransferListResource::make($transfer)->resolve()),
            'filters' => [
                'status' => $status,
                'search' => $search,
                'from' => $request->fromDate()?->toDateString(),
                'to' => $request->toDate()?->toDateString(),
            ],
            'statuses' => collect(StockTransferStatus::cases())->map(fn (StockTransferStatus $case): array => ['value' => $case->value, 'label' => $case->label()])->all(),
            'can_request' => EnsureUserCanAccessStore::grants($request, Permission::StockTransfersReceive),
            'waiting_counts' => $this->transfers->waitingCounts($store),
            'create_url' => route('tenant.stock-transfers.create', ['tenant' => $store->code]),
        ]);
    }

    public function create(): Response
    {
        $store = $this->openStore();

        return Inertia::render('Tenant/StockTransfers/Create', [
            'stores' => Store::query()->where('status', StoreStatus::Active->value)->whereKeyNot($store->id)->orderBy('name')->get(['id', 'name'])
                ->map(fn (Store $giver): array => [
                    'id' => $giver->id,
                    'name' => $giver->name,
                    'products_url' => route('tenant.stock-transfers.catalog', ['tenant' => $store->code, 'giver_store' => $giver->id]),
                ])->all(),
            'urls' => [
                'index' => route('tenant.stock-transfers.index', ['tenant' => $store->code, 'tab' => self::TAB_MINE]),
                'store' => route('tenant.stock-transfers.store', ['tenant' => $store->code]),
            ],
        ]);
    }

    public function store(RequestStockTransferRequest $request): RedirectResponse
    {
        try {
            $transfer = $this->transfers->request($request->user(), $this->openStore(), $request->validated());
        } catch (StockTransferException $exception) {
            return back()->withInput()->with('error', $exception->getMessage());
        }

        return redirect()->route('tenant.stock-transfers.show', ['tenant' => $this->openStore()->code, 'stock_transfer' => $transfer->id])->with('success', 'Permintaan dibuat. Cetak surat permintaan untuk toko yang dimintai.');
    }

    public function show(Request $request, StockTransfer $stockTransfer, ProductService $products): Response
    {
        $store = $this->openStore();

        abort_unless($stockTransfer->involves($store), 404);

        $stockTransfer->load(['items', 'fromStore', 'toStore', 'requestedBy', 'preparedBy', 'sentBy', 'receivedBy', 'cancelledBy', 'rejectedBy']);

        $isGiver = $stockTransfer->isSentBy($store);
        $isRequester = $stockTransfer->isReceivedBy($store);
        $mayHandle = EnsureUserCanAccessStore::grants($request, Permission::StockTransfersReceive);
        $maySend = EnsureUserCanAccessStore::grants($request, Permission::StockTransfersManage);
        $isFree = $stockTransfer->pending_action === null;
        $status = $stockTransfer->status;
        $isPrepared = $isFree && $status === StockTransferStatus::Prepared;

        $senderCosts = null;
        $senderCostError = null;

        if ($isRequester && $mayHandle && $status === StockTransferStatus::Sent && EnsureUserCanAccessStore::grants($request, Permission::ProductsCopyFromStore)) {
            try {
                $senderCosts = $this->transfers->senderCosts($stockTransfer);
            } catch (StockTransferException $exception) {
                $senderCostError = $exception->getMessage();
            }
        }

        return Inertia::render('Tenant/StockTransfers/Show', [
            'transfer' => [
                'sender_costs' => $senderCosts,
                'sender_cost_error' => $senderCostError,
                ...StockTransferResource::make($stockTransfer)->resolve(),
                'can_prepare' => $isGiver && $mayHandle && $isFree && $status === StockTransferStatus::Requested,
                'can_edit_preparation' => $isGiver && $mayHandle && $isPrepared,
                'can_send' => $isGiver && $maySend && $isPrepared,
                'can_reject' => $isGiver && $mayHandle && $isFree && $status->canBeRejected(),
                'can_withdraw' => $isRequester && $mayHandle && $isFree && $status === StockTransferStatus::Requested,
                'can_receive' => $isRequester && $mayHandle && $isFree && $status === StockTransferStatus::Sent,
                'can_cancel' => $isGiver && $maySend && $isFree && $status === StockTransferStatus::Sent,
                'can_resume' => $this->canResume($stockTransfer->pending_action, $isGiver && $maySend, $isRequester && $mayHandle),
                'suggested_product_ids' => $isRequester && $status === StockTransferStatus::Sent ? $this->transfers->suggestedReceivingProducts($stockTransfer) : [],
                'chosen_products' => $this->chosenProducts($stockTransfer, $products, $isGiver, $isRequester),
                'new_product' => $isRequester && $status === StockTransferStatus::Sent && $mayHandle && EnsureUserCanAccessStore::grants($request, Permission::ProductsManage)
                    ? [
                        'url' => route('tenant.stock-transfers.new-product', ['tenant' => $store->code]),
                        'suggested_sku' => $products->suggestSku($store->receipt_prefix),
                        'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
                    ]
                    : null,
                'has_delivery_sheet' => $stockTransfer->sent_at !== null,
                'urls' => [
                    'index' => route('tenant.stock-transfers.index', ['tenant' => $store->code, 'tab' => $isGiver ? self::TAB_INCOMING : self::TAB_MINE]),
                    'prepare' => $this->transferUrl('prepare', $stockTransfer),
                    'preparation' => $this->transferUrl('preparation', $stockTransfer),
                    'send' => $this->transferUrl('send', $stockTransfer),
                    'reject' => $this->transferUrl('reject', $stockTransfer),
                    'withdraw' => $this->transferUrl('withdraw', $stockTransfer),
                    'receive' => $this->transferUrl('receive', $stockTransfer),
                    'cancel' => $this->transferUrl('cancel', $stockTransfer),
                    'resume' => $this->transferUrl('resume', $stockTransfer),
                    'request_sheet' => route('tenant.stock-transfers.sheet', ['tenant' => $store->code, 'stock_transfer' => $stockTransfer->id, 'kind' => 'request']),
                    'delivery_sheet' => route('tenant.stock-transfers.sheet', ['tenant' => $store->code, 'stock_transfer' => $stockTransfer->id, 'kind' => 'delivery']),
                    'products' => route('tenant.products.search', ['tenant' => $store->code]),
                ],
            ],
        ]);
    }

    /**
     * The paper of a transfer: the request (what the requester asked for) or, once goods have left, the delivery note. Both
     * are printed on the continuous form the store's delivery notes use, through the same printer.
     */
    public function sheet(StockTransfer $stockTransfer, string $kind): Response
    {
        abort_unless($stockTransfer->involves($this->openStore()), 404);
        abort_if($kind === 'delivery' && $stockTransfer->sent_at === null, 404);

        return Inertia::render('Tenant/Print/StockTransfer', [
            'kind' => $kind,
            'transfer' => StockTransferResource::make($stockTransfer->load(['items', 'fromStore', 'toStore']))->resolve(),
        ]);
    }

    public function prepare(Request $request, StockTransfer $stockTransfer): RedirectResponse
    {
        return $this->redirectWithOutcome(function () use ($request, $stockTransfer): string {
            $this->transfers->prepare($request->user(), $this->openStore(), $stockTransfer);

            return 'Permintaan dikonfirmasi. Periksa barangnya, lalu kirim.';
        });
    }

    public function savePreparation(PrepareStockTransferRequest $request, StockTransfer $stockTransfer): RedirectResponse
    {
        return $this->redirectWithOutcome(function () use ($request, $stockTransfer): string {
            $this->transfers->savePreparation($this->openStore(), $stockTransfer, $request->validated('lines'), $request->validated('added_lines') ?? []);

            return 'Persiapan disimpan.';
        });
    }

    public function send(PrepareStockTransferRequest $request, StockTransfer $stockTransfer): RedirectResponse
    {
        return $this->redirectWithOutcome(function () use ($request, $stockTransfer): string {
            $this->transfers->send($request->user(), $this->openStore(), $stockTransfer, $request->validated('lines'), $request->validated('added_lines') ?? []);

            return 'Barang dikirim. Stok toko ini sudah berkurang. Cetak surat jalannya.';
        });
    }

    public function reject(RejectStockTransferRequest $request, StockTransfer $stockTransfer): RedirectResponse
    {
        return $this->redirectWithOutcome(function () use ($request, $stockTransfer): string {
            $this->transfers->reject($request->user(), $this->openStore(), $stockTransfer, $request->validated('reason'));

            return 'Permintaan ditolak.';
        });
    }

    public function withdraw(CancelStockTransferRequest $request, StockTransfer $stockTransfer): RedirectResponse
    {
        return $this->redirectWithOutcome(function () use ($request, $stockTransfer): string {
            $this->transfers->cancelRequest($request->user(), $this->openStore(), $stockTransfer, $request->validated('reason'));

            return 'Permintaan dibatalkan.';
        });
    }

    public function receive(ReceiveStockTransferRequest $request, StockTransfer $stockTransfer): RedirectResponse
    {
        return $this->redirectWithOutcome(function () use ($request, $stockTransfer): string {
            $this->transfers->receive($request->user(), $this->openStore(), $stockTransfer, $request->validated('lines'), EnsureUserCanAccessStore::grants($request, Permission::ProductsCopyFromStore));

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
     * Whether the user may finish the step that stopped: receiving belongs to the requester, sending and cancelling to the giver.
     */
    private function canResume(?StockTransferStep $pendingStep, bool $maySendAsGiver, bool $mayReceiveAsRequester): bool
    {
        return match ($pendingStep) {
            null => false,
            StockTransferStep::Receive => $mayReceiveAsRequester,
            default => $maySendAsGiver,
        };
    }

    /**
     * The products of the open store that a form on the page starts from, as a picker shows them: the giver's own products
     * on the lines it prepares (the ones the requester picked, and the substitutes it saved), or the requester's own products
     * the receiving form starts from (suggested by name or barcode, or already paired). Empty when no form is open.
     *
     * @return array<int, array<string, mixed>> by product id
     */
    private function chosenProducts(StockTransfer $transfer, ProductService $products, bool $isGiver, bool $isRequester): array
    {
        $productIds = match (true) {
            $isGiver && $transfer->status === StockTransferStatus::Prepared => $transfer->items->pluck('from_product_id'),
            $isRequester && $transfer->status === StockTransferStatus::Sent => $transfer->items->pluck('to_product_id')->merge($this->transfers->suggestedReceivingProducts($transfer)),
            default => collect(),
        };

        return $products->pickerProducts($productIds->filter()->values()->all())
            ->mapWithKeys(fn (Product $product): array => [$product->id => ProductPickerResource::make($product, isWithStock: true, isWithCost: true)->resolve()])
            ->all();
    }

    private function transferUrl(string $action, StockTransfer $transfer): string
    {
        return route("tenant.stock-transfers.{$action}", ['tenant' => $this->openStore()->code, 'stock_transfer' => $transfer->id]);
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
