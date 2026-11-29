<?php

namespace App\Services;

use App\Enums\StockOpnameReason;
use App\Enums\StockOpnameStatus;
use App\Enums\WarehouseType;
use App\Models\StockOpnameItem;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Where each product's shelf count stands: its last posted opname that counted the whole shelf, and the moment that
 * opname was started. Everything the old system sold after that moment is not in the count, so it is what
 * {@see LegacySalesStockService} takes off.
 *
 * An opname of arrivals (the typed quantity is only what came in) and the inspection of a returns warehouse do not
 * count a shelf, and a cancelled one never posted, so none of them is a baseline.
 *
 * @phpstan-type Baseline array{opname_number: string, warehouse_id: int, counted_quantity: string, started_at: CarbonImmutable}
 */
class LegacyOpnameBaselines
{
    /**
     * @return Collection<int, Baseline> by product id
     */
    public function all(): Collection
    {
        return StockOpnameItem::query()->toBase()
            ->join('stock_opnames', 'stock_opnames.id', '=', 'stock_opname_items.stock_opname_id')
            ->join('warehouses', 'warehouses.id', '=', 'stock_opnames.warehouse_id')
            ->where('stock_opnames.status', StockOpnameStatus::Posted->value)
            ->whereNull('stock_opnames.deleted_at')
            ->where('warehouses.type', WarehouseType::Sellable->value)
            ->whereNotNull('stock_opname_items.counted_quantity')
            ->where(fn ($opname) => $opname
                ->whereNull('stock_opnames.reason_code')
                ->orWhereNotIn('stock_opnames.reason_code', [StockOpnameReason::StockIncrease->value, StockOpnameReason::ReturnsCheck->value]))
            ->selectRaw('stock_opname_items.product_id, stock_opnames.number, stock_opnames.warehouse_id, stock_opname_items.counted_quantity, coalesce(stock_opnames.snapshot_at, stock_opnames.created_at) as started_at')
            ->orderBy('started_at')
            ->orderBy('stock_opnames.id')
            ->get()
            ->keyBy('product_id')
            ->map(fn (object $row): array => [
                'opname_number' => $row->number,
                'warehouse_id' => (int) $row->warehouse_id,
                'counted_quantity' => (string) $row->counted_quantity,
                'started_at' => CarbonImmutable::parse($row->started_at),
            ]);
    }

    /**
     * @return CarbonImmutable|null the earliest start among the baselines, or null when no product has been counted
     */
    public function earliestStart(): ?CarbonImmutable
    {
        $baselines = $this->all();

        return $baselines->isEmpty() ? null : $baselines->sortBy(fn (array $baseline): int => $baseline['started_at']->getTimestamp())->first()['started_at'];
    }
}
