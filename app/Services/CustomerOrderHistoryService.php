<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\CustomerOrder;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The order history (Riwayat Inden) of the whole store: every order, open or finished, found by number, customer or the
 * number of a receipt it belongs to.
 *
 * @phpstan-type HistoryFilters array{status: string|null, search: string|null, from: string|null, to: string|null}
 */
class CustomerOrderHistoryService
{
    /**
     * @param  HistoryFilters  $filters
     * @return LengthAwarePaginator<int, CustomerOrder>
     */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        return CustomerOrder::query()
            ->with(['items', 'payments', 'originSale', 'sales'])
            ->when(OrderStatus::tryFrom((string) $filters['status']), fn (Builder $query, OrderStatus $status) => $query->where('status', $status))
            ->when($filters['from'], fn (Builder $query, string $from) => $query->where('business_date', '>=', $from))
            ->when($filters['to'], fn (Builder $query, string $to) => $query->where('business_date', '<=', $to))
            ->when(filled($filters['search']), fn (Builder $query) => $query->where(fn (Builder $query) => $this->matching($query, (string) $filters['search'])))
            ->orderByDesc('ordered_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  Builder<CustomerOrder>  $query
     */
    private function matching(Builder $query, string $term): void
    {
        $query->where('number', 'like', LikePattern::contains($term))
            ->orWhere('customer_name', 'like', LikePattern::contains($term))
            ->orWhere('customer_phone', 'like', LikePattern::contains($term))
            ->orWhereRelation('originSale', 'number', 'like', LikePattern::contains($term))
            ->orWhereRelation('sales', 'number', 'like', LikePattern::contains($term));
    }
}
