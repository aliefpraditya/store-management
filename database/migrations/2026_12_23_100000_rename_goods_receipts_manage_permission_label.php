<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION = 'goods_receipts.manage';

    /**
     * The screens say "kontainer", so the label of the permission that guards them does too. Who holds it does not change.
     */
    public function up(): void
    {
        DB::table('permissions')->where('name', self::PERMISSION)->update(['label' => 'Kelola penerimaan gudang (cek barang per kontainer, ajukan, batalkan)', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', self::PERMISSION)->update(['label' => 'Kelola penerimaan gudang (cek barang per container, ajukan, batalkan)', 'updated_at' => now()]);
    }
};
