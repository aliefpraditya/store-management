<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A tinted paint is one receipt line: the base is the line itself and `color_code` marks it as tinted. The colorants
     * the machine mixed in are `sale_item_components`: they only take stock and add to the line's cost, they have no price.
     */
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->string('color_code', 30)->nullable()->after('is_manual_price');
            $table->string('color_name', 100)->nullable()->after('color_code');

            $table->index('color_code');
        });

        Schema::create('sale_item_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('product_unit_id')->constrained();
            $table->string('product_name');
            $table->string('unit_name');
            $table->decimal('quantity', 15, 3);
            $table->decimal('conversion_snapshot', 15, 3);
            $table->decimal('base_quantity', 15, 3);
            $table->decimal('cost_total', 15, 2)->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sale_item_components');

        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropIndex(['color_code']);
            $table->dropColumn(['color_code', 'color_name']);
        });
    }
};
