<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Seeing another store's items (with their cost) is more than managing one's own, so it has a permission of its own.
     * Only the Admin Toko gets it here.
     */
    private const NAME = 'products.copy_from_store';

    public function up(): void
    {
        $now = now();

        DB::table('permissions')->insert([
            'name' => self::NAME,
            'label' => 'Lihat dan salin barang toko lain (termasuk modal)',
            'group' => 'Barang & Stok',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $roleId = DB::table('roles')->where('name', 'admin')->value('id');

        if ($roleId !== null) {
            DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => DB::table('permissions')->where('name', self::NAME)->value('id')]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', self::NAME)->delete();
    }
};
