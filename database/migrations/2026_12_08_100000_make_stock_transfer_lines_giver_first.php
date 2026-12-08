<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const WITHDRAWN_REASON = 'Cara meminta barang diganti: barang kini dipilih dari daftar barang toko yang dimintai. Buat permintaan baru.';

    /**
     * A request line now names the giver's own product, picked from the giver's catalog, and the requester pairs it with its
     * own product only when the goods arrive. The line therefore keeps the giver's barcode, so the requester's receiving form
     * can suggest the product it already has under that barcode.
     *
     * Requests that were made the old way (the requester's own product, the giver not yet paired) and have not sent anything
     * are withdrawn: they have no giver's product to prepare. A transfer that was already sent, or whose send stopped halfway,
     * is left alone and finishes as before.
     */
    public function up(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->string('from_barcode')->nullable()->after('from_name');
        });

        DB::table('stock_transfers')
            ->whereIn('status', ['requested', 'prepared'])
            ->whereNull('pending_action')
            ->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancel_reason' => self::WITHDRAWN_REASON]);
    }

    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn('from_barcode');
        });
    }
};
