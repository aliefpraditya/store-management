<?php

namespace App\Services;

use App\Enums\CashShiftStatus;
use App\Enums\OrderPaymentKind;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Exceptions\CustomerOrderException;
use App\Exceptions\SaleException;
use App\Models\CashShift;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Models\DailyClosing;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Goods the customer ordered that the store does not have yet (a PO). The order records what was agreed, at the price
 * agreed, and any deposit (DP) taken; it moves no stock and is no sale. As the goods come in (a goods receipt, an opname)
 * {@see CustomerOrderArrivalService} sets them aside from what other sales may take, line by line, and the order is ready
 * once every line is. The customer may collect what is set aside at any time, all of it or only some lines or quantities:
 * every pickup is its own receipt made by {@see SaleService}, which pays what the deposit left does not cover, and the
 * order is completed when every line has been taken. Cancelling gives back the deposit no pickup used and frees what was
 * set aside.
 *
 * The `client_uuid` makes a double submit return the first order instead of creating two.
 *
 * @phpstan-import-type CartLine from CartPricer
 *
 * @phpstan-type DepositInput array{method: string, amount: numeric-string|float|int, reference?: string|null}
 * @phpstan-type OrderData array{client_uuid: string, customer_name: string, customer_phone: string, customer_address?: string|null, source_note?: string|null, expected_date?: string|null, items: list<CartLine>, deposits?: list<DepositInput>, origin_sale_id?: int|null}
 */
class CustomerOrderService
{
    private const ORDER_TYPE = 'PO';

    public function __construct(
        private readonly CartPricer $cartPricer,
        private readonly DocumentNumberGenerator $documentNumbers,
        private readonly ShiftService $shifts,
        private readonly CustomerOrderArrivalService $arrivals,
    ) {}

    /**
     * @param  OrderData  $orderInput
     *
     * @throws CustomerOrderException
     * @throws SaleException
     */
    public function create(CashShift $shift, User $cashier, array $orderInput): CustomerOrder
    {
        return DB::transaction(function () use ($shift, $cashier, $orderInput): CustomerOrder {
            $shift = CashShift::query()->with('register')->lockForUpdate()->findOrFail($shift->id);

            $alreadyRecordedOrder = CustomerOrder::query()->where('client_uuid', $orderInput['client_uuid'])->first();

            if ($alreadyRecordedOrder !== null) {
                return $this->orderOfResubmit($alreadyRecordedOrder, $cashier);
            }

            if ($shift->status !== CashShiftStatus::Open) {
                throw CustomerOrderException::shiftNotOpen();
            }

            $lines = $this->cartPricer->price($orderInput['items']);
            $total = $this->cartPricer->totalOf($lines);
            $deposits = $orderInput['deposits'] ?? [];
            $depositTotal = array_reduce($deposits, fn (BigDecimal $sum, array $deposit): BigDecimal => $sum->plus((string) $deposit['amount']), BigDecimal::zero());

            if ($depositTotal->isGreaterThan($total)) {
                throw CustomerOrderException::depositMoreThanTotal();
            }

            $order = $this->recordOrder($shift, $cashier, $orderInput, $total);
            $this->recordLines($order, $lines);

            foreach ($deposits as $deposit) {
                $order->payments()->create([
                    'cash_shift_id' => $shift->id,
                    'kind' => OrderPaymentKind::Deposit,
                    'method' => PaymentMethod::from($deposit['method']),
                    'amount' => (string) BigDecimal::of((string) $deposit['amount'])->toScale(2),
                    'reference' => filled($deposit['reference'] ?? null) ? trim($deposit['reference']) : null,
                    'paid_at' => now(),
                ]);
            }

            return $order->load(['items', 'payments']);
        });
    }

    /**
     * The open orders for the till's list: ready ones first (they wait for the customer), then the rest; inside each group
     * the nearest expected date first, orders without a date last. `$search` looks through all open orders by number,
     * customer name or phone, so an order is found even when it is not among the first `$limit`. Only the orders of the
     * page are loaded with their lines (and what came in for them) and payments. `total` is how many orders match; `counts`
     * are the numbers of the till's badge, the same whatever was searched for.
     *
     * @return array{orders: Collection<int, CustomerOrder>, total: int, counts: array{open: int, ready: int}}
     */
    public function openOrdersFor(?string $search, int $limit): array
    {
        $matchingOrders = CustomerOrder::query()
            ->whereIn('status', OrderStatus::unfinished())
            ->when(filled($search), fn (Builder $orders) => $orders->where(fn (Builder $match) => $match
                ->where('number', 'like', LikePattern::contains($search))
                ->orWhere('customer_name', 'like', LikePattern::contains($search))
                ->orWhere('customer_phone', 'like', LikePattern::contains($search))
                ->orWhereRelation('originSale', 'number', 'like', LikePattern::contains($search))))
            ->orderByRaw("status = 'ready' desc")
            ->orderByRaw('exists (select 1 from customer_order_items where customer_order_items.customer_order_id = customer_orders.id and customer_order_items.ready_quantity > 0) desc')
            ->orderByRaw('expected_date is null')
            ->orderBy('expected_date')
            ->orderByDesc('id')
            ->get(['id', 'status']);

        $pageIds = $matchingOrders->take($limit)->pluck('id')->all();

        $pageOrders = CustomerOrder::query()
            ->with(['items.product', 'items.arrivals', 'payments', 'originSale.items', 'originSale.payments'])
            ->findMany($pageIds)
            ->sortBy(fn (CustomerOrder $order): int => array_search($order->id, $pageIds, true))
            ->values();

        return [
            'orders' => $pageOrders,
            'total' => $matchingOrders->count(),
            'counts' => $this->badgeCounts(),
        ];
    }

