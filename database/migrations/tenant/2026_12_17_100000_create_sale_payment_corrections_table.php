<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per change of the method a receipt was paid with (the cashier picked the wrong one). The payment itself keeps
     * only its current method, so this is where who changed it, from what, and why is kept. `corrected_by` is a central user
     * id (no foreign key across databases); `reference_was` is the transfer or card reference a payment moved to cash gave up.
     */
    public function up(): void
    {
        Schema::create('sale_payment_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained();
            $table->foreignId('sale_payment_id')->constrained();
            $table->string('from_method', 20);
            $table->string('to_method', 20);
            $table->decimal('amount', 15, 2);
            $table->string('reference_was')->nullable();
            $table->string('reason');
            $table->unsignedBigInteger('corrected_by');
            $table->string('corrected_by_name');
            $table->timestamps();

            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_payment_corrections');
    }
};
