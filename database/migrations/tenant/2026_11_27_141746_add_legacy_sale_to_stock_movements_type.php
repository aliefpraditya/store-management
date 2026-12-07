<?php

use App\Services\StockMovementTypeColumn;
use Illuminate\Database\Migrations\Migration;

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
        app(StockMovementTypeColumn::class)->addTypes([self::LEGACY_SALE_TYPE]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        app(StockMovementTypeColumn::class)->removeTypes([self::LEGACY_SALE_TYPE]);
    }
};