    /**
     * How many orders are open and how many of them have goods waiting to be collected (all of them or only a part): the
     * numbers the till's badge shows. The list of orders gives the same numbers ({@see self::openOrdersFor()}), so the
     * badge never counts an order the list does not have.
     *
     * @return array{open: int, ready: int}
     */
    public function badgeCounts(): array
    {
        $openOrders = CustomerOrder::query()->whereIn('status', OrderStatus::unfinished());

        return [
            'open' => (clone $openOrders)->count(),
            'ready' => (clone $openOrders)->whereHas('items', fn (Builder $items) => $items->where('ready_quantity', '>', 0))->count(),
        ];
    }

    /**
     * Locks an order that has goods set aside and returns it with its lines and deposits. Called inside the transaction of
     * the receipt that collects them.
     *
     * @throws CustomerOrderException
     */
    public function claimForCollection(int $orderId): CustomerOrder
    {
        $lockedOrder = CustomerOrder::query()->with(['items', 'payments'])->lockForUpdate()->findOrFail($orderId);

        if (! $lockedOrder->status->isUnfinished()) {
            throw CustomerOrderException::notReadyToCollect($lockedOrder->status->label());
        }

        if ($lockedOrder->items->every(fn (CustomerOrderItem $item): bool => ! BigDecimal::of((string) $item->ready_quantity)->isPositive())) {
            throw CustomerOrderException::nothingReadyYet();
        }

        return $lockedOrder;
    }

    /**
     * What this pickup takes, by line id: the lines and quantities the cashier chose, or, when none were chosen, everything
     * that is set aside. A line cannot give more than is set aside for it.
     *
     * @param  list<array{item_id: int|string, quantity: numeric-string|float|int}>|null  $chosen
     * @return array<int, numeric-string> quantity in the line's unit by line id
     *
     * @throws CustomerOrderException
     */
    public function pickupOf(CustomerOrder $order, ?array $chosen): array
    {
        $readyItems = $order->items->filter(fn (CustomerOrderItem $item): bool => BigDecimal::of((string) $item->ready_quantity)->isPositive());

        if (blank($chosen)) {
            return $readyItems->mapWithKeys(fn (CustomerOrderItem $item): array => [$item->id => (string) $item->ready_quantity])->all();
        }

        $pickup = [];

        foreach ($chosen as $choice) {
            $item = $order->items->firstWhere('id', (int) $choice['item_id']) ?? throw CustomerOrderException::pickupLineUnknown();
            $quantity = BigDecimal::of((string) $choice['quantity'])->plus((string) ($pickup[$item->id] ?? '0'));

            if ($quantity->isGreaterThan((string) $item->ready_quantity)) {
                throw CustomerOrderException::pickupMoreThanReady($item->product_name, SaleException::quantityText(BigDecimal::of((string) $item->ready_quantity), $item->unit_name));
            }

            $pickup[$item->id] = (string) $quantity;
        }

        return $pickup;
    }

    /**
     * The lines of a pickup as the cart of the receipt that hands them over, at the price agreed when the order was made.
     *
     * @param  array<int, numeric-string>  $pickup  see {@see self::pickupOf()}
     * @return list<CartLine>
     */
    public function collectionLines(CustomerOrder $order, array $pickup): array
    {
        return $order->items
            ->filter(fn (CustomerOrderItem $item): bool => isset($pickup[$item->id]))
            ->map(fn (CustomerOrderItem $item): array => ['product_unit_id' => $item->product_unit_id, 'quantity' => $pickup[$item->id], 'unit_price' => (string) $item->unit_price])
            ->values()
            ->all();
    }

