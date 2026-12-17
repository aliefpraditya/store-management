<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The stock an item had when it was added to the opname was written but never read: the screen and posting both
     * work from the live stock, and the stock it was posted against is kept in `system_quantity_at_posting`.
     */
    public function up(): void
    {
        Schema::table('stock_opname_items', function (Blueprint $table) {
            $table->dropColumn('snapshot_quantity');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('stock_opname_items', function (Blueprint $table) {
            $table->decimal('snapshot_quantity', 15, 3)->default(0)->after('product_id');
        });
    }
};
