<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RECEIPT_TYPES = ['goods_receipt', 'goods_receipt_cancel'];

    /**
     * Receiving at the warehouse, one container at a time. A receipt is the warehouse's check of one container of a shipment
     * (`shipment_container_id`): one line per packing list line, with what arrived good and what arrived damaged (in the unit
     * the purchase line was bought in); what is in neither is short on the carrier's side. A container has at most one receipt
     * that is not cancelled, which the service keeps (a cancelled one lets the container be received again).
     *
     * Posting writes what was worked out on each line (the cost per base unit and what is refunded), so the receipt keeps
     * showing what it was worth when it was approved. `created_by`, `submitted_by` and `approved_by` are central user ids (no
     * foreign key across databases).
     *
     * `price_histories` is the trail of every price of a product that changed, with where the change came from. Only purchase
     * prices set by a receipt are written for now. The item price history makes the same table (with one more column), and
     * whichever migration runs first creates it, so it is only created here when it is not there yet.
     *
     * The two receipt types are added to the stock movement types the column has now instead of replacing the list: a store
     * database may already hold types from another branch (stock transfers), and rows that use them must stay valid.
     */
    public function up(): void
    {
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->uuid('client_uuid')->unique();
            $table->string('number')->unique();
            $table->foreignId('shipment_container_id')->constrained();
            $table->foreignId('warehouse_id')->constrained();
            $table->date('arrival_date');
            $table->enum('status', ['draft', 'submitted', 'received', 'cancelled'])->default('draft');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by');
            $table->string('created_by_name');
            $table->unsignedBigInteger('submitted_by')->nullable();
            $table->string('submitted_by_name')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->string('approved_by_name')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['shipment_container_id', 'status']);
            $table->index('status');
        });

        Schema::create('goods_receipt_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained();
            $table->foreignId('shipment_line_id')->constrained();
            $table->decimal('received_quantity', 15, 3)->default(0);
            $table->decimal('damaged_quantity', 15, 3)->default(0);
            $table->decimal('purchase_cost', 15, 4)->nullable();
            $table->decimal('freight_cost', 15, 4)->nullable();
            $table->decimal('carrier_refund_amount', 15, 2)->nullable();
            $table->decimal('supplier_shortage_quantity', 15, 3)->nullable();
            $table->decimal('supplier_refund_amount', 15, 2)->nullable();
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements');
            $table->timestamps();

            $table->unique(['goods_receipt_id', 'shipment_line_id']);
        });

        if (! Schema::hasTable('price_histories')) {
            Schema::create('price_histories', function (Blueprint $table) {
                $table->id();
                $table->foreignId('product_id')->constrained();
                $table->foreignId('product_unit_id')->nullable()->constrained();
                $table->enum('type', ['purchase', 'selling']);
                $table->decimal('old_value', 15, 2);
                $table->decimal('new_value', 15, 2);
                $table->enum('source', ['manual', 'goods_receipt', 'recalculation', 'import', 'migration']);
                $table->string('reference_type', 50)->nullable();
                $table->unsignedBigInteger('reference_id')->nullable();
                $table->unsignedBigInteger('user_id')->nullable();
                $table->string('user_name')->nullable();
                $table->string('note')->nullable();
                $table->timestamp('created_at')->nullable();

                $table->index(['product_id', 'type', 'created_at']);
            });
        }

        $this->setStockMovementTypes([...$this->currentStockMovementTypes(), ...self::RECEIPT_TYPES]);
    }

    public function down(): void
    {
        $this->setStockMovementTypes(array_diff($this->currentStockMovementTypes(), self::RECEIPT_TYPES));

        Schema::dropIfExists('price_histories');
        Schema::dropIfExists('goods_receipt_lines');
        Schema::dropIfExists('goods_receipts');
    }

    /**
     * @return list<string>
     */
    private function currentStockMovementTypes(): array
    {
        $definition = DB::selectOne("SHOW COLUMNS FROM stock_movements LIKE 'type'")->Type;

        preg_match_all("/'([^']+)'/", $definition, $matches);

        return $matches[1];
    }

    /**
     * @param  array<int, string>  $types
     */
    private function setStockMovementTypes(array $types): void
    {
        $quoted = implode(', ', array_map(fn (string $type): string => "'{$type}'", array_values(array_unique($types))));

        DB::statement("ALTER TABLE stock_movements MODIFY type ENUM({$quoted}) NOT NULL");
    }
};
