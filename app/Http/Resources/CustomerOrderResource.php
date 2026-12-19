<?php

namespace App\Http\Resources;

use App\Enums\OrderPaymentKind;
use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\Permission;
use App\Enums\StockReferenceType;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Models\CustomerOrder;
use App\Models\CustomerOrderArrival;
use App\Models\CustomerOrderItem;
use App\Models\CustomerOrderPayment;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A customer order (PO) as the till shows and prints it. Expects `items` and `payments` to be loaded (and `originSale`
 * when known).
 *
 * @mixin CustomerOrder
 */
class CustomerOrderResource extends JsonResource
{
    /**
     * The money put down on the order, by the method's label, in the shape of a receipt's payments. Expects `payments`
     * to be loaded.
     *
     * @return list<array{method: string, amount: string, reference: string|null}>
     */
    public static function depositPaymentsOf(CustomerOrder $order): array
    {
        return $order->payments
            ->where('kind', OrderPaymentKind::Deposit)
            ->map(fn (CustomerOrderPayment $payment): array => ['method' => $payment->method->label(), 'amount' => (string) $payment->amount, 'reference' => $payment->reference])
            ->values()
            ->all();
    }

    /**
     * The documents that brought in goods for this order, each once: what kind, and where to open it when the user may
     * (`url` is null otherwise). Goods set aside after another order was cancelled have no document and are left out.
     *
     * @return list<array{label: string, url: string|null}>
     */
    private function arrivalSources(Request $request): array
    {
        return $this->items
            ->flatMap(fn (CustomerOrderItem $item) => $item->arrivals)
            ->filter(fn (CustomerOrderArrival $arrival): bool => $arrival->reference_type !== null)
            ->unique(fn (CustomerOrderArrival $arrival): string => "{$arrival->reference_type}:{$arrival->reference_id}")
            ->map(function (CustomerOrderArrival $arrival) use ($request): array {
                $type = StockReferenceType::from($arrival->reference_type);

                return [
                    'label' => $type->label(),
                    'url' => collect($type->viewPermissions())->contains(fn (Permission $permission): bool => EnsureUserCanAccessStore::grants($request, $permission)) ? $type->urlOf($arrival->reference_id) : null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tenant = tenant('code');
        $deposit = $this->depositBalance();
        $deposits = $this->payments->where('kind', OrderPaymentKind::Deposit);
        $depositsToGiveBack = $this->depositsLeftOver();
        $isAnythingReady = $this->status->isUnfinished() && $this->items->contains(fn (CustomerOrderItem $item): bool => BigDecimal::of((string) $item->ready_quantity)->isPositive());

        return [
            'id' => $this->id,
            'number' => $this->number,
            'ordered_at' => $this->ordered_at->toIso8601String(),
            'expected_date' => $this->expected_date?->toDateString(),
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'customer_address' => $this->customer_address,
            'source_note' => $this->source_note,
            'created_by_name' => $this->created_by_name,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'total' => $this->total,
            'deposit' => (string) $deposit->toScale(2),
            'deposit_left' => (string) $this->depositLeft()->toScale(2),
            'remaining' => (string) $this->remainingToPay()->toScale(2),
            'deposit_methods' => $deposits->map(fn (CustomerOrderPayment $payment): string => $payment->method->label())->unique()->values()->all(),
            'has_cash_deposit' => $depositsToGiveBack->contains(fn (array $left): bool => $left['deposit']->method === PaymentMethod::Cash),
            'has_non_cash_deposit' => $depositsToGiveBack->contains(fn (array $left): bool => $left['deposit']->method !== PaymentMethod::Cash),
            'origin_sale_number' => $this->relationLoaded('originSale') ? $this->originSale?->number : null,
            'origin_sale_url' => $this->relationLoaded('originSale') && $this->originSale !== null && EnsureUserCanAccessStore::grants($request, Permission::SalesView)
                ? route('tenant.sales.show', ['tenant' => tenant('code'), 'sale' => $this->originSale->id])
                : null,
            'collected_sale_numbers' => $this->relationLoaded('sales') ? $this->sales->pluck('number')->all() : [],
            'items' => $this->items->map(fn (CustomerOrderItem $item): array => [
                'id' => $item->id,
                'name' => $item->product_name,
                'unit' => $item->unit_name,
                'is_sealed_pack' => $item->is_sealed_pack,
                'quantity' => (string) $item->quantity,
                'ready_quantity' => (string) $item->ready_quantity,
                'collected_quantity' => (string) $item->collected_quantity,
                'unit_price' => (string) $item->unit_price,
                'subtotal' => (string) $item->subtotal,
            ])->values()->all(),
            'arrivals' => $this->relationLoaded('items') && $this->items->every(fn (CustomerOrderItem $item): bool => $item->relationLoaded('arrivals'))
                ? $this->arrivalSources($request)
                : [],
            'is_all_ready' => $this->status === OrderStatus::Ready,
            'can_collect' => $isAnythingReady,
            'can_cancel' => $this->status->isUnfinished(),
            'can_update' => $this->status->isUnfinished(),
            'update_url' => route('tenant.cashier.orders.update', ['tenant' => $tenant, 'order' => $this->id]),
            'cancel_url' => route('tenant.cashier.orders.cancel', ['tenant' => $tenant, 'order' => $this->id]),
            'print_url' => route('tenant.cashier.orders.print', ['tenant' => $tenant, 'order' => $this->id]),
        ];
    }
}
