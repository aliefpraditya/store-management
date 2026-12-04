<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TRANSFER_TYPES = ['transfer_out', 'transfer_in', 'transfer_cancel'];

    /**
     * Run the migrations.
     *
     * The three transfer types are the two halves of a transfer between stores and the stock put back when a sent one is
     * cancelled. They are added to the types the column has now instead of replacing the list: a store database may already
     * hold types from another branch (goods receipts), and rows that use them must stay valid.
     */
    public function up(): void
    {
        $this->setTypes([...$this->currentTypes(), ...self::TRANSFER_TYPES]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->setTypes(array_diff($this->currentTypes(), self::TRANSFER_TYPES));
    }

    /**
     * @return list<string>
     */
    private function currentTypes(): array
    {
        $definition = DB::selectOne("SHOW COLUMNS FROM stock_movements LIKE 'type'")->Type;

        preg_match_all("/'([^']+)'/", $definition, $matches);

        return $matches[1];
    }

    /**
     * @param  array<int, string>  $types
     */
    private function setTypes(array $types): void
    {
        $quoted = implode(', ', array_map(fn (string $type): string => "'{$type}'", array_values(array_unique($types))));

        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM({$quoted}) NOT NULL");
    }
};
