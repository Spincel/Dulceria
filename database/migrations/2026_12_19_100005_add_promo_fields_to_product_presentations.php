<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_presentations', function (Blueprint $table) {
            $table->boolean('promo_active')->default(false)->after('price_zone');
            $table->string('promo_badge', 60)->nullable()->after('promo_active');
            $table->string('promo_message', 255)->nullable()->after('promo_badge');
        });
    }

    public function down(): void
    {
        Schema::table('product_presentations', function (Blueprint $table) {
            $table->dropColumn(['promo_active', 'promo_badge', 'promo_message']);
        });
    }
};
