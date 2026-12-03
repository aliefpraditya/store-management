<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A template is a mix the store sold before: one colour in one base and size, with the colorants it took. It keeps
     * `last_price` only as a suggestion, since the price always comes from the Nippon system. A unit that is deleted from
     * its item takes the template (or the colorant row) with it.
     */
    public function up(): void
    {
        Schema::create('tinting_templates', function (Blueprint $table) {
            $table->id();
            $table->string('color_code', 30);
            $table->string('color_name', 100);
            $table->foreignId('base_product_unit_id')->constrained('product_units')->cascadeOnDelete();
            $table->decimal('base_quantity', 15, 3);
            $table->decimal('last_price', 15, 2)->nullable();
            $table->timestamps();

            $table->unique(['color_code', 'base_product_unit_id', 'base_quantity'], 'tinting_templates_mix_unique');
        });

        Schema::create('tinting_template_components', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tinting_template_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_unit_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 15, 3);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tinting_template_components');
        Schema::dropIfExists('tinting_templates');
    }
};
