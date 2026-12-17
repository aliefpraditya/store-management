<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A day the system closed by itself (no shift was opened on it) has no admin to name; NULL in `closed_by` means that.
     */
    public function up(): void
    {
        Schema::table('daily_closings', function (Blueprint $table) {
            $table->unsignedBigInteger('closed_by')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('daily_closings')->whereNull('closed_by')->update(['closed_by' => 0]);

        Schema::table('daily_closings', function (Blueprint $table) {
            $table->unsignedBigInteger('closed_by')->nullable(false)->change();
        });
    }
};
