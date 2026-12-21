<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A shipment whose containers have all been received stayed "Dikirim" for good, because only the purchases followed the
     * receiving. It is now `received` too. Shipments already in that state are moved over: a shipped one whose every container
     * has an approved receipt.
     */
    public function up(): void
    {
        DB::statement("ALTER TABLE shipments MODIFY status ENUM('draft', 'shipped', 'received', 'cancelled') NOT NULL DEFAULT 'draft'");

        DB::statement(<<<'SQL'
            UPDATE shipments SET status = 'received'
            WHERE status = 'shipped'
              AND EXISTS (SELECT 1 FROM shipment_containers WHERE shipment_containers.shipment_id = shipments.id)
              AND NOT EXISTS (
                  SELECT 1 FROM shipment_containers
                  WHERE shipment_containers.shipment_id = shipments.id
                    AND NOT EXISTS (
                        SELECT 1 FROM goods_receipts
                        WHERE goods_receipts.shipment_container_id = shipment_containers.id AND goods_receipts.status = 'received'
                    )
              )
        SQL);
    }

    public function down(): void
    {
        DB::table('shipments')->where('status', 'received')->update(['status' => 'shipped']);

        DB::statement("ALTER TABLE shipments MODIFY status ENUM('draft', 'shipped', 'cancelled') NOT NULL DEFAULT 'draft'");
    }
};
