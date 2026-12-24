<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('saved_comparisons', function (Blueprint $table) {
            $table->string('payload_hash', 64)->nullable()->after('title');
            $table->unsignedInteger('items_count')->nullable()->after('payload');
            $table->unique(['user_id', 'payload_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('saved_comparisons', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'payload_hash']);
            $table->dropColumn(['payload_hash', 'items_count']);
        });
    }
};
