<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('folio', 40)->unique();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('location_id')->constrained('locations'); // Normalmente Almacén General
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference_document', 100)->nullable(); // Factura / Remisión / Placa de tráiler
            $table->date('received_date');
            $table->enum('status', ['draft', 'received', 'cancelled'])->default('draft');
            $table->boolean('update_master_cost')->default(true);
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_receipt_id')->constrained('purchase_receipts')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('presentation_id')->constrained('product_presentations');
            $table->unsignedInteger('quantity'); // En la presentación seleccionada (ej. 100 cartones)
            $table->unsignedInteger('factor_used')->default(1);
            $table->unsignedInteger('base_quantity'); // quantity * factor_used
            $table->decimal('presentation_cost', 12, 4); // Costo por presentación (ej. costo del cartón)
            $table->decimal('unit_base_cost', 12, 4); // presentation_cost / factor_used
            $table->decimal('subtotal', 14, 2);
            $table->string('batch_code', 80)->nullable();
            $table->date('expires_at')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->string('folio', 40)->unique();
            $table->foreignId('from_location_id')->constrained('locations');
            $table->foreignId('to_location_id')->constrained('locations');
            $table->foreignId('requested_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('dispatched_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('received_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('status', ['requested', 'in_transit', 'received', 'cancelled'])->default('requested');
            $table->text('notes')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('stock_transfer_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_transfer_id')->constrained('stock_transfers')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('presentation_id')->constrained('product_presentations');
            $table->unsignedInteger('quantity');
            $table->unsignedInteger('factor_used')->default(1);
            $table->unsignedInteger('base_quantity');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_transfer_items');
        Schema::dropIfExists('stock_transfers');
        Schema::dropIfExists('purchase_receipt_items');
        Schema::dropIfExists('purchase_receipts');
    }
};
