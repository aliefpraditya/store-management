<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A draft nota may be saved before its quantities and prices are known; NULL means "not filled in yet" (a price of 0 is a
     * free line), and confirming the nota refuses it while any line is still empty.
     */
    public function up(): void
    {
        Schema::table('purchase_items', function (Blueprint $table) {
            $table->decimal('quantity', 15, 3)->nullable()->change();
            $table->decimal('base_quantity', 15, 3)->nullable()->change();
            $table->decimal('unit_cost', 15, 2)->nullable()->change();
            $table->decimal('base_unit_cost', 15, 4)->nullable()->change();
            $table->decimal('subtotal', 15, 2)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('purchase_items')->whereNull('quantity')->update(['quantity' => 0, 'base_quantity' => 0]);
        DB::table('purchase_items')->whereNull('unit_cost')->update(['unit_cost' => 0, 'base_unit_cost' => 0]);
        DB::table('purchase_items')->whereNull('subtotal')->update(['subtotal' => 0]);

        Schema::table('purchase_items', function (Blueprint $table) {
            $table->decimal('quantity', 15, 3)->nullable(false)->change();
            $table->decimal('base_quantity', 15, 3)->nullable(false)->change();
            $table->decimal('unit_cost', 15, 2)->nullable(false)->change();
            $table->decimal('base_unit_cost', 15, 4)->nullable(false)->change();
            $table->decimal('subtotal', 15, 2)->nullable(false)->change();
        });
    }
};