    /**
     * How much of the deposit a pickup worth `$pickupTotal` uses: the deposit is spent in order, pickup by pickup, so a
     * customer who paid in full is asked for nothing more and one who paid part pays only what the deposit does not cover.
     */
    public function depositUsedBy(CustomerOrder $order, BigDecimal $pickupTotal): BigDecimal
    {
        return BigDecimal::min($order->depositLeft(), $pickupTotal);
    }

    /**
     * Notes what a receipt handed over: the lines leave the set-aside goods, the deposit used is spent, and the order is
     * completed when nothing is left to take, ready when what is left is all set aside.
     *
     * @param  array<int, numeric-string>  $pickup  see {@see self::pickupOf()}
     */
    public function recordPickup(CustomerOrder $order, array $pickup, BigDecimal $depositUsed): void
    {
        foreach ($order->items->filter(fn (CustomerOrderItem $item): bool => isset($pickup[$item->id])) as $item) {
            $taken = BigDecimal::of($pickup[$item->id]);
            $isTakingAllReady = $taken->isEqualTo((string) $item->ready_quantity);
            $takenBase = $isTakingAllReady
                ? BigDecimal::of((string) $item->ready_base_quantity)
                : $taken->multipliedBy((string) $item->conversion_snapshot)->toScale(3, RoundingMode::Down);

            $item->forceFill([
                'ready_quantity' => (string) BigDecimal::of((string) $item->ready_quantity)->minus($taken),
                'ready_base_quantity' => (string) BigDecimal::of((string) $item->ready_base_quantity)->minus($takenBase),
                'collected_quantity' => (string) BigDecimal::of((string) $item->collected_quantity)->plus($taken),
                'collected_base_quantity' => (string) BigDecimal::of((string) $item->collected_base_quantity)->plus($takenBase),
            ])->save();
        }

        $order->forceFill([
            'deposit_used' => (string) BigDecimal::of((string) $order->deposit_used)->plus($depositUsed)->toScale(2),
            'status' => $this->statusAfterPickup($order),
        ])->save();
    }

    private function statusAfterPickup(CustomerOrder $order): OrderStatus
    {
        return match (true) {
            $order->items->every(fn (CustomerOrderItem $item): bool => ! $item->untakenQuantity()->isPositive()) => OrderStatus::Completed,
            $order->items->every(fn (CustomerOrderItem $item): bool => $item->isFullyReady()) => OrderStatus::Ready,
            default => OrderStatus::Ordered,
        };
    }

    /**
     * Corrects where to deliver, the expected date and the note of an order that is not finished. A field left empty is
     * cleared. Only changes are audited, so the order's history shows who changed what.
     *
     * @param  array{customer_address?: string|null, expected_date?: string|null, source_note?: string|null}  $changes
     *
     * @throws CustomerOrderException
     */
    public function update(CustomerOrder $order, array $changes): CustomerOrder
    {
        return DB::transaction(function () use ($order, $changes): CustomerOrder {
            $lockedOrder = CustomerOrder::query()->lockForUpdate()->findOrFail($order->id);

            if (! $lockedOrder->status->isUnfinished()) {
                throw CustomerOrderException::alreadyFinished($lockedOrder->status->label());
            }

            $lockedOrder->forceFill([
                'customer_address' => filled($changes['customer_address'] ?? null) ? trim($changes['customer_address']) : null,
                'expected_date' => $changes['expected_date'] ?? null,
                'source_note' => filled($changes['source_note'] ?? null) ? trim($changes['source_note']) : null,
            ])->save();

            return $lockedOrder;
        });
    }

    /**
     * Cancels an order that is not finished and gives the deposit back. A cash deposit comes out of the drawer of the
     * canceller's running shift (so it lowers the cash that should be there); a deposit by transfer, QRIS or EDC goes back
     * to the account given. What was set aside for the order is freed, and goes to the next order that waits for it.
     *
     * The order is locked before the shift, while the receipt that collects an order locks the shift first; when the
     * canceller is the cashier collecting the same order the two can deadlock, and the loser is simply run again.
     *
     * @throws CustomerOrderException
     */
    public function cancel(CustomerOrder $order, User $canceller, string $reason, ?string $refundAccount): CustomerOrder
    {
        return DB::transaction(function () use ($order, $canceller, $reason, $refundAccount): CustomerOrder {
            DailyClosing::lockAgainstClosing();

            $lockedOrder = CustomerOrder::query()->with(['payments', 'items'])->lockForUpdate()->findOrFail($order->id);

            if (! $lockedOrder->status->isUnfinished()) {
                throw CustomerOrderException::alreadyFinished($lockedOrder->status->label());
            }

            if ($lockedOrder->depositLeft()->isPositive()) {
                $this->refundDeposit($lockedOrder, $canceller, $refundAccount);
            }

            $lockedOrder->forceFill([
                'status' => OrderStatus::Cancelled,
                'cancel_reason' => trim($reason),
                'cancelled_at' => now(),
            ])->save();

            $this->offerFreedGoodsToWaitingOrders($lockedOrder);

            return $lockedOrder;
        }, StockService::DEADLOCK_ATTEMPTS);
    }

