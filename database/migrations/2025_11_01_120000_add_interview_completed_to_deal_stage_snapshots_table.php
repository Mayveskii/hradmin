<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->boolean('interview_completed')->default(false)->after('vacancy_title');
        });
    }

    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropColumn('interview_completed');
        });
    }
};

