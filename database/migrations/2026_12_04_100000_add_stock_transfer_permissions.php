<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Transfers between stores are a menu of their own (Transfer Stok), so they have permissions of their own. Sending and
     * cancelling goes to the Admin Toko; receiving goes to the Admin Toko and the Petugas Gudang, who unpack the goods. A
     * store can hand either to other roles by editing them.
     *
     * @var array<string, array{label: string, roles: list<string>}>
     */
    private const PERMISSIONS = [
        'stock_transfers.manage' => ['label' => 'Transfer stok antar toko: kirim dan batalkan', 'roles' => ['admin']],
        'stock_transfers.receive' => ['label' => 'Transfer stok antar toko: terima barang masuk', 'roles' => ['admin', 'warehouse']],
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::PERMISSIONS as $name => $permission) {
            DB::table('permissions')->insert(['name' => $name, 'label' => $permission['label'], 'group' => 'Barang & Stok', 'created_at' => $now, 'updated_at' => $now]);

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
