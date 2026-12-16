<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table) {
            $table->decimal('latitude', 10, 7)->nullable()->after('address');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->string('rfc', 20)->nullable()->after('phone');
            $table->decimal('latitude', 10, 7)->nullable()->after('address');
            $table->decimal('longitude', 10, 7)->nullable()->after('latitude');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('assigned_zone_id')->nullable()->after('location_id')->constrained('zones')->nullOnDelete();
        });

        Schema::table('zone_orders', function (Blueprint $table) {
            $table->foreignId('seller_assigned_zone_id')->nullable()->after('zone_id')->constrained('zones')->nullOnDelete();
            $table->boolean('is_cross_zone')->default(false)->after('seller_assigned_zone_id');
            $table->string('cross_zone_reason', 180)->nullable()->after('is_cross_zone');
        });
    }

    public function down(): void
    {
        Schema::table('zone_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('seller_assigned_zone_id');
            $table->dropColumn(['is_cross_zone', 'cross_zone_reason']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('assigned_zone_id');
        });

        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['rfc', 'latitude', 'longitude']);
        });

        Schema::table('locations', function (Blueprint $table) {
            $table->dropColumn(['latitude', 'longitude']);
        });
    }
};
