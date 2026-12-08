<?php

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductUnit;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const OLD_NAME = 'Cat Campur';

    /**
     * Run the migrations.
     *
     * The tinting category is no longer called Cat Campur. A store that has it keeps its items: the category is renamed, or, when
     * the store already made one under the new name, the items move into that one and the old one goes. Whatever sits in the
     * category is then put out of sale (units not sellable, no cashier default, no sealed pack), because items saved before the
     * category existed could still be sold directly. A store without the old category gets the new one.
     */
    public function up(): void
    {
        DB::transaction(function (): void {
            $oldCategory = Category::query()->where('name', self::OLD_NAME)->first();
            $newCategory = Category::query()->where('name', Category::TINTING_NAME)->where('id', '!=', $oldCategory?->id)->first();

            if ($oldCategory !== null && $newCategory === null) {
                $oldCategory->update(['name' => Category::TINTING_NAME]);
                $newCategory = $oldCategory;
            } elseif ($oldCategory !== null) {
                Product::query()->where('category_id', $oldCategory->id)->update(['category_id' => $newCategory->id]);
                $oldCategory->delete();
            }

            $newCategory ??= Category::query()->create(['name' => Category::TINTING_NAME]);

            ProductUnit::query()
                ->whereIn('product_id', Product::query()->where('category_id', $newCategory->id)->select('id'))
                ->update(['is_sellable' => false, 'is_default_sale' => false, 'is_sealed_pack' => false]);
        });
    }

    /**
     * Reverse the migrations. Units already put out of sale stay that way, so only the name goes back.
     */
    public function down(): void
    {
        Category::query()->where('name', Category::TINTING_NAME)->update(['name' => self::OLD_NAME]);
    }
};
