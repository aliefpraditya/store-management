<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The tinting templates are a menu of their own (Template Tinting), so they have a permission of their own, given to the
     * Admin Toko. A store can hand it to other roles by editing them.
     */
    private const NAME = 'tinting_templates.manage';

    public function up(): void
    {
        $now = now();

        DB::table('permissions')->insert(['name' => self::NAME, 'label' => 'Lihat dan hapus template tinting', 'group' => 'Barang & Stok', 'created_at' => $now, 'updated_at' => $now]);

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
