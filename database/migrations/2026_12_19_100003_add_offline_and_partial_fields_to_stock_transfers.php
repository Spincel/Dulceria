<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->uuid('client_uuid')->nullable()->unique()->after('id');
            $table->boolean('is_partial')->default(false)->after('status');
            $table->string('request_source', 20)->default('online')->after('is_partial'); // online | offline_pwa | auto_suggested
        });

        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->unsignedInteger('quantity_requested')->nullable()->after('presentation_id');
            $table->unsignedInteger('quantity_dispatched')->nullable()->after('quantity_requested');
        });
    }

    public function down(): void
    {
        Schema::table('stock_transfer_items', function (Blueprint $table) {
            $table->dropColumn(['quantity_requested', 'quantity_dispatched']);
        });

        Schema::table('stock_transfers', function (Blueprint $table) {
            $table->dropColumn(['client_uuid', 'is_partial', 'request_source']);
        });
    }
};
