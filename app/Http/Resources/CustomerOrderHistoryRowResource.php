<?php

namespace App\Http\Resources;

use App\Enums\Permission;
use App\Http\Middleware\EnsureUserCanAccessStore;
use App\Models\CustomerOrder;
use App\Models\Sale;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One row of the order history. Expects `payments`, `originSale` and `sale` to be loaded. A receipt is linked only to
 * someone who may open the receipt history.
 *
 * @mixin CustomerOrder
 */
class CustomerOrderHistoryRowResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $mayOpenSales = EnsureUserCanAccessStore::grants($request, Permission::SalesView);
        $deposit = $this->depositBalance();

        return [
            'id' => $this->id,
            'number' => $this->number,
            'ordered_at' => $this->ordered_at->toIso8601String(),
            'customer_name' => $this->customer_name,
            'customer_phone' => $this->customer_phone,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'total' => $this->total,
            'deposit' => (string) $deposit->toScale(2),
            'remaining' => (string) BigDecimal::of((string) $this->total)->minus($deposit)->toScale(2),
            'origin_sale' => self::saleLink($this->originSale, $mayOpenSales),
            'collected_sale' => self::saleLink($this->sale, $mayOpenSales),
            'show_url' => route('tenant.orders.show', ['tenant' => tenant('code'), 'order' => $this->id]),
        ];
    }

    /**
     * The orders a receipt belongs to, for the receipt history: the one made together with it and the one it handed over,
     * each linked to the order history for someone who may open it. Expects `madeOrder` and `collectedOrder` to be
     * loaded; a relation that is not loaded gives no link.
     *
     * @return list<array{kind: string, number: string, show_url: string|null}>
     */
    public static function orderLinksOf(Sale $sale, Request $request): array
    {
        $mayOpenOrders = EnsureUserCanAccessStore::grants($request, Permission::OrdersView);
        $links = [];

        foreach (['made' => 'madeOrder', 'collected' => 'collectedOrder'] as $kind => $relation) {
            $order = $sale->relationLoaded($relation) ? $sale->{$relation} : null;

            if ($order !== null) {
                $links[] = [
                    'kind' => $kind,
                    'number' => $order->number,
                    'show_url' => $mayOpenOrders ? route('tenant.orders.show', ['tenant' => tenant('code'), 'order' => $order->id]) : null,
                ];
            }
        }

        return $links;
    }

    /**
     * @return array{number: string, show_url: string|null}|null
     */
    public static function saleLink(?Sale $sale, bool $mayOpenSales): ?array
    {
        if ($sale === null) {
            return null;
        }

        return [
            'number' => $sale->number,
            'show_url' => $mayOpenSales ? route('tenant.sales.show', ['tenant' => tenant('code'), 'sale' => $sale->id]) : null,
        ];
    }
}
