<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->string('stage_name', 255)->nullable()->after('stage_id');
            $table->index('stage_name');
        });
    }

    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropIndex(['stage_name']);
            $table->dropColumn('stage_name');
        });
    }
};
