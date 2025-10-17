<?php

namespace App\Console\Commands;

use App\Services\Bitrix24Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HrEtlFullSync extends Command
{
    protected $signature = 'hr:etl:full-sync {--dry-run : Show what would be synced}';
    protected $description = 'Полная выгрузка всех данных CRM из Bitrix24';

    public function handle(Bitrix24Client $client): int
    {
        $dryRun = $this->option('dry-run');
        
        if ($dryRun) {
            $this->info('Dry-run mode: would sync all CRM data');
            return self::SUCCESS;
        }

        $this->info('Starting full sync...');
        $startTime = now();

        try {
            // 1. Deals
            $this->syncDeals($client);
            
            // 2. Stage History
            $this->syncStageHistory($client);
            
            // 3. Users
            $this->syncUsers($client);
            
            // 4. References
            $this->syncReferences($client);
            
            // 5. Build facts
            $this->buildFacts();
            
            // 6. Refresh materialized views
            $this->refreshViews();
            
            $duration = now()->diffInSeconds($startTime);
            $this->info("Full sync completed successfully! Duration: {$duration}s");
            
            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Full sync failed: ' . $e->getMessage());
            return self::FAILURE;
        }
    }

    private function syncDeals(Bitrix24Client $client): void
    {
        $this->info('Fetching deals...');
        $jobId = $this->logJobStart('full-sync-deals');
        
        $total = 0;
        $apiCalls = 0;
        $newCount = 0;
        $updatedCount = 0;
        
        try {
            foreach ($client->listAllDeals() as $page) {
                $apiCalls++;
                $deals = $page['result'] ?? [];
                $pageTotal = count($deals);
                $total += $pageTotal;
                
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
                'deals_updated' => $updatedCount
            ]);
            
            $this->info("✓ Deals: {$total} total, {$newCount} new, {$updatedCount} updated");
        } catch (\Throwable $e) {
            $this->logJobFinish($jobId, 'failed', $total, [], $e->getMessage());
            throw $e;
        }
    }

    private function syncStageHistory(Bitrix24Client $client): void
    {
        $this->info('Fetching stage history...');
        $jobId = $this->logJobStart('full-sync-stagehistory');
        
        $total = 0;
        $apiCalls = 0;
        $newCount = 0;
        
        try {
            foreach ($client->listAllStageHistory() as $page) {
                $apiCalls++;
                $items = $page['result'] ?? [];
                $pageTotal = count($items);
                $total += $pageTotal;
                
                foreach ($items as $item) {
                    // Normalize keys coming from Bitrix24: support multiple variants
                    $dealIdRaw = $item['OWNER_ID'] ?? ($item['ENTITY_ID'] ?? ($item['DEAL_ID'] ?? null));
                    $stageIdRaw = $item['STAGE_ID'] ?? ($item['STATUS_ID'] ?? null);
                    $changedAtRaw = $item['CREATED_TIME'] ?? ($item['CREATED_DATE'] ?? ($item['MODIFY_TIME'] ?? null));

                    if ($dealIdRaw === null || $stageIdRaw === null) {
                        // Skip malformed record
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
                'stagehistory_new' => $newCount
            ]);
            
            $this->info("✓ Stage history: {$total} total, {$newCount} new");
        } catch (\Throwable $e) {
            $this->logJobFinish($jobId, 'failed', $total, [], $e->getMessage());
            throw $e;
        }
    }

    private function syncUsers(Bitrix24Client $client): void
    {
        $this->info('Fetching users...');
        $jobId = $this->logJobStart('full-sync-users');
        
        $total = 0;
        $apiCalls = 0;
        
        try {
            foreach ($client->listAllUsers() as $page) {
                $apiCalls++;
                $users = $page['result'] ?? [];
                $pageTotal = count($users);
                $total += $pageTotal;
                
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

    private function syncReferences(Bitrix24Client $client): void
    {
        $this->info('Fetching references...');
        
        // Statuses
        $statuses = $client->getStatuses('DEAL_STAGE');
        foreach ($statuses as $status) {
            DB::table('raw_b24_status')->upsert([
                'entity_id' => 'DEAL_STAGE',
                'status_id' => $status['ID'],
                'name' => $status['VALUE'] ?? null,
                'data' => json_encode($status, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ], ['entity_id', 'status_id'], ['name', 'data', 'updated_at']);
        }
        $this->info("✓ Statuses: " . count($statuses) . " loaded");
        
        // Categories
        $categories = $client->getDealCategories();
        foreach ($categories as $category) {
            DB::table('raw_b24_category')->upsert([
                'id' => $category['ID'],
                'name' => $category['NAME'] ?? null,
                'data' => json_encode($category, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'updated_at' => now(),
            ], ['id'], ['name', 'data', 'updated_at']);
        }
        $this->info("✓ Categories: " . count($categories) . " loaded");
    }

    private function buildFacts(): void
    {
        $this->info('Building facts...');
        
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
