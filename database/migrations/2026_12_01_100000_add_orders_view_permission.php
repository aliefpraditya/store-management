<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The order history (Riwayat Inden) is a menu of its own, so it has a permission of its own, given to the Admin Toko.
     * A store can hand it to other roles by editing them.
     */
    private const NAME = 'orders.view';

    public function up(): void
    {
        $now = now();

        DB::table('permissions')->insert(['name' => self::NAME, 'label' => 'Lihat riwayat inden semua kasir', 'group' => 'Penjualan', 'created_at' => $now, 'updated_at' => $now]);

        $adminRoleId = DB::table('roles')->where('name', 'admin')->value('id');

        if ($adminRoleId === null) {
            return;
        }

        DB::table('role_permissions')->insert(['role_id' => $adminRoleId, 'permission_id' => DB::table('permissions')->where('name', self::NAME)->value('id')]);
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', self::NAME)->delete();
    }
};
