<?php

use App\Services\StockMovementTypeColumn;
use Illuminate\Database\Migrations\Migration;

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
        app(StockMovementTypeColumn::class)->addTypes(self::TRANSFER_TYPES);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        app(StockMovementTypeColumn::class)->removeTypes(self::TRANSFER_TYPES);
    }
};
