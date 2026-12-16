<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('code', 30)->unique();
            $table->string('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zone_id')->nullable()->constrained('zones')->nullOnDelete();
            $table->string('name');
            $table->string('business_type', 80)->nullable(); // Dulcería menor, Tiendita, Abarrotes, etc.
            $table->string('contact_name')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('address')->nullable();
            $table->enum('price_tier', ['zone', 'wholesale', 'public'])->default('zone');
            $table->decimal('credit_limit', 12, 2)->default(0);
            $table->decimal('current_balance', 12, 2)->default(0);
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['zone_id', 'is_active']);
            $table->index('name');
        });

        Schema::create('zone_orders', function (Blueprint $table) {
            $table->id();
            $table->string('folio', 40)->unique();
            $table->uuid('client_uuid')->unique(); // Idempotencia para sincronización offline
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('zone_id')->nullable()->constrained('zones')->nullOnDelete();
            $table->foreignId('warehouse_location_id')->constrained('locations'); // Almacén General que surte
            $table->foreignId('seller_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('picker_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('vehicle_id')->nullable()->constrained('vehicles')->nullOnDelete();
            $table->string('driver_name', 120)->nullable();
            $table->string('vehicle_snapshot', 180)->nullable();
            $table->enum('status', [
                'confirmed',
                'picking',
                'ready_for_route',
                'in_delivery',
                'delivered',
                'cancelled',
            ])->default('confirmed');
            $table->enum('payment_terms', ['cash', 'transfer', 'credit'])->default('cash');
            $table->enum('payment_status', ['pending', 'partial', 'paid'])->default('pending');
            $table->decimal('total_amount', 14, 2)->default(0);
            $table->decimal('paid_amount', 14, 2)->default(0);
            $table->decimal('balance_due', 14, 2)->default(0);
            $table->boolean('inventory_reserved')->default(false);
            $table->boolean('inventory_deducted')->default(false);
            $table->text('notes')->nullable();
            $table->string('received_by_name')->nullable();
            $table->longText('delivery_signature')->nullable();
            $table->timestamp('ordered_at')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamp('picking_started_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['payment_status', 'customer_id']);
        });

        Schema::create('zone_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zone_order_id')->constrained('zone_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('presentation_id')->constrained('product_presentations');
            $table->unsignedInteger('quantity_ordered');
            $table->unsignedInteger('quantity_picked')->default(0);
            $table->unsignedInteger('factor_used')->default(1);
            $table->unsignedInteger('base_quantity_ordered');
            $table->unsignedInteger('base_quantity_picked')->default(0);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('subtotal', 14, 2);
            $table->boolean('is_picked')->default(false);
            $table->timestamps();
        });

        Schema::create('order_payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('client_uuid')->nullable()->unique(); // Idempotencia offline
            $table->foreignId('zone_order_id')->constrained('zone_orders')->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained('customers');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('method', ['cash', 'transfer', 'card'])->default('cash');
            $table->decimal('amount', 12, 2);
            $table->string('reference', 120)->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('paid_at');
            $table->timestamps();

            $table->index(['zone_order_id', 'paid_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_payments');
        Schema::dropIfExists('zone_order_items');
        Schema::dropIfExists('zone_orders');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('zones');
    }
};
