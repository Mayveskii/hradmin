<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HrEtlFixMapping extends Command
{
    protected $signature = 'hr:etl:fix-mapping';
    protected $description = 'Исправить маппинг стадий и пересобрать витрины';

    public function handle(): int
    {
        $this->info('Fixing stage mapping...');

        try {
            // 1. Добавить маппинг для всех стадий
            $this->info('Adding missing stage mappings...');
            $result = DB::statement(<<<SQL
INSERT INTO dim_stage_map (raw_stage, unified_stage, is_success, is_reject)
SELECT DISTINCT raw_stage, raw_stage, false, false
FROM fact_candidate_stage 
WHERE raw_stage NOT IN (SELECT raw_stage FROM dim_stage_map)
AND raw_stage IS NOT NULL AND raw_stage != '';
SQL);
            
            $mappedCount = DB::selectOne("SELECT COUNT(*) as cnt FROM dim_stage_map")->cnt;
            $this->info("✓ Stage mappings: {$mappedCount} total");

            // 2. Обновить факты с правильным маппингом
            $this->info('Updating facts with proper mapping...');
            $updatedCount = DB::statement(<<<SQL
UPDATE fact_candidate_stage 
SET unified_stage = COALESCE(m.unified_stage, fact_candidate_stage.raw_stage)
FROM dim_stage_map m 
WHERE m.raw_stage = fact_candidate_stage.raw_stage 
AND (fact_candidate_stage.unified_stage = '' OR fact_candidate_stage.unified_stage IS NULL);
SQL);
            
            $this->info("✓ Facts updated with proper mapping");

            // 3. Обновить витрины
            $this->info('Refreshing materialized views...');
            DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_daily_metrics');
            DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_weekly_metrics');
            
            $dailyCount = DB::selectOne("SELECT COUNT(*) as cnt FROM mv_daily_metrics")->cnt;
            $weeklyCount = DB::selectOne("SELECT COUNT(*) as cnt FROM mv_weekly_metrics")->cnt;
            
            $this->info("✓ mv_daily_metrics refreshed ({$dailyCount} rows)");
            $this->info("✓ mv_weekly_metrics refreshed ({$weeklyCount} rows)");

            // 4. Показать результат
            $this->info('Checking results...');
            $results = DB::select(<<<SQL
SELECT 
    report_date::date as date,
    unified_stage,
    cnt
FROM mv_daily_metrics 
WHERE report_date >= CURRENT_DATE - INTERVAL '7 days'
ORDER BY report_date DESC, cnt DESC
LIMIT 20;
SQL);

            $this->table(['Date', 'Stage', 'Count'], array_map(function($row) {
                return [
                    $row->date,
                    $row->unified_stage ?: '(empty)',
                    number_format($row->cnt)
                ];
            }, $results));

            $this->info('Stage mapping fixed successfully!');
            return self::SUCCESS;

        } catch (\Throwable $e) {
            $this->error('Failed to fix mapping: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
