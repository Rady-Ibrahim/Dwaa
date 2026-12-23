<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->index(
                ['product_id', 'is_active', 'expires_at', 'discount', 'price'],
                'idx_offers_platform_best_offer'
            );
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->dropIndex('idx_offers_platform_best_offer');
        });
    }
};
