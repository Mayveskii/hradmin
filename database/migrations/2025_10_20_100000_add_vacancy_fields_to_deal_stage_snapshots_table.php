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
            if (!Schema::hasColumn('deal_stage_snapshots', 'vacancy_title')) {
                $table->string('vacancy_title', 500)->nullable()->after('source_id');
            }
            if (!Schema::hasColumn('deal_stage_snapshots', 'candidate_name')) {
                $table->string('candidate_name', 255)->nullable()->after('vacancy_title');
            }
            if (!Schema::hasColumn('deal_stage_snapshots', 'candidate_age')) {
                $table->integer('candidate_age')->nullable()->after('candidate_name');
            }
            if (!Schema::hasColumn('deal_stage_snapshots', 'candidate_profession')) {
                $table->string('candidate_profession', 255)->nullable()->after('candidate_age');
            }
            if (!Schema::hasColumn('deal_stage_snapshots', 'candidate_experience')) {
                $table->text('candidate_experience')->nullable()->after('candidate_profession');
            }
            if (!Schema::hasColumn('deal_stage_snapshots', 'candidate_skills')) {
                $table->text('candidate_skills')->nullable()->after('candidate_experience');
            }
            
            // Индекс для фильтрации по вакансиям (только если не существует)
            if (!$this->indexExists('deal_stage_snapshots', 'deal_stage_snapshots_vacancy_title_index')) {
                $table->index('vacancy_title');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('deal_stage_snapshots', function (Blueprint $table) {
            if ($this->indexExists('deal_stage_snapshots', 'deal_stage_snapshots_vacancy_title_index')) {
                $table->dropIndex(['vacancy_title']);
            }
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
    
    /**
     * Check if index exists
     */
    private function indexExists(string $table, string $index): bool
    {
        $indexes = \DB::select("SELECT indexname FROM pg_indexes WHERE tablename = ? AND indexname = ?", [$table, $index]);
        return !empty($indexes);
    }
};
