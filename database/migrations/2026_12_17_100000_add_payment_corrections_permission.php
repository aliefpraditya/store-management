<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The tool that changes the payment method of a receipt is a menu of its own, so it has a permission of its own. No
     * role gets it here: a Super Admin holds every permission already, and may hand it to a role under Peran & Izin.
     */
    private const NAME = 'payment_corrections.manage';

    public function up(): void
    {
        $now = now();

        DB::table('permissions')->insert([
            'name' => self::NAME,
            'label' => 'Alat: ganti metode bayar nota yang salah dipilih',
            'group' => 'Alat',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', self::NAME)->delete();
    }
};
