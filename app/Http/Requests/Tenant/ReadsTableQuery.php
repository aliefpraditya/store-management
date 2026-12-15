<?php

namespace App\Http\Requests\Tenant;

use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * For a report screen whose tables are turned from the address (page, size, order): anything that is not a positive
 * whole number is the first page, and a value that is not one of the options is the first option, so a hand-typed
 * address never ends in an error page.
 */
trait ReadsTableQuery
{
    private const SEARCH_MAX_LENGTH = 100;

    /**
     * The words typed in a search box, cut to a length a name or SKU can have.
     */
    public function search(): string
    {
        $term = $this->query('search');

        return is_string($term) ? Str::limit(trim($term), self::SEARCH_MAX_LENGTH, '') : '';
    }

    protected function positiveInteger(string $key): int
    {
        return max(filter_var($this->query($key), FILTER_VALIDATE_INT) ?: 1, 1);
    }

    protected function positiveIntegerOrNull(string $key): ?int
    {
        return filter_var($this->query($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null;
    }

    /**
     * A day before today read from the address, or `null` for now: a value that is not a real day, and today or a day to come
     * (the ledger and the layers have no past of those yet), mean now.
     */
    protected function pastDayOrNull(string $key): ?CarbonImmutable
    {
        $value = $this->query($key);

        if (! is_string($value) || ! CarbonImmutable::hasFormat($value, 'Y-m-d')) {
            return null;
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        // hasFormat lets a day that does not exist roll over (2026-02-30 becomes 2 March), so the day must read back the same.
        return $day->format('Y-m-d') === $value && $day->isBefore(CarbonImmutable::today()) ? $day : null;
    }

    /**
     * @param  list<int|string>  $options
     */
    protected function optionOrFirst(string $key, array $options): int|string
    {
        $value = $this->query($key);

        foreach ($options as $option) {
            if ((string) $option === $value) {
                return $option;
            }
        }

        return $options[0];
    }

    /**
     * The order a table is listed in: the address says so, or else the columns in `$ascendingFirst` (the names) run A to Z
     * and every other column (the figures, the dates) biggest or newest first.
     *
     * @param  list<string>  $ascendingFirst
     * @return 'asc'|'desc'
     */
    protected function directionOf(string $key, string $sort, array $ascendingFirst = ['name']): string
    {
        $direction = $this->query($key);

        if (in_array($direction, ['asc', 'desc'], true)) {
            return $direction;
        }

        return in_array($sort, $ascendingFirst, true) ? 'asc' : 'desc';
    }
}
