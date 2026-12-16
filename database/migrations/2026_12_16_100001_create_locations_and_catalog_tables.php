<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('locations', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            $table->string('name');
            $table->enum('type', ['almacen_general', 'matriz_tienda', 'sucursal'])->default('sucursal');
            $table->string('address')->nullable();
            $table->string('phone', 30)->nullable();
            $table->boolean('is_central_warehouse')->default(false);
            $table->boolean('allows_pos')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('location_id')->nullable()->after('id')->constrained('locations')->nullOnDelete();
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('contact_name')->nullable();
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('rfc', 20)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('category_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('sku', 60)->unique();
            $table->string('name');
            $table->string('brand', 100)->nullable();
            $table->string('base_unit_name', 120); // Ej: "BOLSA CON 30 PIEZA", "CAJITA", "PIEZA"
            $table->decimal('base_cost', 12, 4)->default(0); // Costo maestro de 1 unidad base
            $table->boolean('track_expiry')->default(true);
            $table->unsignedInteger('min_stock_global')->default(0);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('name');
            $table->index('brand');
        });

        Schema::create('product_presentations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('name', 140); // Ej: "BOLSA CON 30 PIEZA", "CARTON CON 20 BOLSA"
            $table->string('barcode', 80)->nullable()->unique();
            $table->unsignedInteger('conversion_factor')->default(1); // Cuántas unidades base contiene
            $table->boolean('is_base')->default(false);
            $table->boolean('is_default_purchase')->default(false);
            $table->boolean('is_default_sale')->default(false);
            $table->decimal('price_public', 12, 2)->default(0);
            $table->decimal('price_wholesale', 12, 2)->default(0);
            $table->decimal('price_zone', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['product_id', 'is_active']);
        });

        Schema::create('product_cost_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('old_base_cost', 12, 4);
            $table->decimal('new_base_cost', 12, 4);
            $table->string('source_type', 40)->default('manual'); // manual | purchase_receipt
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('reason')->nullable();
            $table->json('prices_snapshot')->nullable();
            $table->timestamps();

            $table->index(['product_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_cost_histories');
        Schema::dropIfExists('product_presentations');
        Schema::dropIfExists('products');
        Schema::dropIfExists('suppliers');
        Schema::dropIfExists('categories');

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('location_id');
        });

        Schema::dropIfExists('locations');
    }
};
