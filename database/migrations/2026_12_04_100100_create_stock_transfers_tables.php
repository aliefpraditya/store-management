<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A transfer involves two stores, so its document lives in the central database; the stock itself moves in each
     * store's own database. The product columns point into those store databases, so they carry no foreign key.
     */
    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('number')->unique();
            $table->uuid('client_uuid')->unique();
            $table->foreignId('from_store_id')->constrained('stores');
            $table->foreignId('to_store_id')->constrained('stores');
            $table->enum('status', ['draft', 'sent', 'received', 'cancelled'])->default('draft');
            $table->enum('pending_action', ['send', 'receive', 'cancel'])->nullable();
            $table->boolean('has_variance')->default(false);
            $table->dateTime('sent_at')->nullable();
            $table->unsignedBigInteger('sent_by');
            $table->dateTime('received_at')->nullable();
            $table->unsignedBigInteger('received_by')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['from_store_id', 'status']);
            $table->index(['to_store_id', 'status']);
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('from_product_id');
            $table->string('from_sku');
            $table->string('from_name');
            $table->string('base_unit_code');
            $table->string('entered_unit_code');
            $table->decimal('entered_quantity', 15, 3);
            $table->decimal('conversion_snapshot', 15, 3);
            $table->decimal('sent_quantity', 15, 3);
            $table->unsignedInteger('sent_packs')->default(0);
            $table->decimal('selling_price', 15, 2)->nullable();
            $table->string('selling_price_unit_code')->nullable();
            $table->unsignedBigInteger('to_product_id')->nullable();
            $table->string('to_sku')->nullable();
            $table->string('to_name')->nullable();
            $table->decimal('received_quantity', 15, 3)->nullable();
            $table->unsignedInteger('received_packs')->nullable();
            $table->string('variance_note')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_transfer_sequences', function (Blueprint $table) {
            $table->foreignId('store_id')->constrained();
            $table->char('period', 4);
            $table->unsignedInteger('last_number')->default(0);

            $table->primary(['store_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_sequences');
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
    }
};
