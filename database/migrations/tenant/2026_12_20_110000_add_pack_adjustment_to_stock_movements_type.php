<?php

use App\Services\StockMovementTypeColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PACK_ADJUSTMENT_TYPE = 'pack_adjustment';

    /**
     * Run the migrations.
     *
     * Starting or stopping the count of whole sealed packs of a product moves no goods, only the pack count. It used to be
     * written as an `opname_adjustment` of quantity 0 with no document, which the stock history showed as an "Opname" nobody
     * could trace. Those rows are told apart by having no reference: an opname writes its own movements with one.
     */
    public function up(): void
    {
        app(StockMovementTypeColumn::class)->addTypes([self::PACK_ADJUSTMENT_TYPE]);

        DB::table('stock_movements')
            ->where('type', 'opname_adjustment')
            ->where('quantity', 0)
            ->where('pack_change', '!=', 0)
            ->whereNull('reference_type')
            ->update(['type' => self::PACK_ADJUSTMENT_TYPE]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('stock_movements')->where('type', self::PACK_ADJUSTMENT_TYPE)->update(['type' => 'opname_adjustment']);

        app(StockMovementTypeColumn::class)->removeTypes([self::PACK_ADJUSTMENT_TYPE]);
    }
};
