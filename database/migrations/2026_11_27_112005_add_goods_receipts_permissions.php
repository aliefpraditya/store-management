<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The warehouse receiving menu has a permission of its own, and approving a receipt (which puts the goods on the shelf) is a
     * second one. The Admin Toko gets both; the Petugas Gudang gets the menu only, so the one who checks the goods is not the
     * one who approves them. A store can give approving to another role, such as a warehouse admin, by editing it.
     *
     * @var array<string, array{label: string, roles: list<string>}>
     */
    private const PERMISSIONS = [
        'goods_receipts.manage' => ['label' => 'Kelola penerimaan gudang (cek barang per container, ajukan, batalkan)', 'roles' => ['admin', 'warehouse']],
        'goods_receipts.approve' => ['label' => 'Setujui penerimaan gudang (barang masuk stok, batalkan yang sudah disetujui)', 'roles' => ['admin']],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $name => $permission) {
            DB::table('permissions')->insert(['name' => $name, 'label' => $permission['label'], 'group' => 'Pembelian', 'created_at' => $now, 'updated_at' => $now]);

            $permissionId = DB::table('permissions')->where('name', $name)->value('id');

            foreach ($permission['roles'] as $roleName) {
                $roleId = DB::table('roles')->where('name', $roleName)->value('id');

                if ($roleId !== null) {
                    DB::table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => $permissionId]);
                }
            }
        }
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->delete();
    }
};
