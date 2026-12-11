<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Left over from plans the app never built (offline sync, cancelled-cart log, estimated prices, the old system's
     * receipt number) or from a first design: nothing in the app writes or reads them.
     */
    public function up(): void
    {
        Schema::dropIfExists('sale_cancellations');

        Schema::table('sales', function (Blueprint $table) {
            $table->dropColumn(['legacy_number', 'is_price_estimated']);
        });

        Schema::table('registers', function (Blueprint $table) {
            $table->dropColumn('last_sale_sequence');
        });

        Schema::table('cash_shifts', function (Blueprint $table) {
            $table->dropColumn('client_uuid');
        });
    }

    public function down(): void
    {
        Schema::table('cash_shifts', function (Blueprint $table) {
            $table->uuid('client_uuid')->nullable()->unique()->after('id');
        });

        Schema::table('registers', function (Blueprint $table) {
            $table->unsignedInteger('last_sale_sequence')->default(0);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->string('legacy_number')->nullable();
            $table->boolean('is_price_estimated')->default(false);
        });

        Schema::create('sale_cancellations', function (Blueprint $table) {
            $table->id();
            $table->uuid('client_uuid')->unique();
            $table->foreignId('register_id')->constrained();
            $table->foreignId('cash_shift_id')->constrained();
            $table->unsignedBigInteger('cashier_id');
            $table->string('cashier_name');
            $table->dateTime('cancelled_at');
            $table->unsignedInteger('item_count');
            $table->decimal('total', 15, 2);
            $table->string('reason')->nullable();
            $table->json('items_snapshot');
            $table->timestamps();
        });
    }
};
