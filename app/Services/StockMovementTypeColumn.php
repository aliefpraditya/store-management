<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The movement types `stock_movements.type` accepts. Several migrations each add their own types, and a store database
 * may have run any of them before the others, so every migration adds to the list the column has now instead of
 * rewriting a fixed list (which would drop the types the other migrations added, and fail while rows still use them).
 */
class StockMovementTypeColumn
{
    /**
     * @return list<string>
     */
    public function currentTypes(): array
    {
        $definition = DB::selectOne("SHOW COLUMNS FROM stock_movements LIKE 'type'")->Type;

        preg_match_all("/'([^']+)'/", $definition, $matches);

        return $matches[1];
    }

    /**
     * @param  list<string>  $types
     */
    public function addTypes(array $types): void
    {
        $this->replaceWith([...$this->currentTypes(), ...$types]);
    }

    /**
     * @param  list<string>  $types
     *
     * @throws RuntimeException when a movement still uses one of the types, since the column could not hold that row
     */
    public function removeTypes(array $types): void
    {
        $typesInUse = DB::table('stock_movements')->whereIn('type', $types)->distinct()->pluck('type');

        if ($typesInUse->isNotEmpty()) {
            throw new RuntimeException('Cannot remove the stock movement types still in use: '.$typesInUse->implode(', ').'.');
        }

        $this->replaceWith(array_diff($this->currentTypes(), $types));
    }

    /**
     * @param  array<int, string>  $types
     */
    private function replaceWith(array $types): void
    {
        $quotedTypes = implode(', ', array_map(fn (string $type): string => "'{$type}'", array_values(array_unique($types))));

        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM({$quotedTypes}) NOT NULL");
    }
}
