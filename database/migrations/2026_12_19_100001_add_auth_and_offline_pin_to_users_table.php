<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('offline_pin_hash')->nullable()->after('password');
            $table->string('offline_pin_salt', 64)->nullable()->after('offline_pin_hash');
            $table->string('offline_pin_verifier', 64)->nullable()->after('offline_pin_salt');
            $table->boolean('is_active')->default(true)->after('assigned_zone_id');
            $table->timestamp('last_login_at')->nullable()->after('is_active');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'offline_pin_hash',
                'offline_pin_salt',
                'offline_pin_verifier',
                'is_active',
                'last_login_at',
            ]);
        });
    }
};
