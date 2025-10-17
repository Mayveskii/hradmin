<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HrEtlHealth extends Command
{
    protected $signature = 'hr:etl:health';
    protected $description = 'Проверить здоровье ETL системы';

    public function handle(): int
    {
        $this->info('ETL System Health Check');
        $this->line('========================');

        try {
            // 1. Проверка данных в таблицах
            $this->info('📊 Data Status:');
            $deals = DB::selectOne("SELECT COUNT(*) as cnt FROM raw_b24_deal")->cnt;
            $stages = DB::selectOne("SELECT COUNT(*) as cnt FROM raw_b24_stage")->cnt;
            $facts = DB::selectOne("SELECT COUNT(*) as cnt FROM fact_candidate_stage")->cnt;
            $users = DB::selectOne("SELECT COUNT(*) as cnt FROM raw_b24_user")->cnt;
            $mappings = DB::selectOne("SELECT COUNT(*) as cnt FROM dim_stage_map")->cnt;

            $this->line("  Deals: " . number_format($deals));
            $this->line("  Stage History: " . number_format($stages));
            $this->line("  Facts: " . number_format($facts));
            $this->line("  Users: " . number_format($users));
            $this->line("  Stage Mappings: " . number_format($mappings));

            // 2. Проверка последних ETL запусков
            $this->info('🔄 Recent ETL Jobs:');
            $jobs = DB::select(<<<SQL
SELECT 
    job_name,
    started_at,
    finished_at,
    status,
    rows_processed,
    EXTRACT(EPOCH FROM (finished_at - started_at)) as duration_sec
FROM etl_job_runs 
ORDER BY started_at DESC 
LIMIT 10;
SQL);

            if (empty($jobs)) {
                $this->warn('  No ETL jobs found');
            } else {
                foreach ($jobs as $job) {
                    $status = $job->status === 'success' ? '✅' : ($job->status === 'failed' ? '❌' : '🔄');
                    $duration = $job->duration_sec ? round($job->duration_sec, 1) . 's' : 'N/A';
                    $this->line("  {$status} {$job->job_name} - {$job->rows_processed} rows ({$duration})");
                }
            }

            // 3. Проверка автообновления
            $this->info('⏰ Auto-update Status:');
            $lastIncremental = DB::selectOne(<<<SQL
SELECT started_at, status
FROM etl_job_runs 
WHERE job_name LIKE 'incremental-%'
ORDER BY started_at DESC 
LIMIT 1;
SQL);

            if ($lastIncremental) {
                $age = now()->diffInMinutes($lastIncremental->started_at);
                if ($age <= 10) {
                    $this->line("  ✅ Last incremental: {$age} minutes ago");
                } else {
                    $this->warn("  ⚠️  Last incremental: {$age} minutes ago (should be < 10)");
                }
            } else {
                $this->warn('  ⚠️  No incremental jobs found');
            }

            // 4. Проверка витрин
            $this->info('📈 Materialized Views:');
            $dailyCount = DB::selectOne("SELECT COUNT(*) as cnt FROM mv_daily_metrics")->cnt;
            $weeklyCount = DB::selectOne("SELECT COUNT(*) as cnt FROM mv_weekly_metrics")->cnt;
            $this->line("  Daily metrics: " . number_format($dailyCount) . " rows");
            $this->line("  Weekly metrics: " . number_format($weeklyCount) . " rows");

            // 5. Проверка проблем с маппингом
            $emptyStages = DB::selectOne(<<<SQL
SELECT COUNT(*) as cnt 
FROM fact_candidate_stage 
WHERE unified_stage = '' OR unified_stage IS NULL;
SQL)->cnt;

            if ($emptyStages > 0) {
                $this->warn("  ⚠️  {$emptyStages} facts have empty unified_stage");
            } else {
                $this->line("  ✅ All facts have proper stage mapping");
            }

            // 6. Общая оценка
            $this->info('🎯 Overall Status:');
            if ($deals > 0 && $stages > 0 && $facts > 0 && $emptyStages === 0) {
                $this->line('  ✅ System is healthy and ready');
            } else {
                $this->warn('  ⚠️  System needs attention');
            }

            return self::SUCCESS;

        } catch (\Throwable $e) {
            $this->error('Health check failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }
}
