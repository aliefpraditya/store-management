<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A carrier brings goods by container or over land (`carriers.type`), which only changes the wording and whether a vessel is
     * asked for. The number of a load (container number, truck plate) is often not known yet, so `shipment_containers.number` may
     * be empty; a shipment then has at most one load without a number.
     */
    public function up(): void
    {
        Schema::table('carriers', function (Blueprint $table) {
            $table->enum('type', ['container', 'land'])->default('container')->after('name');
        });

        Schema::table('shipment_containers', function (Blueprint $table) {
            $table->string('number', 50)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('shipment_containers')->whereNull('number')->update(['number' => DB::raw("concat('MUATAN-', id)")]);

        Schema::table('shipment_containers', function (Blueprint $table) {
            $table->string('number', 50)->nullable(false)->change();
        });

        Schema::table('carriers', function (Blueprint $table) {
            $table->dropColumn('type');
        });
    }
};
