<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LEGACY_SALE_TYPE = 'legacy_sale';

    /**
     * Run the migrations.
     *
     * `legacy_sale` is the stock the old system sold between a product's opname and the go-live: one movement per
     * product, so the ledger shows where that part of the shelf went and a second run can tell it was already applied.
     * It is added to the types the column has now instead of replacing the list: a store database may already hold types
     * from another branch (stock transfers), and rows that use them must stay valid.
     */
    public function up(): void
    {
        $this->setTypes([...$this->currentTypes(), self::LEGACY_SALE_TYPE]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->setTypes(array_diff($this->currentTypes(), [self::LEGACY_SALE_TYPE]));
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
