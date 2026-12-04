<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const STATUSES_BEFORE = ['draft', 'sent', 'received', 'cancelled'];

    private const STATUSES_AFTER = ['requested', 'prepared', 'sent', 'received', 'cancelled', 'rejected'];

    /**
     * Permissions whose wording changes: whoever may receive now also asks for goods and prepares what is asked of the store.
     *
     * @var array<string, string>
     */
    private const PERMISSION_LABELS = [
        'stock_transfers.manage' => 'Transfer stok antar toko: kirim barang dan batalkan kiriman',
        'stock_transfers.receive' => 'Transfer stok antar toko: minta, siapkan, dan terima barang',
    ];

    /**
     * A transfer now starts as a request from the store that needs goods (`to_store_id`) to the store that has them
     * (`from_store_id`): requested, prepared by the giver, then sent and received as before. A request line holds the
     * requester's own product and quantity; the giver pairs it with its own product, so the giver's side of a line stays
     * empty until it is prepared, and a line the giver adds as a substitute has no requester side until it is received.
     */
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->enum('status', [...self::STATUSES_BEFORE, ...array_diff(self::STATUSES_AFTER, self::STATUSES_BEFORE)])->default('requested')->change();
        });

        // A send that stopped halfway is, in the new flow, a prepared transfer whose send step is pending.
        DB::table('stock_transfers')->where('status', 'draft')->update(['status' => 'prepared']);

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->enum('status', self::STATUSES_AFTER)->default('requested')->change();
            $table->unsignedBigInteger('sent_by')->nullable()->change();
            $table->dateTime('requested_at')->nullable()->after('has_variance');
            $table->unsignedBigInteger('requested_by')->nullable()->after('requested_at');
            $table->dateTime('prepared_at')->nullable()->after('requested_by');
            $table->unsignedBigInteger('prepared_by')->nullable()->after('prepared_at');
            $table->dateTime('rejected_at')->nullable()->after('cancel_reason');
            $table->unsignedBigInteger('rejected_by')->nullable()->after('rejected_at');
            $table->string('reject_reason')->nullable()->after('rejected_by');
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->unsignedBigInteger('from_product_id')->nullable()->change();
            $table->string('from_sku')->nullable()->change();
            $table->string('from_name')->nullable()->change();
            $table->string('entered_unit_code')->nullable()->change();
            $table->decimal('entered_quantity', 15, 3)->nullable()->change();
            $table->decimal('conversion_snapshot', 15, 3)->nullable()->change();
            $table->decimal('sent_quantity', 15, 3)->default(0)->change();
            $table->boolean('is_added')->default(false)->after('stock_transfer_id');
            $table->string('requested_unit_code')->nullable()->after('base_unit_code');
            $table->decimal('requested_quantity', 15, 3)->nullable()->after('requested_unit_code');
            $table->decimal('requested_base_quantity', 15, 3)->nullable()->after('requested_quantity');
        });

        foreach (self::PERMISSION_LABELS as $name => $label) {
            DB::table('permissions')->where('name', $name)->update(['label' => $label]);
        }
    }

    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn(['is_added', 'requested_unit_code', 'requested_quantity', 'requested_base_quantity']);
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropColumn(['requested_at', 'requested_by', 'prepared_at', 'prepared_by', 'rejected_at', 'rejected_by', 'reject_reason']);
        });
    }
};
