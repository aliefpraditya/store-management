<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A container's bill is no longer shared over the lines that left their freight blank: what the lines do not carry is booked
     * as an expense when the shipment departs, so no line needs to remember that its freight was a share.
     */
    public function up(): void
    {
        Schema::table('shipment_lines', function (Blueprint $table) {
            $table->dropColumn('is_freight_split');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('shipment_lines', function (Blueprint $table) {
            $table->boolean('is_freight_split')->default(false)->after('freight_cost');
        });
    }
};
