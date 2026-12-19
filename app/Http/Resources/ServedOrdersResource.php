<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use App\Exceptions\SaleException;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Models\CustomerOrderArrival;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The customer orders a goods receipt or an opname set goods aside for, one entry per order with what was set aside, for
 * the note on that document. `url` opens the order when the user may see the orders, otherwise it is null.
 */
class ServedOrdersResource
{
    /**
     * @param  Collection<int, CustomerOrderArrival>  $arrivals  with `item.customerOrder`
     * @return list<array{number: string, customer_name: string, url: string|null, lines: list<string>}>
     */
    public static function of(Collection $arrivals, Request $request): array
    {
        $mayOpenOrders = EnsureUserCanAccessStore::grants($request, Permission::OrdersView);

        return $arrivals
            ->groupBy(fn (CustomerOrderArrival $arrival): int => $arrival->item->customer_order_id)
            ->map(function (Collection $orderArrivals) use ($mayOpenOrders): array {
                $order = $orderArrivals->first()->item->customerOrder;

                return [
                    'number' => $order->number,
                    'customer_name' => $order->customer_name,
                    'url' => $mayOpenOrders ? route('tenant.orders.show', ['tenant' => tenant('code'), 'order' => $order->id]) : null,
                    'lines' => $orderArrivals->map(fn (CustomerOrderArrival $arrival): string => SaleException::quantityText(BigDecimal::of((string) $arrival->quantity), $arrival->item->unit_name).' '.$arrival->item->product_name)->values()->all(),
                ];
            })
            ->values()
            ->all();
    }
}
