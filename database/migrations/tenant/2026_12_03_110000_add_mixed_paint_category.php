<?php

use App\Models\Category;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The category of what a tinted paint is made of (bases and colorants), which is not sold on its own. Made here so a store
     * that exists and a store that is provisioned later both have it. Safe to run on a store that already has a category of
     * that name: it is left alone.
     */
    public function up(): void
    {
        Category::query()->firstOrCreate(['name' => Category::MIXED_PAINT_NAME]);
    }

    /**
     * Reverse the migrations. Items may already be in the category, so nothing is removed.
     */
    public function down(): void {}
};
