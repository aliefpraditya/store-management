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
     * An order is collected in parts: every pickup is its own receipt, so the link moves from the order (`sale_id`, one
     * receipt) to the receipt (`sales.customer_order_id`, any number of receipts). `collected_quantity` says how much of a
     * line the customer already took, in the line's unit and in the base unit; `ready_quantity` then only counts what is
     * set aside and not yet taken. `deposit_used` is how much of the deposit the pickups have already used, so the deposit
     * is spent in order and only what is left is given back when the order is cancelled.
     *
     * Orders that were already completed were collected in one piece: every line taken, the whole deposit used.
     */
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('customer_order_id')->nullable()->after('fulfillment')->constrained('customer_orders');
        });

        DB::table('sales')
            ->join('customer_orders', 'customer_orders.sale_id', '=', 'sales.id')
            ->update(['sales.customer_order_id' => DB::raw('customer_orders.id')]);

        Schema::table('customer_orders', function (Blueprint $table) {
            $table->decimal('deposit_used', 15, 2)->default(0)->after('total');
        });

        Schema::table('customer_order_items', function (Blueprint $table) {
            $table->decimal('collected_quantity', 15, 3)->default(0)->after('ready_base_quantity');
            $table->decimal('collected_base_quantity', 15, 3)->default(0)->after('collected_quantity');
        });

        $completedOrderIds = DB::table('customer_orders')->where('status', 'completed')->select('id');

        DB::table('customer_order_items')
            ->whereIn('customer_order_id', $completedOrderIds)
            ->update([
                'collected_quantity' => DB::raw('quantity'),
                'collected_base_quantity' => DB::raw('base_quantity'),
                'ready_quantity' => 0,
                'ready_base_quantity' => 0,
            ]);

        DB::table('customer_orders')
            ->where('status', 'completed')
            ->update(['deposit_used' => DB::raw("(select coalesce(sum(amount), 0) from customer_order_payments where customer_order_payments.customer_order_id = customer_orders.id and customer_order_payments.kind = 'deposit')")]);

        Schema::table('customer_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sale_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('customer_orders', function (Blueprint $table) {
            $table->foreignId('sale_id')->nullable()->after('origin_sale_id')->constrained('sales');
        });

        DB::table('customer_orders')
            ->join('sales', 'sales.customer_order_id', '=', 'customer_orders.id')
            ->update(['customer_orders.sale_id' => DB::raw('sales.id')]);

        Schema::table('customer_order_items', function (Blueprint $table) {
            $table->dropColumn(['collected_quantity', 'collected_base_quantity']);
        });

        Schema::table('customer_orders', function (Blueprint $table) {
            $table->dropColumn('deposit_used');
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_order_id');
        });
    }
};
