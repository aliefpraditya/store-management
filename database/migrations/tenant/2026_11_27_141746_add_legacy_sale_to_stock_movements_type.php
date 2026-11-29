<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const TYPES = ['opening_balance', 'sale', 'sale_void', 'sale_return', 'opname_adjustment'];

    /**
     * Run the migrations.
     *
     * `legacy_sale` is the stock the old system sold between a product's opname and the go-live: one movement per
     * product, so the ledger shows where that part of the shelf went and a second run can tell it was already applied.
     */
    public function up(): void
    {
        DB::statement('ALTER TABLE stock_movements MODIFY type ENUM('.$this->quoted([...self::TYPES, 'legacy_sale']).') NOT NULL');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::statement('ALTER TABLE stock_movements MODIFY type ENUM('.$this->quoted(self::TYPES).') NOT NULL');
    }

    /**
     * @param  list<string>  $types
     */
    private function quoted(array $types): string
    {
        return implode(', ', array_map(fn (string $type): string => "'{$type}'", $types));
    }
};
