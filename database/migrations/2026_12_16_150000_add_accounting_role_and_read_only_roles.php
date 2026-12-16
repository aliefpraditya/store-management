<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every permission that opens a page to look at, and none that does something: no till, no voiding, no receiving COD
     * money, no paying purchases, no approving or posting. Several of these are named "manage" because the page of an
     * entry is gated by it; what the role may do on the page is stopped by `is_read_only`.
     *
     * @var list<string>
     */
    private const ACCOUNTING_PERMISSIONS = [
        'dashboard.view', 'products.manage', 'tinting_templates.manage', 'stock_opnames.count', 'stock_history.view',
        'suppliers.manage', 'carriers.manage', 'purchases.manage', 'shipments.manage', 'goods_receipts.manage',
        'stock_transfers.manage', 'stock_transfers.receive', 'sales.view', 'orders.view', 'delivery_notes.view',
        'returns.manage', 'shifts.review', 'expenses.manage', 'daily_closings.manage', 'reports.view',
        'purchase_reports.view', 'expense_reports.view', 'settings.manage',
    ];

    /**
     * A read-only role sees the pages its permissions open and downloads Excel files, but every request that would change
     * data is refused (see `BlockWritesForReadOnlyRole`). The Accounting role ships with it.
     */
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table) {
            $table->boolean('is_read_only')->default(false)->after('is_system');
        });

        $now = now();
        $roleId = DB::table('roles')->insertGetId(['name' => 'accounting', 'label' => 'Accounting', 'is_system' => true, 'is_read_only' => true, 'created_at' => $now, 'updated_at' => $now]);
        $permissionIds = DB::table('permissions')->whereIn('name', self::ACCOUNTING_PERMISSIONS)->pluck('id');

        DB::table('role_permissions')->insert($permissionIds->map(fn (int $permissionId): array => ['role_id' => $roleId, 'permission_id' => $permissionId])->all());
    }

    public function down(): void
    {
        DB::table('roles')->where('name', 'accounting')->delete();

        Schema::table('roles', function (Blueprint $table) {
            $table->dropColumn('is_read_only');
        });
    }
};
