<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A modal taken over from the sending store on a transfer is a price change of its own source. */
    public function up(): void
    {
        Schema::table('price_histories', function (Blueprint $table) {
            $table->enum('source', ['manual', 'goods_receipt', 'recalculation', 'import', 'migration', 'stock_transfer'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('price_histories', function (Blueprint $table) {
            $table->enum('source', ['manual', 'goods_receipt', 'recalculation', 'import', 'migration'])->change();
        });
    }
};
