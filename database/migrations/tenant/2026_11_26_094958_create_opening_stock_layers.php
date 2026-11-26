<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Stock that is already on the shelves becomes one layer per product and warehouse, worth what the product's base unit
     * cost is today. It is only an estimate (`is_cost_estimated`), since no earlier purchase prices were kept, and it is
     * what the oldest sales draw from until it is used up.
     */
    public function up(): void
    {
        DB::statement(<<<'SQL'
            INSERT INTO stock_layers
                (product_id, warehouse_id, entered_at, original_quantity, remaining_quantity, purchase_cost, freight_cost, unit_cost, is_cost_estimated, created_at, updated_at)
            SELECT s.product_id, s.warehouse_id, COALESCE(s.updated_at, NOW()), s.quantity, s.quantity, p.cost_price, 0, p.cost_price, 1, NOW(), NOW()
            FROM stocks s
            JOIN products p ON p.id = s.product_id
            WHERE s.quantity > 0
        SQL);
    }

    public function down(): void
    {
        DB::table('stock_layers')->whereNull('source_movement_id')->delete();
    }
};
