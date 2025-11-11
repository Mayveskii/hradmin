<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            // Composite index for fast period queries
            $table->index(['changed_at', 'deal_id'], 'idx_changed_at_deal_id');
            
            // Composite index for deal + stage + time queries
            $table->index(['deal_id', 'stage_id', 'changed_at'], 'idx_deal_stage_changed');
        });
    }

    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropIndex('idx_changed_at_deal_id');
            $table->dropIndex('idx_deal_stage_changed');
        });
    }
};

