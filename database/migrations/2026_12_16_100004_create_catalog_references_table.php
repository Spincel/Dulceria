<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catalog_references', function (Blueprint $table) {
            $table->id();
            $table->string('barcode', 80)->nullable()->index();
            $table->string('sku', 60)->nullable()->index();
            $table->string('name');
            $table->string('brand', 100)->nullable();
            $table->string('category_name', 120)->nullable();
            $table->string('base_unit_name', 120)->nullable();
            $table->decimal('base_cost', 12, 4)->default(0);
            $table->decimal('price_public', 12, 2)->default(0);
            $table->decimal('price_wholesale', 12, 2)->default(0);
            $table->decimal('price_zone', 12, 2)->default(0);
            $table->string('source_name', 120)->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->index('name');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_references');
    }
};
