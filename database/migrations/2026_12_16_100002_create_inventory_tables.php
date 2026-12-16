<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->integer('quantity_on_hand')->default(0); // Siempre en unidades base
            $table->integer('quantity_reserved')->default(0); // Apartado para pedidos de zona / web
            $table->unsignedInteger('min_stock')->default(0);
            $table->unsignedInteger('max_stock')->default(0);
            $table->timestamps();

            $table->unique(['location_id', 'product_id']);
        });

        Schema::create('inventory_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('batch_code', 80);
            $table->date('expires_at')->nullable();
            $table->integer('quantity_remaining')->default(0); // En unidades base
            $table->decimal('unit_base_cost', 12, 4)->default(0);
            $table->timestamps();

            $table->index(['location_id', 'product_id', 'expires_at']);
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('presentation_id')->nullable()->constrained('product_presentations')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('movement_type', 40); // purchase_receipt, transfer_out, transfer_in, adjustment_in, adjustment_out, sale, return
            $table->integer('presentation_qty'); // Cantidad en la presentación elegida
            $table->unsignedInteger('factor_used')->default(1);
            $table->integer('base_qty_delta'); // +entrada / -salida en unidades base
            $table->integer('balance_after'); // Saldo final en la ubicación
            $table->decimal('unit_base_cost', 12, 4)->default(0);
            $table->string('reference_type', 60)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('notes')->nullable();
            $table->timestamps();

            $table->index(['location_id', 'product_id', 'created_at']);
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('inventory_batches');
        Schema::dropIfExists('inventory_stocks');
    }
};
