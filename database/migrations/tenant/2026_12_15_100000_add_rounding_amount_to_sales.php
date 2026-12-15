<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * What the store's receipt rounding added to the total of a sale (total minus the sum of its lines). It is kept
     * apart because the receipt does not print it, and the sales report counts it as profit. Sales made before the
     * rounding existed keep 0.
     */
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->decimal('rounding_amount', 15, 2)->default(0)->after('discount_total');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn('rounding_amount');
        });
    }
};
