<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The purchase report and the expense report are menus of their own, so each has a permission of its own, given to the
     * Admin Toko (purchase costs and running costs are what a store owner sees, not a cashier or a warehouse clerk). A store can
     * hand them to other roles by editing them.
     */
    private const PERMISSIONS = [
        'purchase_reports.view' => 'Lihat laporan pembelian (per supplier dan penerimaan)',
        'expense_reports.view' => 'Lihat laporan pengeluaran',
    ];

    public function up(): void
    {
        $now = now();
        $adminRoleId = DB::table('roles')->where('name', 'admin')->value('id');

        foreach (self::PERMISSIONS as $name => $label) {
            DB::table('permissions')->insert(['name' => $name, 'label' => $label, 'group' => 'Laporan & Pengaturan', 'created_at' => $now, 'updated_at' => $now]);

            if ($adminRoleId !== null) {
                DB::table('role_permissions')->insert(['role_id' => $adminRoleId, 'permission_id' => DB::table('permissions')->where('name', $name)->value('id')]);
            }
        }
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('name', array_keys(self::PERMISSIONS))->delete();
    }
};
