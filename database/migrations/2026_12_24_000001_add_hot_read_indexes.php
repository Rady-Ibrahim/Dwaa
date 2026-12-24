<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->index(['is_active', 'id'], 'idx_offers_active_id');
            $table->index(['supplier_id', 'is_active', 'id'], 'idx_offers_supplier_active_id');
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table) {
            $table->dropIndex('idx_offers_active_id');
            $table->dropIndex('idx_offers_supplier_active_id');
        });
    }
};
