<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Goods of a receipt line that the customer already took at the store, recorded on the delivery note made for the
     * rest. They are kept apart from `delivery_note_items` so the note, its print and its delivery result only carry what
     * is really delivered.
     */
    public function up(): void
    {
        Schema::create('delivery_note_taken_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('delivery_note_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained();
            $table->decimal('quantity', 15, 3);
            $table->timestamps();

            $table->unique(['delivery_note_id', 'sale_item_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_note_taken_items');
    }
};
