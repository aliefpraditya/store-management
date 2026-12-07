<?php

use App\Services\PriceHistoryBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The history of the purchase and selling price of every unit, append-only.
     *
     * The goods receipt migration of the purchasing work creates this same table, so the shape here is the same as there, with one
     * more column, `unit_code`, a copy that keeps a row readable once its unit is removed. Whichever migration comes first
     * creates the table; this one only adds the column to a table that is already there. The price changes the audit trail
     * recorded so far are copied in only into a table made here: a table that came from the goods receipts holds receipts, whose
     * cost changes the audit trail has too, and copying those would count them twice.
     */
    public function up(): void
    {
        if (Schema::hasTable('price_histories')) {
            $this->addUnitCodeColumn();

            return;
        }

        Schema::create('price_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained();
            $table->foreignId('product_unit_id')->nullable()->constrained();
            $table->string('unit_code')->nullable();
            $table->enum('type', ['purchase', 'selling']);
            $table->decimal('old_value', 15, 2);
            $table->decimal('new_value', 15, 2);
            $table->enum('source', ['manual', 'goods_receipt', 'recalculation', 'import', 'migration']);
            $table->string('reference_type', 50)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['product_id', 'type', 'created_at']);
        });

        app(PriceHistoryBackfill::class)->run();
    }

    private function addUnitCodeColumn(): void
    {
        if (Schema::hasColumn('price_histories', 'unit_code')) {
            return;
        }

        Schema::table('price_histories', function (Blueprint $table) {
            $table->string('unit_code')->nullable()->after('product_unit_id');
        });
    }

    /**
     * With the goods receipts in the store the table is theirs too, so only the column made here goes.
     */
    public function down(): void
    {
        if (Schema::hasTable('goods_receipts')) {
            Schema::table('price_histories', function (Blueprint $table) {
                $table->dropColumn('unit_code');
            });

            return;
        }

        Schema::dropIfExists('price_histories');
    }
};
