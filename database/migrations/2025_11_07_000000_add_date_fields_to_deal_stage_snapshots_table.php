<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->timestampTz('date_create')->nullable()->after('synced_at');
            $table->timestampTz('date_modify')->nullable()->after('date_create');
            
            $table->index('date_modify');
        });
    }

    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropIndex(['date_modify']);
            $table->dropColumn(['date_create', 'date_modify']);
        });
    }
};

