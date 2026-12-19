<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_terminals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->cascadeOnDelete();
            $table->string('code', 30)->unique();
            $table->string('name', 80);
            $table->enum('device_type', ['pc', 'tablet', 'mobile'])->default('pc');
            $table->uuid('device_uuid')->nullable()->unique();
            $table->boolean('is_backup')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->unsignedInteger('pending_sync_count')->default(0);
            $table->foreignId('current_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('current_session_status', 20)->default('closed'); // closed | open | contingency
            $table->string('app_version', 40)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['location_id', 'is_active']);
        });

        Schema::table('pos_sessions', function (Blueprint $table) {
            $table->uuid('client_uuid')->nullable()->unique()->after('id');
            $table->foreignId('pos_terminal_id')->nullable()->after('location_id')->constrained('pos_terminals')->nullOnDelete();
            $table->foreignId('parent_session_id')->nullable()->after('pos_terminal_id')->constrained('pos_sessions')->nullOnDelete();
            $table->string('session_mode', 30)->default('standard')->after('status'); // standard | mobile_backup
            $table->boolean('is_contingency')->default(false)->after('session_mode');
            $table->timestamp('synced_at')->nullable()->after('closed_at');
            $table->string('sync_source', 20)->default('online')->after('synced_at'); // online | offline_pwa | mobile_backup
        });

        Schema::table('pos_sales', function (Blueprint $table) {
            $table->uuid('client_uuid')->nullable()->unique()->after('id');
            $table->foreignId('pos_terminal_id')->nullable()->after('location_id')->constrained('pos_terminals')->nullOnDelete();
            $table->string('payment_verification_status', 30)->default('verified')->after('payment_reference'); // verified | pending_verification | rejected
            $table->foreignId('verified_by_user_id')->nullable()->after('payment_verification_status')->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable()->after('verified_by_user_id');
            $table->string('card_last4', 4)->nullable()->after('verified_at');
            $table->string('auth_code', 40)->nullable()->after('card_last4');
            $table->string('bank_name', 80)->nullable()->after('auth_code');
            $table->string('transfer_reference', 120)->nullable()->after('bank_name');
            $table->boolean('should_open_drawer')->default(true)->after('transfer_reference');
            $table->boolean('has_stock_discrepancy')->default(false)->after('should_open_drawer');
            $table->timestamp('synced_at')->nullable()->after('sold_at');
            $table->string('sync_source', 20)->default('online')->after('synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('pos_sales', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pos_terminal_id');
            $table->dropConstrainedForeignId('verified_by_user_id');
            $table->dropColumn([
                'client_uuid',
                'payment_verification_status',
                'verified_at',
                'card_last4',
                'auth_code',
                'bank_name',
                'transfer_reference',
                'should_open_drawer',
                'has_stock_discrepancy',
                'synced_at',
                'sync_source',
            ]);
        });

        Schema::table('pos_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pos_terminal_id');
            $table->dropConstrainedForeignId('parent_session_id');
            $table->dropColumn([
                'client_uuid',
                'session_mode',
                'is_contingency',
                'synced_at',
                'sync_source',
            ]);
        });

        Schema::dropIfExists('pos_terminals');
    }
};
