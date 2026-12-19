<?php

namespace App\Http\Controllers\Tenant;

use App\Enums\OrderStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Http\Requests\Tenant\DateRangeRequest;
use App\Http\Resources\CustomerOrderHistoryRowResource;
use App\Http\Resources\CustomerOrderResource;
use App\Models\CustomerOrder;
use App\Models\Sale;
use App\Services\CustomerOrderHistoryService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The order history (Riwayat Inden) of the whole store, for admins. A cashier works the open orders in the dialog on the
 * cashier screen instead.
 */
class CustomerOrderHistoryController extends Controller
{
    private const PER_PAGE = 25;

    public function __construct(private readonly CustomerOrderHistoryService $history) {}

    public function index(DateRangeRequest $request): Response
    {
        $filters = [
            'status' => $request->string('status')->toString() ?: null,
            'search' => $request->string('search')->trim()->toString() ?: null,
            'from' => $request->fromDate()?->toDateString(),
            'to' => $request->toDate()?->toDateString(),
        ];

        return Inertia::render('Tenant/Orders/Index', [
            'orders' => $this->history->paginate($filters, self::PER_PAGE)
                ->through(fn (CustomerOrder $order): array => CustomerOrderHistoryRowResource::make($order)->resolve()),
            'filters' => $filters,
            'statuses' => collect(OrderStatus::cases())->map(fn (OrderStatus $status): array => ['value' => $status->value, 'label' => $status->label()])->all(),
        ]);
    }

    public function show(Request $request, CustomerOrder $order): Response
    {
        $order->load(['items', 'payments', 'originSale', 'sales']);
        $mayOpenSales = EnsureUserCanAccessStore::grants($request, Permission::SalesView);

        return Inertia::render('Tenant/Orders/Show', [
            'order' => [
                ...CustomerOrderResource::make($order)->resolve(),
                'expected_date' => $order->expected_date?->toDateString(),
                'ready_at' => $order->ready_at?->toIso8601String(),
                'cancel_reason' => $order->cancel_reason,
                'cancelled_at' => $order->cancelled_at?->toIso8601String(),
                'deposit_payments' => CustomerOrderResource::depositPaymentsOf($order),
                'origin_sale' => CustomerOrderHistoryRowResource::saleLink($order->originSale, $mayOpenSales),
                'collected_sales' => $order->sales->map(fn (Sale $sale): ?array => CustomerOrderHistoryRowResource::saleLink($sale, $mayOpenSales))->all(),
            ],
            'urls' => ['index' => route('tenant.orders.index', ['tenant' => tenant('code')])],
        ]);
    }
}
