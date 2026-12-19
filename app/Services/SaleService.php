<?php

namespace App\Services;

use App\Enums\CashShiftStatus;
use App\Enums\PaymentMethod;
use App\Enums\SaleFulfillment;
use App\Enums\SaleStatus;
use App\Enums\StockMovementType;
use App\Exceptions\CustomerOrderException;
use App\Exceptions\DeliveryNoteException;
use App\Exceptions\SaleException;
use App\Models\CashShift;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderItem;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\StockLayers\StockLayerHint;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rings up a sale in one transaction: the receipt with its lines and payments, and the stock taken from the
 * register's warehouse. Prices and costs are read from the database, never from the cashier's screen. The
 * `client_uuid` makes a double submit return the first receipt instead of selling twice.
 *
 * A receipt can also be a pickup of a customer order (`customer_order_id`): the lines and prices come from the order, all
 * that is set aside or only the lines and quantities in `pickup`, and the deposit not yet used goes on the receipt as the
 * `order_deposit` payment, as far as it covers the pickup, so only the rest is paid.
 *
 * @phpstan-import-type CartLine from CartPricer
 * @phpstan-import-type PricedLine from CartPricer
 *
 * @phpstan-type SalePaymentInput array{method: string, amount: numeric-string|float|int, reference?: string|null}
 * @phpstan-type DeliveryNoteInput array{recipient_name?: string|null, recipient_address?: string|null, recipient_phone?: string|null, notes?: string|null, should_include_linked_sale_items?: bool|null}
 * @phpstan-type SaleData array{client_uuid: string, customer_name?: string|null, items?: list<CartLine>, payments?: list<SalePaymentInput>, delivery_note?: DeliveryNoteInput|null, fulfillment?: string|null, is_delivery_held?: bool|null, customer_order_id?: int|null, pickup?: list<array{item_id: int|string, quantity: numeric-string|float|int}>|null}
 */
class SaleService
{
    private const RECEIPT_TYPE = 'INV';

    public function __construct(
        private readonly StockService $stockLedger,
        private readonly DocumentNumberGenerator $documentNumbers,
        private readonly DeliveryNoteService $deliveryNotes,
        private readonly StoreSettingService $settings,
        private readonly CartPricer $cartPricer,
        private readonly CustomerOrderService $customerOrders,
        private readonly StockOpnameService $stockOpnames,
    ) {}

    /**
     * @param  SaleData  $saleInput
     *
     * @throws SaleException
     */
    public function create(CashShift $shift, User $cashier, array $saleInput): Sale
    {
        return DB::transaction(function () use ($shift, $cashier, $saleInput): Sale {
            $shift = CashShift::query()->with('register')->lockForUpdate()->findOrFail($shift->id);

            // Checked under the shift lock so two submits of the same cart cannot both get past it.
            $alreadyRecordedSale = Sale::query()->where('client_uuid', $saleInput['client_uuid'])->first();

            if ($alreadyRecordedSale !== null) {
                return $this->receiptOfResubmit($alreadyRecordedSale, $cashier);
            }

            if ($shift->status !== CashShiftStatus::Open) {
                throw SaleException::shiftNotOpen();
            }

            $warehouseId = $shift->register->warehouse_id;
            $collectedOrder = $this->collectedOrderOf($saleInput, $warehouseId);

            $pickup = $collectedOrder === null ? [] : $this->pickupOf($collectedOrder, $saleInput);
            $lines = $this->cartPricer->price($collectedOrder === null ? $saleInput['items'] : $this->customerOrders->collectionLines($collectedOrder, $pickup));

            $stockDemand = $this->stockDemandOf($lines);

            $this->requireNoOpnameLock($stockDemand, $warehouseId);
            $stockBalances = $this->lockStockOf($stockDemand, $warehouseId);
            $this->requireStock($stockDemand, $stockBalances, $warehouseId, $collectedOrder?->id);
            $packChanges = $this->planPackChanges($lines, $warehouseId, $collectedOrder?->id);

            $total = $this->cartPricer->totalOf($lines);
            $payments = $saleInput['payments'] ?? [];
            $depositOfOrder = $collectedOrder === null ? BigDecimal::zero() : $this->customerOrders->depositUsedBy($collectedOrder, $total);
            $settlement = $this->settle($total, $payments, $depositOfOrder);

            $sale = $this->recordReceipt($shift, $cashier, $saleInput, $this->cartPricer->linesTotalOf($lines), $total, $settlement['paid_total'], $settlement['change_amount'], $this->fulfillmentOf($saleInput), $collectedOrder);
            $this->recordLines($sale, $lines, $cashier, $packChanges, $stockBalances);
            $this->recordPayments($sale, $payments, $depositOfOrder);

            if ($collectedOrder !== null) {
                $this->customerOrders->recordPickup($collectedOrder, $pickup, $depositOfOrder);
            }

            $sale->load('items');
            $this->recordDeliveryNote($sale, $cashier, $saleInput);

            return $sale->load(['payments', 'deliveryNotes']);
        }, StockService::DEADLOCK_ATTEMPTS);
    }

