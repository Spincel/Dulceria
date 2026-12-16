<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vehicles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120); // Ej. "Camioneta NP300 #1"
            $table->string('plate', 30)->unique(); // Placas
            $table->string('brand', 80)->nullable();
            $table->string('model', 80)->nullable(); // Ej. "Nissan NP300 2023"
            $table->string('driver_default', 120)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->foreignId('vehicle_id')->nullable()->after('to_location_id')->constrained('vehicles')->nullOnDelete();
            $table->string('driver_name', 120)->nullable()->after('vehicle_id');
            $table->string('vehicle_snapshot', 180)->nullable()->after('driver_name'); // Ej. "Nissan NP300 (JAL-4521)"
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('vehicle_id');
            $table->dropColumn(['driver_name', 'vehicle_snapshot']);
        });

        Schema::dropIfExists('vehicles');
    }
};
