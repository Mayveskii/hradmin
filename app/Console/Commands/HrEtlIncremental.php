<?php

namespace App\Console\Commands;

use App\Services\Bitrix24Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HrEtlIncremental extends Command
{
    protected $signature = 'hr:etl:incremental {--dry-run : Show what would be synced}';
    protected $description = 'Инкрементальная догрузка изменений из Bitrix24';

    public function handle(Bitrix24Client $client): int
    {
        $dryRun = $this->option('dry-run');
        
        if ($dryRun) {
            $this->info('Dry-run mode: would sync incremental changes');
            return self::SUCCESS;
        }

        $this->info('Starting incremental sync...');
        $startTime = now();

        try {
            // Get last sync time
            $lastSync = $this->getLastSyncTime();
            $this->info("Last sync: {$lastSync}");
            
            // 1. Deals (only modified since last sync)
            $this->syncDealsIncremental($client, $lastSync);
            
            // 2. Stage History (only new since last sync)
            $this->syncStageHistoryIncremental($client, $lastSync);
            
            // 3. Users (only modified since last sync)
            $this->syncUsersIncremental($client, $lastSync);
            
            // 4. Build facts (only new stage history)
            $this->buildFactsIncremental();
            
            // 5. Refresh materialized views
            $this->refreshViews();
            
            // 6. Update last sync time
            $this->updateLastSyncTime();
            
            $duration = now()->diffInSeconds($startTime);
            $this->info("Incremental sync completed successfully! Duration: {$duration}s");
            
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Incremental sync failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    private function getLastSyncTime(): string
    {
        $lastJob = DB::table('etl_job_runs')
            ->where('job_name', 'incremental-sync')
            ->where('status', 'success')
            ->orderBy('finished_at', 'desc')
            ->first();
            
        if ($lastJob) {
            return $lastJob->finished_at;
        }
        
        // If no previous sync, start from 1 hour ago
        return now()->subHour()->toDateTimeString();
    }

    private function updateLastSyncTime(): void
    {
        DB::table('etl_job_runs')->insert([
            'job_name' => 'incremental-sync',
            'started_at' => now(),
            'finished_at' => now(),
            'status' => 'success',
            'rows_processed' => 0,
            'metadata' => json_encode(['type' => 'timestamp_update']),
        ]);
    }

    private function syncDealsIncremental(Bitrix24Client $client, string $lastSync): void
    {
        $this->info('Fetching incremental deals...');
        $jobId = $this->logJobStart('incremental-deals');
        
        $total = 0;
        $apiCalls = 0;
        $newCount = 0;
        $updatedCount = 0;
        
        try {
            $filter = ['>DATE_MODIFY' => $lastSync];
            
            foreach ($client->listAllDeals($filter) as $page) {
                $apiCalls++;
                $deals = $page['result'] ?? [];
                $pageTotal = count($deals);
                $total += $pageTotal;
                
                if ($pageTotal === 0) {
                    break; // No more data
                }
                
                foreach ($deals as $deal) {
                    $dealId = (int) $deal['ID'];
                    $existing = DB::table('raw_b24_deal')->where('id', $dealId)->exists();
                    
                    DB::table('raw_b24_deal')->upsert([
                        'id' => $dealId,
                        'data' => json_encode($deal, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'updated_at' => now(),
                    ], ['id'], ['data', 'updated_at']);
                    
                    if ($existing) {
                        $updatedCount++;
                    } else {
                        $newCount++;
                    }
                }
                
                $this->line("Deals: {$total} fetched, API calls: {$apiCalls}");
            }
            
            $this->logJobFinish($jobId, 'success', $total, [
                'api_calls' => $apiCalls,
                'deals_new' => $newCount,
                'deals_updated' => $updatedCount,
                'filter' => $filter
            ]);
            
            $this->info("✓ Deals: {$total} total, {$newCount} new, {$updatedCount} updated");
        } catch (\Throwable $e) {
            $this->logJobFinish($jobId, 'failed', $total, [], $e->getMessage());
            throw $e;
        }
    }

    private function syncStageHistoryIncremental(Bitrix24Client $client, string $lastSync): void
    {
        $this->info('Fetching incremental stage history...');
        $jobId = $this->logJobStart('incremental-stagehistory');
        
        $total = 0;
        $apiCalls = 0;
        $newCount = 0;
        
        try {
            $filter = ['>CREATED_TIME' => $lastSync];
            
            foreach ($client->listAllStageHistory($filter) as $page) {
                $apiCalls++;
                $items = $page['result'] ?? [];
                $pageTotal = count($items);
                $total += $pageTotal;
                
                if ($pageTotal === 0) {
                    break; // No more data
                }
                
                foreach ($items as $item) {
                    // Normalize keys to avoid undefined index and empty values
                    $dealIdRaw = $item['OWNER_ID'] ?? ($item['ENTITY_ID'] ?? ($item['DEAL_ID'] ?? null));
                    $stageIdRaw = $item['STAGE_ID'] ?? ($item['STATUS_ID'] ?? null);
                    $changedAtRaw = $item['CREATED_TIME'] ?? ($item['CREATED_DATE'] ?? ($item['MODIFY_TIME'] ?? null));

                    if ($dealIdRaw === null || $stageIdRaw === null) {
                        // skip malformed record
                        continue;
                    }

                    $dealId = (int) $dealIdRaw;
                    $stageId = (string) $stageIdRaw;
                    $changedAt = $changedAtRaw ?? now();
                    
                    $existing = DB::table('raw_b24_stage')
                        ->where('deal_id', $dealId)
                        ->where('stage_id', $stageId)
                        ->where('changed_at', $changedAt)
                        ->exists();
                    
                    if (!$existing) {
                        DB::table('raw_b24_stage')->insert([
                            'deal_id' => $dealId,
                            'stage_id' => $stageId,
                            'changed_at' => $changedAt,
                            'data' => json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ]);
                        $newCount++;
                    }
                }
                
                $this->line("Stage history: {$total} fetched, API calls: {$apiCalls}");
            }
            
            $this->logJobFinish($jobId, 'success', $total, [
                'api_calls' => $apiCalls,
                'stagehistory_new' => $newCount,
                'filter' => $filter
            ]);
            
            $this->info("✓ Stage history: {$total} total, {$newCount} new");
        } catch (\Throwable $e) {
            $this->logJobFinish($jobId, 'failed', $total, [], $e->getMessage());
            throw $e;
        }
    }

    private function syncUsersIncremental(Bitrix24Client $client, string $lastSync): void
    {
        $this->info('Fetching incremental users...');
        $jobId = $this->logJobStart('incremental-users');
        
        $total = 0;
        $apiCalls = 0;
        
        try {
            // For users, we'll sync all since we don't have a reliable modified date
            // In production, you might want to implement a different strategy
            foreach ($client->listAllUsers() as $page) {
                $apiCalls++;
                $users = $page['result'] ?? [];
                $pageTotal = count($users);
                $total += $pageTotal;
                
                if ($pageTotal === 0) {
                    break;
                }
                
                foreach ($users as $user) {
                    $userId = (int) $user['ID'];
                    
                    DB::table('raw_b24_user')->upsert([
                        'id' => $userId,
                        'data' => json_encode($user, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'updated_at' => now(),
                    ], ['id'], ['data', 'updated_at']);
                }
                
                $this->line("Users: {$total} fetched, API calls: {$apiCalls}");
            }
            
            $this->logJobFinish($jobId, 'success', $total, ['api_calls' => $apiCalls]);
            $this->info("✓ Users: {$total} total");
        } catch (\Throwable $e) {
            $this->logJobFinish($jobId, 'failed', $total, [], $e->getMessage());
            throw $e;
        }
    }

    private function buildFactsIncremental(): void
    {
        $this->info('Building incremental facts...');
        
        $result = DB::statement(<<<SQL
INSERT INTO fact_candidate_stage (deal_id, candidate_id, raw_stage, unified_stage, ts, recruiter_id, vacancy_pk, department_id, source_id)
SELECT rs.deal_id::text,
       NULL,
       rs.stage_id,
       COALESCE(m.unified_stage, rs.stage_id),
       rs.changed_at AT TIME ZONE 'UTC',
       NULL,NULL,NULL,NULL
FROM raw_b24_stage rs
LEFT JOIN dim_stage_map m ON m.raw_stage = rs.stage_id
LEFT JOIN fact_candidate_stage f ON f.deal_id = rs.deal_id::text AND f.ts = rs.changed_at AT TIME ZONE 'UTC'
WHERE f.id IS NULL
SQL);
        
        $count = DB::selectOne("SELECT COUNT(*) as cnt FROM fact_candidate_stage")->cnt;
        $this->info("✓ fact_candidate_stage: {$count} total rows");
    }

    private function refreshViews(): void
    {
        $this->info('Refreshing materialized views...');
        
        DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_daily_metrics');
        $dailyCount = DB::selectOne("SELECT COUNT(*) as cnt FROM mv_daily_metrics")->cnt;
        $this->info("✓ mv_daily_metrics refreshed ({$dailyCount} rows)");
        
        DB::statement('REFRESH MATERIALIZED VIEW CONCURRENTLY mv_weekly_metrics');
        $weeklyCount = DB::selectOne("SELECT COUNT(*) as cnt FROM mv_weekly_metrics")->cnt;
        $this->info("✓ mv_weekly_metrics refreshed ({$weeklyCount} rows)");
    }

    private function logJobStart(string $jobName): int
    {
        return DB::table('etl_job_runs')->insertGetId([
            'job_name' => $jobName,
            'started_at' => now(),
            'status' => 'running',
            'rows_processed' => 0,
        ]);
    }

    private function logJobFinish(int $jobId, string $status, int $rowsProcessed, array $metadata = [], ?string $error = null): void
    {
        DB::table('etl_job_runs')->where('id', $jobId)->update([
            'finished_at' => now(),
            'status' => $status,
            'rows_processed' => $rowsProcessed,
            'metadata' => json_encode($metadata),
            'error' => $error,
        ]);
    }
}
