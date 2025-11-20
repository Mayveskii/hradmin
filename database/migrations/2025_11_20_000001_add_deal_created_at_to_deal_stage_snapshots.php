<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->timestamp('deal_created_at')->nullable()->after('deal_id');
            $table->index('deal_created_at'); // Индекс для быстрой фильтрации
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropIndex(['deal_created_at']);
            $table->dropColumn('deal_created_at');
        });
    }
};

