<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const PERMISSION = 'purchases.pay';

    /**
     * Paying is no longer part of confirming a purchase: it is its own step ("Tandai Dibayar") that can come later, so the
     * permission that guards it is named for what it does now. Who holds it does not change.
     */
    public function up(): void
    {
        DB::table('permissions')->where('name', self::PERMISSION)->update(['label' => 'Tandai nota pembelian dibayar', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('permissions')->where('name', self::PERMISSION)->update(['label' => 'Bayar nota pembelian (konfirmasi & bayar)', 'updated_at' => now()]);
    }
};