    /**
     * What a cancelled order held goes to the oldest order that waits for it, once the cancel has committed.
     */
    private function offerFreedGoodsToWaitingOrders(CustomerOrder $cancelledOrder): void
    {
        $productIds = $cancelledOrder->items->where('ready_quantity', '>', 0)->pluck('product_id')->all();

        DB::afterCommit(function () use ($cancelledOrder, $productIds): void {
            try {
                $this->arrivals->allocate($cancelledOrder->warehouse_id, $productIds);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });
    }

    /**
     * @param  OrderData  $orderInput
     */
    private function recordOrder(CashShift $shift, User $cashier, array $orderInput, BigDecimal $total): CustomerOrder
    {
        $register = $shift->register;

        return CustomerOrder::query()->create([
            'client_uuid' => $orderInput['client_uuid'],
            'number' => $this->documentNumbers->next(self::ORDER_TYPE, now()),
            'register_id' => $register->id,
            'cash_shift_id' => $shift->id,
            'warehouse_id' => $register->warehouse_id,
            'status' => OrderStatus::Ordered,
            'customer_name' => trim($orderInput['customer_name']),
            'customer_phone' => trim($orderInput['customer_phone']),
            'customer_address' => filled($orderInput['customer_address'] ?? null) ? trim($orderInput['customer_address']) : null,
            'source_note' => filled($orderInput['source_note'] ?? null) ? trim($orderInput['source_note']) : null,
            'expected_date' => $orderInput['expected_date'] ?? null,
            'total' => (string) $total->toScale(2),
            'ordered_at' => now(),
            'business_date' => $shift->business_date,
            'origin_sale_id' => $orderInput['origin_sale_id'] ?? null,
            'created_by' => $cashier->id,
            'created_by_name' => $cashier->name,
        ]);
    }

    /**
     * @param  Collection<int, array{attributes: array<string, mixed>}>  $lines
     */
    private function recordLines(CustomerOrder $order, Collection $lines): void
    {
        foreach ($lines as $line) {
            $order->items()->create(Arr::only($line['attributes'], ['product_id', 'product_unit_id', 'product_name', 'unit_name', 'quantity', 'conversion_snapshot', 'is_sealed_pack', 'base_quantity', 'unit_price', 'subtotal']));
        }
    }

    /**
     * A double submit gets the order it already made. A `client_uuid` that belongs to someone else's order is refused.
     *
     * @throws CustomerOrderException
     */
    private function orderOfResubmit(CustomerOrder $alreadyRecordedOrder, User $cashier): CustomerOrder
    {
        if ($alreadyRecordedOrder->created_by !== $cashier->id) {
            throw CustomerOrderException::orderIdInUse();
        }

        return $alreadyRecordedOrder->load(['items', 'payments']);
    }

    /**
     * @throws CustomerOrderException
     */
    private function refundDeposit(CustomerOrder $order, User $canceller, ?string $refundAccount): void
    {
        if (DailyClosing::isClosedOn(today())) {
            throw CustomerOrderException::dayClosed(today()->format('d/m/Y'));
        }

        $refundShift = $this->runningShiftOf($canceller);
        $depositsToGiveBack = $order->depositsLeftOver();

        if ($depositsToGiveBack->contains(fn (array $left): bool => $left['deposit']->method !== PaymentMethod::Cash) && blank($refundAccount)) {
            throw CustomerOrderException::refundAccountNeeded();
        }

        foreach ($depositsToGiveBack as $left) {
            $order->payments()->create([
                'cash_shift_id' => $refundShift->id,
                'kind' => OrderPaymentKind::Refund,
                'method' => $left['deposit']->method,
                'amount' => (string) $left['amount']->toScale(2),
                'reference' => $left['deposit']->method === PaymentMethod::Cash ? null : trim((string) $refundAccount),
                'paid_at' => now(),
            ]);
        }
    }

    /**
     * The shift whose drawer the refund comes out of. It is locked, so the shift cannot be closed while the refund is
     * being booked on it.
     *
     * @throws CustomerOrderException
     */
    private function runningShiftOf(User $canceller): CashShift
    {
        $openShift = $this->shifts->openShiftOf($canceller);

        if ($openShift === null) {
            throw CustomerOrderException::shiftNeededForRefund();
        }

        $lockedShift = CashShift::query()->lockForUpdate()->findOrFail($openShift->id);

        if ($lockedShift->status !== CashShiftStatus::Open) {
            throw CustomerOrderException::shiftNeededForRefund();
        }

        return $lockedShift;
    }
}
