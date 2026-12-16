<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pricing_rules', function (Blueprint $table) {
            $table->id();
            $table->enum('scope', ['global', 'category'])->default('global');
            $table->foreignId('category_id')->nullable()->unique()->constrained('categories')->cascadeOnDelete();
            $table->decimal('margin_public', 6, 2)->default(28.00);
            $table->decimal('margin_wholesale', 6, 2)->default(20.00);
            $table->decimal('margin_zone', 6, 2)->default(15.00);
            $table->enum('rounding_mode', ['none', 'half', 'integer'])->default('none');
            $table->timestamps();
        });

        DB::table('pricing_rules')->insert([
            'scope' => 'global',
            'category_id' => null,
            'margin_public' => 28.00,
            'margin_wholesale' => 20.00,
            'margin_zone' => 15.00,
            'rounding_mode' => 'none',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('pricing_rules');
    }
};
