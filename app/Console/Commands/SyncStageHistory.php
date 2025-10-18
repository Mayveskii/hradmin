<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use App\Models\SyncStatus;
use App\Services\Bitrix24Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncStageHistory extends Command
{
    protected $signature = 'app:sync-stage-history {--full : Full sync from scratch}';
    protected $description = 'Sync stage history from Bitrix24 to local DB';

    public function handle(): int
    {
        $startTime = now();
        $syncKey = 'stage_history';
        
        $status = SyncStatus::firstOrCreate(['sync_key' => $syncKey], [
            'status' => 'idle',
            'total_records' => 0,
        ]);

        $status->update(['status' => 'running']);
        $this->info("Starting sync at {$startTime}");

        try {
            $client = new Bitrix24Client();
            $filter = [];
            
            if (!$this->option('full') && $status->last_sync_at) {
                // Incremental: only new records since last sync
                $filter['>=CREATED_TIME'] = $status->last_sync_at->format('Y-m-d H:i:s');
                $this->info("Incremental sync from {$status->last_sync_at}");
            } else {
                // Full sync: last 90 days to avoid overwhelming Bitrix
                $filter['>=CREATED_TIME'] = now()->subDays(90)->format('Y-m-d H:i:s');
                $this->info("Full sync from last 90 days");
            }

            $totalProcessed = 0;
            $errors = [];

            foreach ($client->listAllStageHistory($filter) as $page) {
                if (isset($page['error'])) {
                    $errors[] = "API error: " . json_encode($page);
                    break;
                }

                $result = $page['result'] ?? [];
                if (empty($result)) {
                    break;
                }

                $batch = [];
                $dealIds = [];
                foreach ($result as $item) {
                    $dealId = $item['__deal_id'] ?? ($item['OWNER_ID'] ?? ($item['ENTITY_ID'] ?? null));
                    $stageId = $item['__stage_id'] ?? ($item['STAGE_ID'] ?? ($item['STATUS_ID'] ?? null));
                    $changedAt = $item['__ts'] ?? ($item['CREATED_TIME'] ?? ($item['CREATED_DATE'] ?? null));

                    if (!$dealId || !$stageId || !$changedAt) {
                        continue;
                    }

                    $batch[] = [
                        'deal_id' => (int) $dealId,
                        'stage_id' => (string) $stageId,
                        'changed_at' => $changedAt,
                        'synced_at' => now(),
                    ];
                    
                    $dealIds[] = (int) $dealId;
                }
                
                // Синхронизируем детали сделок
                if (!empty($dealIds)) {
                    $this->syncDealDetails($client, array_unique($dealIds));
                }

                if (!empty($batch)) {
                    // Upsert: insert new or update synced_at
                    foreach ($batch as $row) {
                        DealStageSnapshot::updateOrCreate(
                            [
                                'deal_id' => $row['deal_id'],
                                'changed_at' => $row['changed_at'],
                                'stage_id' => $row['stage_id'],
                            ],
                            ['synced_at' => $row['synced_at']]
                        );
                    }
                    $totalProcessed += count($batch);
                    $this->info("Processed batch: {$totalProcessed} records");
                }

                // Rate limiting: 250ms pause between batches
                usleep(250000);
            }

            $finishTime = now();
            $status->update([
                'status' => 'success',
                'last_sync_at' => $finishTime,
                'next_sync_at' => $finishTime->copy()->addMinutes(5),
                'total_records' => $totalProcessed,
                'errors' => empty($errors) ? null : implode('; ', $errors),
            ]);

            // Log to etl_job_runs
            DB::table('etl_job_runs')->insert([
                'job_name' => 'sync-stage-history',
                'started_at' => $startTime,
                'finished_at' => $finishTime,
                'status' => 'success',
                'rows_processed' => $totalProcessed,
                'error' => null,
            ]);

            $this->info("✓ Sync completed: {$totalProcessed} records in " . $startTime->diffInSeconds($finishTime) . "s");
            return 0;

        } catch (\Throwable $e) {
            $status->update([
                'status' => 'failed',
                'errors' => $e->getMessage(),
            ]);

            DB::table('etl_job_runs')->insert([
                'job_name' => 'sync-stage-history',
                'started_at' => $startTime,
                'finished_at' => now(),
                'status' => 'failed',
                'rows_processed' => $totalProcessed ?? 0,
                'error' => $e->getMessage(),
            ]);

            $this->error("✗ Sync failed: " . $e->getMessage());
            return 1;
        }
    }
    
    private function syncDealDetails(Bitrix24Client $client, array $dealIds): void
    {
        foreach (array_chunk($dealIds, 50) as $chunk) {
            $filter = ['ID' => $chunk];
            foreach ($client->listAllDeals($filter) as $page) {
                if (isset($page['error'])) break;
                $result = $page['result'] ?? [];
                if (is_array($result) && isset($result['items'])) {
                    $result = $result['items'];
                }
                foreach ($result as $deal) {
                    $dealId = $deal['ID'] ?? '';
                    if (!$dealId) continue;
                    
                    // Обновляем детали сделки в БД
                    DealStageSnapshot::where('deal_id', $dealId)
                        ->update([
                            'deal_title' => $deal['TITLE'] ?? '',
                            'deal_phone' => $deal['PHONE'][0]['VALUE'] ?? $deal['UF_CRM_PHONE'] ?? '',
                            'deal_email' => $deal['EMAIL'][0]['VALUE'] ?? $deal['UF_CRM_EMAIL'] ?? '',
                            'assigned_by_id' => $deal['ASSIGNED_BY_ID'] ?? null,
                            'category_id' => $deal['CATEGORY_ID'] ?? null,
                            'source_description' => $deal['SOURCE_DESCRIPTION'] ?? 'Не указан',
                        ]);
                }
            }
            usleep(250000); // Rate limiting
        }
    }
}