    /**
     * The customer order this receipt collects, locked, or null for an ordinary sale. Its goods sit in one warehouse,
     * so it can only be collected at a register of that warehouse.
     *
     * @param  SaleData  $saleInput
     *
     * @throws SaleException
     */
    private function collectedOrderOf(array $saleInput, int $warehouseId): ?CustomerOrder
    {
        if (blank($saleInput['customer_order_id'] ?? null)) {
            return null;
        }

        try {
            $order = $this->customerOrders->claimForCollection($saleInput['customer_order_id']);
        } catch (CustomerOrderException $exception) {
            throw new SaleException($exception->getMessage(), previous: $exception);
        }

        if ($order->warehouse_id !== $warehouseId) {
            throw SaleException::orderIsInAnotherWarehouse();
        }

        return $order;
    }

    /**
     * What the receipt takes of the order: the lines the cashier chose (`pickup`), or all that is set aside.
     *
     * @param  SaleData  $saleInput
     * @return array<int, numeric-string> quantity by order line id
     *
     * @throws SaleException
     */
    private function pickupOf(CustomerOrder $order, array $saleInput): array
    {
        try {
            return $this->customerOrders->pickupOf($order, $saleInput['pickup'] ?? null);
        } catch (CustomerOrderException $exception) {
            throw new SaleException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * How the goods reach the customer. When the cashier does not say, a receipt paid on delivery (COD) is delivered and
     * any other is taken at the store. COD only exists for a delivered receipt, so asking for COD with the goods taken at
     * the store is refused.
     *
     * @param  SaleData  $saleInput
     *
     * @throws SaleException
     */
    private function fulfillmentOf(array $saleInput): SaleFulfillment
    {
        $isCod = collect($saleInput['payments'] ?? [])->contains(fn (array $payment): bool => $payment['method'] === PaymentMethod::Cod->value);
        $chosen = SaleFulfillment::tryFrom((string) ($saleInput['fulfillment'] ?? ''));

        if ($chosen === null) {
            return $isCod ? SaleFulfillment::Delivery : SaleFulfillment::InStore;
        }

        if ($isCod && $chosen === SaleFulfillment::InStore) {
            throw SaleException::codNeedsDelivery();
        }

        return $chosen;
    }

    /**
     * A delivered receipt cannot leave without its delivery note: it is made in the same transaction as the receipt, for
     * everything on it, so a note cannot be forgotten and a note cannot exist without its receipt. A receipt taken at the
     * store has none. The one exception is a delivered receipt made together with a customer order (`is_delivery_held`): its
     * goods wait in the store and go out on the delivery note of the order when it arrives, so everything is delivered once.
     *
     * @param  SaleData  $saleInput
     *
     * @throws SaleException
     */
    private function recordDeliveryNote(Sale $sale, User $cashier, array $saleInput): void
    {
        if ($sale->fulfillment !== SaleFulfillment::Delivery || ($saleInput['is_delivery_held'] ?? false)) {
            return;
        }

        $noteInput = $saleInput['delivery_note'] ?? [];

        if (blank($noteInput['recipient_name'] ?? null) || blank($noteInput['recipient_address'] ?? null)) {
            throw SaleException::deliveryNoteRequired();
        }

        try {
            $this->deliveryNotes->create($sale, $cashier, [
                ...$noteInput,
                'client_uuid' => (string) Str::uuid(),
                'items' => $this->linesOfCodNote($sale, (bool) ($noteInput['should_include_linked_sale_items'] ?? false)),
            ]);
        } catch (DeliveryNoteException $exception) {
            throw new SaleException($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * Everything on the receipt, and, when asked, what is still undelivered of the receipt made together with the order this
     * receipt collects, so the customer gets one delivery for both.
     *
     * @return list<array{sale_item_id: int, quantity: string}>
     */
    private function linesOfCodNote(Sale $sale, bool $isIncludingLinkedSale): array
    {
        return collect($this->deliveryNotes->deliverableLines($sale))
            ->filter(fn (array $line): bool => $line['sale_number'] === $sale->number || $isIncludingLinkedSale)
            ->filter(fn (array $line): bool => BigDecimal::of($line['remaining'])->isPositive())
            ->map(fn (array $line): array => ['sale_item_id' => $line['id'], 'quantity' => $line['remaining']])
            ->values()
            ->all();
    }

    /**
     * What the cart would cost right now, line by line, without selling anything. Used to settle an exchange before
     * the replacement receipt exists.
     *
     * @param  list<CartLine>  $items
     * @return array{total: string, lines: list<array{product_unit_id: int, name: string, unit: string, quantity: string, unit_price: string, subtotal: string}>}
     *
     * @throws SaleException
     */
    public function quote(array $items): array
    {
        $lines = $this->cartPricer->price($items);

        return [
            'total' => (string) $this->cartPricer->totalOf($lines)->toScale(2),
            'lines' => $lines->map(fn (array $line): array => [
                'product_unit_id' => $line['attributes']['product_unit_id'],
                'name' => $line['product_name'],
                'unit' => $line['attributes']['unit_name'],
                'quantity' => $line['attributes']['quantity'],
                'unit_price' => $line['attributes']['unit_price'],
                'subtotal' => $line['attributes']['subtotal'],
            ])->values()->all(),
        ];
    }

    /**
     * A double submit gets the receipt it already made. A `client_uuid` that belongs to someone else's sale is
     * refused, so a receipt cannot be read by sending its uuid.
     *
     * @throws SaleException
     */
    private function receiptOfResubmit(Sale $alreadyRecordedSale, User $cashier): Sale
    {
        if ($alreadyRecordedSale->cashier_id !== $cashier->id) {
            throw SaleException::receiptIdInUse();
        }

        return $alreadyRecordedSale->load(['items', 'payments', 'deliveryNotes']);
    }

    /**
     * The name on the receipt: what the cashier typed, else the customer of the order being collected (an order paid in
     * full is collected without the payment screen, so no name is typed), else the general customer.
     *
     * @param  SaleData  $saleInput
     */
    private function customerNameOf(array $saleInput, ?CustomerOrder $collectedOrder): string
    {
        if (filled($saleInput['customer_name'] ?? null)) {
            return trim($saleInput['customer_name']);
        }

        return $collectedOrder?->customer_name ?? Sale::GENERAL_CUSTOMER_NAME;
    }

    /**
     * @param  SaleData  $saleInput
     */
    private function recordReceipt(CashShift $shift, User $cashier, array $saleInput, BigDecimal $linesTotal, BigDecimal $total, BigDecimal $paidTotal, BigDecimal $changeAmount, SaleFulfillment $fulfillment, ?CustomerOrder $collectedOrder): Sale
    {
        $register = $shift->register;

        return Sale::query()->create([
            'client_uuid' => $saleInput['client_uuid'],
            'number' => $this->documentNumbers->next(self::RECEIPT_TYPE, now(), $register),
            'register_id' => $register->id,
            'cash_shift_id' => $shift->id,
            'warehouse_id' => $register->warehouse_id,
            'sold_at' => now(),
            'business_date' => $shift->business_date,
            'cashier_id' => $cashier->id,
            'cashier_name' => $cashier->name,
            'customer_name' => $this->customerNameOf($saleInput, $collectedOrder),
            'subtotal' => (string) $linesTotal,
            'rounding_amount' => (string) $total->minus($linesTotal)->toScale(2),
            'total' => (string) $total,
            'paid_total' => (string) $paidTotal,
            'change_amount' => (string) $changeAmount,
            'status' => SaleStatus::Completed,
            'fulfillment' => $fulfillment,
            'customer_order_id' => $collectedOrder?->id,
        ]);
    }

    /**
     * A line costs what its stock movements cost from the FIFO layers: the base, and for a tinted line every colorant too.
     *
     * @param  Collection<int, PricedLine>  $lines
     * @param  array<int, int>  $packChanges  change in whole sealed packs by line index, see {@see self::planPackChanges()}
     * @param  StockBalances  $stockBalances  the locked stock of the products, kept up to date as the lines take from it
     */
    private function recordLines(Sale $sale, Collection $lines, User $cashier, array $packChanges, StockBalances $stockBalances): void
    {
        foreach ($lines as $index => $line) {
            $saleItem = $sale->items()->create($line['attributes']);

            $movement = $this->stockLedger->record(
                $line['product_id'],
                $sale->warehouse_id,
                StockMovementType::Sale,
                '-'.$line['base_quantity'],
                $sale,
                $cashier->id,
                lockedQuantity: $stockBalances->of($line['product_id']),
                packChange: $packChanges[$index] ?? 0,
                layerHint: StockLayerHint::fallbackCost($this->priceListUnitCost($line['attributes']['base_quantity'], $this->baseCostOf($line))),
            );
            $stockBalances->update($line['product_id'], $movement);

            $colorantMovements = $this->recordTintingComponents($sale, $saleItem, $line['components'] ?? [], $cashier, $stockBalances);
            $movements = collect([$movement, ...$colorantMovements]);

            $saleItem->forceFill([
                'stock_movement_id' => $movement->id,
                'cost_total' => $this->totalCostOf($movements),
                'is_cost_estimated' => $movements->contains(fn (StockMovement $costedMovement): bool => $costedMovement->is_cost_estimated),
            ])->save();
        }
    }

    /**
     * @param  Collection<int, StockMovement>  $movements
     */
    private function totalCostOf(Collection $movements): string
    {
        $totalCost = $movements->reduce(
            fn (BigDecimal $runningCost, StockMovement $costedMovement): BigDecimal => $runningCost->plus((string) $costedMovement->cost_total),
            BigDecimal::zero(),
        );

        return (string) $totalCost->toScale(2);
    }

    /**
     * What the base of a line cost by the price list: the line's cost less its colorants, which a tinted line adds to it.
     *
     * @param  array{attributes: array<string, mixed>, components?: list<array{attributes: array<string, mixed>}>}  $line
     */
    private function baseCostOf(array $line): string
    {
        $colorantsCost = array_reduce(
            $line['components'] ?? [],
            fn (BigDecimal $cost, array $component): BigDecimal => $cost->plus((string) $component['attributes']['cost_total']),
            BigDecimal::zero(),
        );

        return (string) BigDecimal::of((string) $line['attributes']['cost_total'])->minus($colorantsCost);
    }

    /**
     * The cost per base unit the goods were priced with (the unit's own cost price), used only for goods no stock layer holds, so
     * stock that has no layers is costed exactly as it was before FIFO.
     */
    private function priceListUnitCost(string $baseQuantity, string $costTotal): string
    {
        $baseQuantityAmount = BigDecimal::of($baseQuantity);

        return $baseQuantityAmount->isPositive()
            ? (string) BigDecimal::of($costTotal)->dividedBy($baseQuantityAmount, 4, RoundingMode::HalfUp)
            : '0';
    }

    /**
     * The colorants of a tinted line: each is kept on the line with what it cost and taken off the stock like the base is. Mixed
     * paint is never voided or returned, so a colorant needs no movement id on the line to be put back.
     *
     * @param  list<array{product_id: int, base_quantity: string, attributes: array<string, mixed>}>  $components
     * @return list<StockMovement>
     */
    private function recordTintingComponents(Sale $sale, SaleItem $saleItem, array $components, User $cashier, StockBalances $stockBalances): array
    {
        return array_map(function (array $component) use ($sale, $saleItem, $cashier, $stockBalances): StockMovement {
            $movement = $this->stockLedger->record(
                $component['product_id'],
                $sale->warehouse_id,
                StockMovementType::Sale,
                '-'.$component['base_quantity'],
                $sale,
                $cashier->id,
                lockedQuantity: $stockBalances->of($component['product_id']),
                layerHint: StockLayerHint::fallbackCost($this->priceListUnitCost($component['base_quantity'], (string) $component['attributes']['cost_total'])),
            );
            $stockBalances->update($component['product_id'], $movement);

            $saleItem->components()->create([...$component['attributes'], 'cost_total' => $movement->cost_total]);

            return $movement;
        }, $components);
    }

    /**
     * Everything that leaves the shelf for these lines: the lines themselves and the colorants of tinted ones, so the stock
     * and opname checks see a colorant sold on its own and mixed into a paint as one demand.
     *
     * @param  Collection<int, PricedLine>  $lines
     * @return Collection<int, array{product_id: int, product_name: string, base_unit_code: string, base_quantity: string}>
     */
    private function stockDemandOf(Collection $lines): Collection
    {
        return $lines->flatMap(fn (array $line): array => [$line, ...($line['components'] ?? [])])->values();
    }

    /**
     * @param  list<SalePaymentInput>  $payments
     * @param  BigDecimal  $depositOfOrder  what the customer already put down on the order this receipt collects
     */
    private function recordPayments(Sale $sale, array $payments, BigDecimal $depositOfOrder): void
    {
        foreach ($payments as $payment) {
            $sale->payments()->create([
                'method' => PaymentMethod::from($payment['method']),
                'amount' => $payment['amount'],
                'reference' => filled($payment['reference'] ?? null) ? trim($payment['reference']) : null,
            ]);
        }

        if ($depositOfOrder->isPositive()) {
            $sale->payments()->create(['method' => PaymentMethod::OrderDeposit, 'amount' => (string) $depositOfOrder->toScale(2)]);
        }
    }

    /**
     * When the store locks sales during opname, a product that an opname is counting cannot be sold.
     *
     * @param  Collection<int, array{product_id: int, product_name: string}>  $lines
     *
     * @throws SaleException
     */
    private function requireNoOpnameLock(Collection $lines, int $warehouseId): void
    {
        if (! $this->settings->isSalesLockedDuringOpname()) {
            return;
        }

        $countedProductIds = $this->stockOpnames->productIdsBeingCounted($warehouseId, $lines->pluck('product_id')->all());
        $countedLine = $lines->first(fn (array $line): bool => in_array($line['product_id'], $countedProductIds, true));

        if ($countedLine !== null) {
            throw SaleException::productIsBeingCounted($countedLine['product_name']);
        }
    }

    /**
     * Locks the stock rows of every product the lines take from, in product order so two sales cannot wait on each other,
     * and hands back what they hold. The lock lasts until the transaction ends, so the quantities stay true while the lines
     * are recorded.
     *
     * @param  Collection<int, array{product_id: int}>  $lines
     */
    private function lockStockOf(Collection $lines, int $warehouseId): StockBalances
    {
        $productIds = $lines->pluck('product_id')->unique()->sort()->values()->all();

        return new StockBalances($this->stockLedger->lockedQuantities($productIds, $warehouseId));
    }

    /**
     * Every product must have enough in the warehouse for all its lines together, even when sold in different units.
     * What is set aside for customer orders that are ready to be collected is not available, except to the order being
     * collected (`$collectedOrderId`). The set-aside quantities are read only after the stock rows are locked
     * ({@see self::lockStockOf()}), with a locking read: an order marked ready at the same moment (it locks the same stock
     * rows) is then either seen here or waits for this sale.
     *
     * @param  Collection<int, array{product_id: int, product_name: string, base_unit_code: string, base_quantity: string}>  $lines
     *
     * @throws SaleException
     */
    private function requireStock(Collection $lines, StockBalances $stockBalances, int $warehouseId, ?int $collectedOrderId): void
    {
        $linesByProduct = $lines->groupBy('product_id')->sortKeys();
        $productIds = $linesByProduct->keys()->all();
        $reserved = CustomerOrderItem::reservedQuantities($warehouseId, $productIds, $collectedOrderId, isReadForDecision: true);

        foreach ($linesByProduct as $productId => $productLines) {
            $required = $productLines->reduce(fn (BigDecimal $sum, array $line): BigDecimal => $sum->plus($line['base_quantity']), BigDecimal::zero());
            $available = BigDecimal::max(BigDecimal::of($stockBalances->of($productId))->minus($reserved[$productId] ?? '0'), '0');

            if ($required->isGreaterThan($available)) {
                throw SaleException::insufficientStock($productLines[0]['product_name'], SaleException::quantityText($available, $productLines[0]['base_unit_code']));
            }
        }
    }

    /**
     * For products with a sealed pack unit (a roll of wire), the total in the base unit being enough is not enough: whole
     * packs can only be sold while whole packs are left, and a smaller unit opens a pack once the loose pieces run out. This
     * works out, line by line in cart order, how many whole packs each line takes off the stock, and refuses a line the
     * packs cannot cover. The stock rows are already locked by {@see self::requireStock()}. Packs that other ready orders
     * have set aside are not counted as there (the order being collected, `$collectedOrderId`, may take its own).
     *
     * @param  Collection<int, array{product: Product, product_id: int, product_name: string, base_unit_code: string, base_quantity: string, is_sealed_pack: bool, attributes: array<string, mixed>}>  $lines
     * @return array<int, int> change in whole packs (zero or negative) by line index, for the lines of products that have a sealed pack unit
     *
     * @throws SaleException
     */
    private function planPackChanges(Collection $lines, int $warehouseId, ?int $collectedOrderId): array
    {
        $productIds = $lines->filter(fn (array $line): bool => $line['product']->sealedPackUnit() !== null)->pluck('product_id')->unique()->sort()->values()->all();

        if ($productIds === []) {
            return [];
        }

        $lockedStocks = $this->stockLedger->lockedStocks($productIds, $warehouseId);
        $reservedPacks = CustomerOrderItem::reservedPacks($warehouseId, $productIds, $collectedOrderId, isReadForDecision: true);
        $shelves = [];
        $packChanges = [];

        foreach ($lines as $index => $line) {
            $packUnit = $line['product']->sealedPackUnit();

            if ($packUnit === null) {
                continue;
            }

            $productId = $line['product_id'];
            $shelves[$productId] ??= new SealedPackStock(
                BigDecimal::of($lockedStocks[$productId]['quantity']),
                $lockedStocks[$productId]['intact_packs'],
                BigDecimal::of($packUnit->conversion_factor),
                $line['product_name'],
                $packUnit->unit_code,
                $line['base_unit_code'],
                $reservedPacks[$productId] ?? 0,
            );

            $packChanges[$index] = $line['is_sealed_pack']
                ? $shelves[$productId]->takeSealedPacks(BigDecimal::of($line['attributes']['quantity'])->toInt())
                : $shelves[$productId]->takeLoose(BigDecimal::of($line['base_quantity']));
        }

        return $packChanges;
    }

    /**
     * Checks the payments cover the total and that any change can come out of the cash received. A COD payment counts
     * as covering its part (it is paid on delivery), so it must be the one row that makes the payments add up to the
     * total exactly.
     *
     * @param  list<SalePaymentInput>  $payments
     * @param  BigDecimal|null  $alreadyPaid  money already received before this sale, such as the deposit of a customer order
     * @return array{paid_total: BigDecimal, change_amount: BigDecimal}
     *
     * @throws SaleException
     */
    public function settle(BigDecimal $total, array $payments, ?BigDecimal $alreadyPaid = null): array
    {
        $paidTotal = $alreadyPaid ?? BigDecimal::zero();
        $cashReceived = BigDecimal::zero();
        $codPaymentCount = 0;

        foreach ($payments as $payment) {
            $amount = BigDecimal::of((string) $payment['amount']);
            $paidTotal = $paidTotal->plus($amount);

            if ($payment['method'] === PaymentMethod::Cash->value) {
                $cashReceived = $cashReceived->plus($amount);
            }

            if ($payment['method'] === PaymentMethod::Cod->value) {
                $codPaymentCount++;
            }
        }

        if ($codPaymentCount > 1) {
            throw SaleException::codMoreThanOnce();
        }

        if ($paidTotal->isLessThan($total)) {
            throw $codPaymentCount === 1 ? SaleException::codMustBeTheRest() : SaleException::paymentTooLow($total);
        }

        if ($codPaymentCount === 1 && ! $paidTotal->isEqualTo($total)) {
            throw SaleException::codMustBeTheRest();
        }

        $change = $paidTotal->minus($total);

        if ($change->isGreaterThan($cashReceived)) {
            throw SaleException::changeExceedsCash();
        }

        return ['paid_total' => $paidTotal->toScale(2), 'change_amount' => $change->toScale(2)];
    }
}
