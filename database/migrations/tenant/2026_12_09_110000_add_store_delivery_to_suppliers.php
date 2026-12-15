<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A supplier whose goods need no carrier: the supplier delivers them or the store collects them itself (usually one in the
     * store's city). A new purchase from it starts with "Armada toko" ticked.
     */
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->boolean('is_delivered_by_store')->default(false)->after('city');
        });
    }

    public function down(): void
    {
        Schema::table('suppliers', function (Blueprint $table) {
            $table->dropColumn('is_delivered_by_store');
        });
    }
};
