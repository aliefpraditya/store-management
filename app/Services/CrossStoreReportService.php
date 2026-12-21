<?php

namespace App\Services;

use App\Enums\StoreStatus;
use App\Models\Store;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * The sales of every store side by side for a period, for the accounting at the head office: per store the sales before and
 * after returns, the number of receipts, the gross profit, the expenses and the net profit, and what they add up to. Each
 * store keeps its own database, so every figure costs a connection to that store, and the figures are the very ones the
 * store's own sales report shows (the same business days, the same estimate of the cost of goods).
 *
 * A store that is still being set up (or whose setup failed) has no data, so it is not listed. A store whose database cannot be
 * reached stays in the list without figures and out of the totals: one broken store must not take the whole report down, and the
 * page says which one is missing so the totals are not mistaken for all stores.
 *
 * @phpstan-type StoreFigures array{gross_total: string, returns_total: string, net_total: string, receipt_count: int, gross_profit: string, stock_variance_loss: string, expenses_total: string, net_profit: string}
 * @phpstan-type StoreRow array{id: int, code: string, name: string, is_active: bool, figures: StoreFigures|null}
 */
class CrossStoreReportService
{
    private const MONEY_FIELDS = ['gross_total', 'returns_total', 'net_total', 'gross_profit', 'stock_variance_loss', 'expenses_total', 'net_profit'];

    /**
     * @return array{stores: list<StoreRow>, totals: StoreFigures, margin_percent: string, unreachable_count: int}
     */
    public function report(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $rows = Store::query()
            ->whereIn('status', [StoreStatus::Active, StoreStatus::Inactive])
            ->orderBy('name')
            ->get()
            ->map(fn (Store $store): array => [
                'id' => $store->id,
                'code' => $store->code,
                'name' => $store->name,
                'is_active' => $store->status === StoreStatus::Active,
                'figures' => $this->figuresOf($store, $from, $to),
            ]);

        $reachable = $rows->pluck('figures')->filter();
        $totals = $this->totals($reachable->all());

        return [
            'stores' => $rows->all(),
            'totals' => $totals,
            'margin_percent' => BigDecimal::of($totals['net_total'])->isPositive()
                ? (string) BigDecimal::of($totals['gross_profit'])->multipliedBy(100)->dividedBy($totals['net_total'], 1, RoundingMode::HalfUp)
                : '0.0',
            'unreachable_count' => $rows->count() - $reachable->count(),
        ];
    }

    /**
     * What one store's sales report says about the period, or null when its database cannot be reached. The report service
     * remembers the days it worked out by period, so each store gets one of its own: a shared one would hand the first store's days
     * to every store after it.
     *
     * @return StoreFigures|null
     */
    private function figuresOf(Store $store, CarbonImmutable $from, CarbonImmutable $to): ?array
    {
        try {
            $totals = $store->run(fn (): array => app(SalesReportService::class)->periodTotals($from, $to));
        } catch (QueryException $exception) {
            tenancy()->end();
            Log::error('Report across stores skipped a store: its database is unreachable.', ['store_code' => $store->code, 'exception' => $exception]);

            return null;
        }

        return [
            'gross_total' => $totals['gross_total'],
            'returns_total' => $totals['returns_total'],
            'net_total' => $totals['net_total'],
            'receipt_count' => $totals['receipt_count'],
            'gross_profit' => $totals['gross_profit'],
            'stock_variance_loss' => $totals['stock_variance_loss'],
            'expenses_total' => $totals['expenses_total'],
            'net_profit' => $totals['net_profit'],
        ];
    }

    /**
     * @param  list<StoreFigures>  $figures
     * @return StoreFigures
     */
    private function totals(array $figures): array
    {
        $sums = [];

        foreach (self::MONEY_FIELDS as $field) {
            $sums[$field] = (string) collect($figures)
                ->reduce(fn (BigDecimal $total, array $store): BigDecimal => $total->plus($store[$field]), BigDecimal::zero())
                ->toScale(2, RoundingMode::HalfUp);
        }

        return [...$sums, 'receipt_count' => (int) collect($figures)->sum('receipt_count')];
    }
}
