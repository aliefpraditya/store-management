<?php

namespace App\Services;

/**
 * Builds the pattern of a "contains" or "starts with" search. A typed `%` or `_` is part of what the person is looking
 * for, not a wildcard, so it is escaped before the wildcards are put around the term.
 */
final class LikePattern
{
    public static function contains(?string $term): string
    {
        return '%'.addcslashes((string) $term, '%_\\').'%';
    }

    public static function startsWith(?string $term): string
    {
        return addcslashes((string) $term, '%_\\').'%';
    }
}
