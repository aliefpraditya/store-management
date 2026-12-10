<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The best sellers of the empty till count the completed receipts of one warehouse in the last days, and that runs on
     * every load of the till. Without `sold_at` in an index it reads every receipt the warehouse ever made.
     */
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->index(['warehouse_id', 'status', 'sold_at'], 'sales_warehouse_status_sold_at_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex('sales_warehouse_status_sold_at_index');
        });
    }
};
