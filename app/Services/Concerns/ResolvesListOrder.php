<?php

namespace App\Services\Concerns;

/**
 * For a list whose column headings sort it: what the address asks for is checked against the columns the list can be
 * ordered by, so a hand-typed or stale address falls back to the list's own order instead of an error or a raw column name
 * reaching the query.
 */
trait ResolvesListOrder
{
    /**
     * @param  array<string, 'asc'|'desc'>  $columns  the sortable columns, each with the direction it starts in (text A to Z, figures biggest first)
     * @param  string  $defaultSort  one of the columns, used when the address names none that is known
     * @return array{sort: string, direction: 'asc'|'desc'}
     */
    private function resolveListOrder(array $columns, string $defaultSort, mixed $sort, mixed $direction): array
    {
        $resolvedSort = is_string($sort) && array_key_exists($sort, $columns) ? $sort : $defaultSort;

        return [
            'sort' => $resolvedSort,
            'direction' => in_array($direction, ['asc', 'desc'], true) ? $direction : $columns[$resolvedSort],
        ];
    }
}
