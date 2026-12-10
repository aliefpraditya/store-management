<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\CashShiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\SaleFulfillment;
use App\Enums\SaleReturnStatus;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Http\Resources\CashShiftResource;
use App\Models\CashShift;
use App\Models\Register;
use App\Models\SaleReturn;
use App\Models\Store;
use App\Services\CashierCatalogService;
use App\Services\CodSaleService;
use App\Services\CodSettlementService;
use App\Services\CustomerOrderService;
use App\Services\SaleHistoryService;
use App\Services\ShiftService;
use App\Services\StoreSettingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The cashier screen: before a shift is open it offers to open one, afterwards it is the till.
 */
class CashierController extends Controller
{
    /** How long a receipt counts as "just made" for the notice on a reloaded till. */
    private const RECENT_SALE_MINUTES = 5;

    public function __construct(
        private readonly ShiftService $shiftService,
        private readonly CustomerOrderService $customerOrders,
        private readonly CashierCatalogService $catalog,
        private readonly StoreSettingService $settings,
        private readonly CodSaleService $codSales,
        private readonly CodSettlementService $codSettlements,
        private readonly SaleHistoryService $saleHistory,
    ) {}

    /**
     * What waits on COD sales, for the badge of the COD button: sales whose goods are not delivered yet, and delivered
     * ones whose money is not received (or approved) yet. The money count is only for those who may receive or approve it,
     * since they are the ones who can act on it.
     *
     * @return array{undelivered: int, unreceived: int}
     */
    private function codCounts(Request $request): array
    {
        $mayHandleMoney = EnsureUserCanAccessStore::grants($request, Permission::CodReceive) || EnsureUserCanAccessStore::grants($request, Permission::CodApprove);

        return [
            'undelivered' => $this->codSales->undeliveredCount(),
            'unreceived' => $mayHandleMoney ? $this->codSettlements->settlementQueueCount() : 0,
        ];
    }

    /**
     * The receipt of the running shift made in the last few minutes, so a screen that was reloaded can tell the cashier it
     * went through: the "receipt done" dialog is a one-time flash and is lost when the answer never reaches the screen.
     *
     * @return array{number: string, total: string, sold_at: string}|null
     */
    private function recentSale(CashShift $shift): ?array
    {
        $sale = $this->saleHistory->latestSince($shift, CarbonImmutable::now()->subMinutes(self::RECENT_SALE_MINUTES));

        return $sale === null ? null : ['number' => $sale->number, 'total' => (string) $sale->total, 'sold_at' => $sale->sold_at->toIso8601String()];
    }

    public function index(Request $request): Response
    {
        /** @var Store $store */
        $store = tenant();
        $storeCode = $store->code;
        $shift = $this->shiftService->openShiftOfRequester($request);

        return Inertia::render('Tenant/Cashier/Index', [
            'shift' => fn () => $shift === null ? null : CashShiftResource::make($shift)->resolve(),
            'summary' => fn () => $shift === null || $shift->status === CashShiftStatus::PendingReview ? null : $this->shiftService->summarizeForCashier($shift),
            'registers' => fn () => $shift === null ? $this->registersToOpen() : [],
            'payment_methods' => fn () => PaymentMethod::saleOptions(),
            'fulfillment_options' => fn () => SaleFulfillment::options(),
            'last_sale' => fn () => $request->session()->pull('last_sale'),
            'last_order' => fn () => $request->session()->pull('last_order'),
            'recent_sale' => fn () => $shift === null ? null : $this->recentSale($shift),
            'quick_access' => fn () => $shift === null ? ['is_pinned' => false, 'items' => []] : $this->catalog->quickAccess($shift->register->warehouse_id),
            'is_receipt_printed_automatically' => fn () => $this->settings->isReceiptPrintedAutomatically(),
            'order_counts' => fn () => $this->customerOrders->badgeCounts(),
            'pending_return_count' => fn () => $shift === null ? 0 : SaleReturn::query()->where('cash_shift_id', $shift->id)->where('status', SaleReturnStatus::Pending)->count(),
            'cod_counts' => fn () => $this->codCounts($request),
            'pending_delivery_count' => fn () => $shift === null ? 0 : $this->saleHistory->pendingDeliveryCount($shift),
            'closed_shift' => fn () => $request->session()->pull('closed_shift'),
            'can_leave_to_dashboard' => fn () => EnsureUserCanAccessStore::grants($request, Permission::DashboardView),
            'urls' => fn () => $this->urlsOf($storeCode, $shift),
        ]);
    }

    /**
     * The addresses the till posts to or opens.
     *
     * @return array<string, string|null>
     */
    private function urlsOf(string $storeCode, ?CashShift $shift): array
    {
        $tenant = ['tenant' => $storeCode];

        return [
            'open_shift' => route('tenant.cashier.shifts.store', $tenant),
            'shift_report' => $shift === null ? null : route('tenant.cashier.shifts.report', [...$tenant, 'shift' => $shift->id]),
            'products' => route('tenant.cashier.products', $tenant),
            'tinting_templates' => route('tenant.cashier.tinting-templates.index', $tenant),
            'sales' => route('tenant.cashier.sales.store', $tenant),
            'dashboard' => route('tenant.dashboard', $tenant),
            'sales_history' => route('tenant.sales.index', $tenant),
            'receipts' => route('tenant.cashier.receipts', $tenant),
            'return_lookup' => route('tenant.cashier.returns.lookup', $tenant),
            'cod' => route('tenant.cashier.cod.index', $tenant),
            'cod_settlements' => route('tenant.cashier.cod.settlements', $tenant),
            'orders' => route('tenant.cashier.orders.index', $tenant),
            'expenses' => route('tenant.cashier.expenses.index', $tenant),
            'expenses_store' => route('tenant.cashier.expenses.store', $tenant),
        ];
    }

    /**
     * A register is busy while a shift on it is open or counted and waiting for review: `busy_with` is that cashier and
     * `busy_note` says which of the two it is.
     *
     * @return list<array{id: int, code: string, name: string, carried_over_cash: string|null, busy_with: string|null, busy_note: string|null}>
     */
    private function registersToOpen(): array
    {
        $heldShifts = CashShift::query()->whereIn('status', [CashShiftStatus::Open, CashShiftStatus::PendingReview])->get()->keyBy('register_id');

        return Register::query()->where('is_active', true)->orderBy('code')->get()
            ->map(function (Register $register) use ($heldShifts): array {
                $heldShift = $heldShifts->get($register->id);

                return [
                    'id' => $register->id,
                    'code' => $register->code,
                    'name' => $register->name,
                    'carried_over_cash' => $this->shiftService->carriedOverCash($register),
                    'busy_with' => $heldShift?->cashier_name,
                    'busy_note' => match ($heldShift?->status) {
                        CashShiftStatus::Open => "dipakai {$heldShift->cashier_name}",
                        CashShiftStatus::PendingReview => "menunggu review, shift {$heldShift->cashier_name}",
                        default => null,
                    },
                ];
            })->all();
    }
}
