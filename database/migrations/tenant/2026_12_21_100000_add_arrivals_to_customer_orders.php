<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Goods are set aside per order line as they come in, not per order after a click: `ready_quantity` (in the line's
     * unit) and `ready_base_quantity` (the same in the base unit, what stock is compared with) say how much of the line is
     * waiting for the customer. Each arrival is kept in `customer_order_arrivals` with the document that brought the goods
     * in (the same short reference names as `stock_movements`), so that document can say which orders it served.
     *
     * Orders that were already ready have all their lines ready; orders that are done are filled in too so every line
     * reads the same way.
     */
    public function up(): void
    {
        Schema::table('customer_order_items', function (Blueprint $table) {
            $table->decimal('ready_quantity', 15, 3)->default(0)->after('base_quantity');
            $table->decimal('ready_base_quantity', 15, 3)->default(0)->after('ready_quantity');
        });

        Schema::create('customer_order_arrivals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_order_item_id')->constrained('customer_order_items')->cascadeOnDelete();
            $table->decimal('quantity', 15, 3);
            $table->string('reference_type', 40)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['reference_type', 'reference_id']);
        });

        DB::table('customer_order_items')
            ->whereIn('customer_order_id', DB::table('customer_orders')->whereIn('status', ['ready', 'completed'])->select('id'))
            ->update(['ready_quantity' => DB::raw('quantity'), 'ready_base_quantity' => DB::raw('base_quantity')]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('customer_order_arrivals');

        Schema::table('customer_order_items', function (Blueprint $table) {
            $table->dropColumn(['ready_quantity', 'ready_base_quantity']);
        });
    }
};
