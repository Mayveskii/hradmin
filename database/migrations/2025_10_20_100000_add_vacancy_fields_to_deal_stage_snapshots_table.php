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
            $table->string('vacancy_title', 500)->nullable()->after('source_id');
            $table->string('candidate_name', 255)->nullable()->after('vacancy_title');
            $table->integer('candidate_age')->nullable()->after('candidate_name');
            $table->string('candidate_profession', 255)->nullable()->after('candidate_age');
            $table->text('candidate_experience')->nullable()->after('candidate_profession');
            $table->text('candidate_skills')->nullable()->after('candidate_experience');
            
            // Индекс для фильтрации по вакансиям
            $table->index('vacancy_title');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            $table->dropIndex(['vacancy_title']);
            $table->dropColumn([
                'vacancy_title',
                'candidate_name', 
                'candidate_age',
                'candidate_profession',
                'candidate_experience',
                'candidate_skills'
            ]);
        });
    }
};
