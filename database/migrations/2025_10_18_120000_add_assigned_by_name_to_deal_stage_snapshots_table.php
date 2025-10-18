<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->string('assigned_by_name')->nullable()->after('assigned_by_id');
        });
    }

    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropColumn('assigned_by_name');
        });
    }
};
