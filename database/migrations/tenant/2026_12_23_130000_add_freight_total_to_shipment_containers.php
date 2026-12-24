<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The carrier bills a container as a whole, so the packing list can carry that bill (`freight_total`) next to the price per
     * line. The lines hold the freight that goes into the cost of the goods, so nothing downstream reads the container's total.
     * (`is_freight_split` was added here for sharing the bill over the lines and is dropped again by a later migration.)
     */
    public function up(): void
    {
        Schema::table('shipment_containers', function (Blueprint $table) {
            $table->decimal('freight_total', 15, 2)->nullable()->after('number');
        });

        Schema::table('shipment_lines', function (Blueprint $table) {
            $table->boolean('is_freight_split')->default(false)->after('freight_cost');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shipment_lines', function (Blueprint $table) {
            $table->dropColumn('is_freight_split');
        });

        Schema::table('shipment_containers', function (Blueprint $table) {
            $table->dropColumn('freight_total');
        });
    }
};
