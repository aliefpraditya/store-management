<?php

namespace App\Services;

use App\Enums\PriceHistorySource;
use App\Enums\PriceHistoryType;
use App\Models\ProductUnit;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fills the price history of a store with the price changes the audit trail recorded before the history existed, so what was
 * changed in the first months is not lost. Runs inside the store's database, once, from the migration that creates the table.
 *
 * An audit row says who, when and which request (its URL), which is enough to tell a bulk change from an edit of the item form
 * (both are `manual`; the bulk one says so in its note); the user's name is looked up in the central database. A unit that has
 * been deleted since has no product to show the change under, so its rows are left out.
 */
class PriceHistoryBackfill
{
    private const CHUNK_SIZE = 500;

    private const BULK_PRICE_URL_PART = 'products/bulk-prices';

    private const INSERT_BATCH_SIZE = 200;

    /**
     * @return int how many history rows were written
     */
    public function run(): int
    {
        $written = 0;
        $userNames = [];

        DB::table('audits')
            ->where('auditable_type', ProductUnit::class)
            ->where('event', 'updated')
            ->orderBy('id')
            ->chunkById(self::CHUNK_SIZE, function ($audits) use (&$written, &$userNames): void {
                $units = DB::table('product_units')->whereIn('id', $audits->pluck('auditable_id'))->get(['id', 'product_id', 'unit_code'])->keyBy('id');
                $rows = [];

                foreach ($audits as $audit) {
                    $unit = $units[$audit->auditable_id] ?? null;

                    if ($unit === null) {
                        continue;
                    }

                    foreach ($this->changesOf($audit) as $change) {
                        $rows[] = [
                            'product_id' => $unit->product_id,
                            'product_unit_id' => $unit->id,
                            'unit_code' => $unit->unit_code,
                            'type' => $change['type']->value,
                            'old_value' => $change['old'],
                            'new_value' => $change['new'],
                            'source' => PriceHistorySource::Manual->value,
                            'note' => $this->noteOf($audit),
                            'user_id' => $audit->user_id,
                            'user_name' => $audit->user_id === null ? null : ($userNames[$audit->user_id] ??= $this->userNameOf($audit->user_id)),
                            'created_at' => $audit->created_at,
                        ];
                    }
                }

                foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $batch) {
                    DB::table('price_histories')->insert($batch);
                }

                $written += count($rows);
            });

        return $written;
    }

    /**
     * The prices this audit row changed, with what each was and became.
     *
     * @return list<array{type: PriceHistoryType, old: string, new: string}>
     */
    private function changesOf(object $audit): array
    {
        $oldValues = json_decode((string) $audit->old_values, true) ?: [];
        $newValues = json_decode((string) $audit->new_values, true) ?: [];
        $changes = [];

        foreach (PriceHistoryType::cases() as $type) {
            $column = $type->column();

            if (! isset($oldValues[$column], $newValues[$column])) {
                continue;
            }

            $old = BigDecimal::of((string) $oldValues[$column]);
            $new = BigDecimal::of((string) $newValues[$column]);

            if (! $old->isEqualTo($new)) {
                $changes[] = ['type' => $type, 'old' => (string) $old, 'new' => (string) $new];
            }
        }

        return $changes;
    }

    /**
     * A change that came through the bulk price change says so in its note; an edit of the item form needs none.
     */
    private function noteOf(object $audit): ?string
    {
        return Str::contains((string) $audit->url, self::BULK_PRICE_URL_PART) ? PriceHistoryService::BULK_PRICE_NOTE : null;
    }

    private function userNameOf(int|string $userId): ?string
    {
        return DB::connection(config('tenancy.database.central_connection'))->table('users')->where('id', $userId)->value('name');
    }
}
