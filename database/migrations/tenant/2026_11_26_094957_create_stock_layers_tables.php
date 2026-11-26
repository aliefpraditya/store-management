<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * FIFO costing. A layer is one lot of a product in one warehouse with what it cost per base unit: the purchase price and the
     * freight apart (`purchase_cost`, `freight_cost`) and their sum (`unit_cost`). Goods go out of the oldest layer first, and
     * every take (or put-back) is written down as an allocation, so the cost of a sale and the way back of a void or return can
     * be traced. A movement of the stock ledger carries the cost it took or brought (`cost_total`), and a sale line remembers the
     * movement that took it out (`stock_movement_id`).
     */
    public function up(): void
    {
        Schema::create('stock_layers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->dateTime('entered_at');
            $table->decimal('original_quantity', 15, 3);
            $table->decimal('remaining_quantity', 15, 3);
            $table->decimal('purchase_cost', 15, 4);
            $table->decimal('freight_cost', 15, 4)->default(0);
            $table->decimal('unit_cost', 15, 4);
            $table->boolean('is_cost_estimated')->default(false);
            $table->foreignId('source_movement_id')->nullable()->constrained('stock_movements');
            $table->timestamps();

            $table->index(['product_id', 'warehouse_id', 'remaining_quantity', 'entered_at'], 'stock_layers_consumption_index');
        });

        Schema::create('stock_layer_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_layer_id')->constrained();
            $table->foreignId('stock_movement_id')->constrained();
            $table->enum('direction', ['consume', 'restore']);
            $table->decimal('quantity', 15, 3);
            $table->foreignId('restores_allocation_id')->nullable()->constrained('stock_layer_allocations');
            $table->timestamps();

            $table->index('stock_movement_id');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('cost_total', 15, 2)->nullable()->after('note');
            $table->boolean('is_cost_estimated')->default(false)->after('cost_total');
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('stock_movement_id')->nullable()->after('sale_id')->constrained('stock_movements');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_movement_id');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropColumn(['cost_total', 'is_cost_estimated']);
        });

        Schema::dropIfExists('stock_layer_allocations');
        Schema::dropIfExists('stock_layers');
    }
};
