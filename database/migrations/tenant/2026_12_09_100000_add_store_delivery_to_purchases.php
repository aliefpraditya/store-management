<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A purchase from a supplier in the store's own city is delivered by the store itself (`purchases.is_delivered_by_store`),
     * so no carrier is involved. Once such a purchase is confirmed it goes straight to the warehouse's queue as a shipment
     * that has no carrier, which is why `shipments.carrier_id` may be empty.
     */
    public function up(): void
    {
        Schema::table('purchases', function (Blueprint $table) {
            $table->boolean('is_delivered_by_store')->default(false)->after('carrier_id');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->unsignedBigInteger('carrier_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('shipments', function (Blueprint $table) {
            $table->unsignedBigInteger('carrier_id')->nullable(false)->change();
        });

        Schema::table('purchases', function (Blueprint $table) {
            $table->dropColumn('is_delivered_by_store');
        });
    }
};
