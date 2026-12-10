<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The stock reports ask, per product, whether and when it sold: with `sale_id` next to `product_id` that is read from
     * the index alone. The variance and dead stock loss figures filter the posted opnames by the day they were posted.
     */
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->index(['product_id', 'sale_id'], 'sale_items_product_sale_index');
        });

        Schema::table('stock_opnames', function (Blueprint $table) {
            $table->index(['status', 'posted_at'], 'stock_opnames_status_posted_at_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropIndex('sale_items_product_sale_index');
        });

        Schema::table('stock_opnames', function (Blueprint $table) {
            $table->dropIndex('stock_opnames_status_posted_at_index');
        });
    }
};
