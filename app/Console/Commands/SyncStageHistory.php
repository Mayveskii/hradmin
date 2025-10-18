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
                    // Используем upsert с правильными уникальными полями
                    DealStageSnapshot::upsert(
                        $batch,
                        ['deal_id', 'changed_at', 'stage_id'], // уникальные поля
                        ['synced_at'] // поля для обновления
                    );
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
        $this->info("Синхронизируем детали для " . count($dealIds) . " сделок");
        
        foreach (array_chunk($dealIds, 50) as $chunk) {
            $this->info("Обрабатываем chunk из " . count($chunk) . " сделок");
            
            // Пробуем разные методы API
            $methods = [
                'crm.deal.list',
                'crm.deal.get', 
                'crm.deal.fields'
            ];
            
            $success = false;
            foreach ($methods as $method) {
                $this->info("Пробуем метод: $method");
                
                try {
                        $response = $client->get($method, [
                            'filter' => ['ID' => $chunk],
                            'select' => ['ID', 'TITLE', 'CONTACT_ID', 'ASSIGNED_BY_ID', 'CATEGORY_ID', 'SOURCE_DESCRIPTION']
                        ]);
                    
                    $this->info("Ответ API: " . json_encode($response, JSON_UNESCAPED_UNICODE));
                    
                    if (isset($response['error'])) {
                        $this->error("Ошибка API: " . json_encode($response['error']));
                        continue;
                    }
                    
                    $result = $response['result'] ?? [];
                    if (is_array($result) && isset($result['items'])) {
                        $result = $result['items'];
                    }
                    
                    if (empty($result)) {
                        $this->warn("Пустой результат для метода $method");
                        continue;
                    }
                    
                    $this->info("Получено " . count($result) . " сделок");
                    $success = true;
                    
                    foreach ($result as $deal) {
                        $dealId = $deal['ID'] ?? '';
                        if (!$dealId) continue;
                        
                        $this->info("Обновляем сделку $dealId: " . ($deal['TITLE'] ?? 'Без названия'));
                        
                        // Получаем имя пользователя по assigned_by_id
                        $assignedByName = '';
                        if (!empty($deal['ASSIGNED_BY_ID'])) {
                            try {
                                $userResponse = $client->get('user.get', ['ID' => $deal['ASSIGNED_BY_ID']]);
                                if (isset($userResponse['result'][0]['NAME'])) {
                                    $assignedByName = $userResponse['result'][0]['NAME'] . ' ' . $userResponse['result'][0]['LAST_NAME'];
                                }
                            } catch (\Throwable $e) {
                                $this->warn("Не удалось получить пользователя {$deal['ASSIGNED_BY_ID']}: " . $e->getMessage());
                            }
                        }
                        
                        // Получаем контактные данные из связанного контакта
                        $contactPhone = '';
                        $contactEmail = '';
                        if (!empty($deal['CONTACT_ID'])) {
                            try {
                                $contactResponse = $client->get('crm.contact.list', [
                                    'select' => ['ID','PHONE','EMAIL'],
                                    'filter' => ['ID' => $deal['CONTACT_ID']]
                                ]);
                                if (isset($contactResponse['result'][0])) {
                                    $contact = $contactResponse['result'][0];
                                    $contactPhone = $contact['PHONE'][0]['VALUE'] ?? '';
                                    $contactEmail = $contact['EMAIL'][0]['VALUE'] ?? '';
                                }
                            } catch (\Throwable $e) {
                                $this->warn("Не удалось получить контакт {$deal['CONTACT_ID']}: " . $e->getMessage());
                            }
                        }
                        
                        // Обновляем детали сделки в БД
                        DealStageSnapshot::where('deal_id', $dealId)
                            ->update([
                                'deal_title' => $deal['TITLE'] ?? '',
                                'deal_phone' => $contactPhone, // Телефон из связанного контакта
                                'deal_email' => $contactEmail, // Email из связанного контакта
                                'assigned_by_id' => $deal['ASSIGNED_BY_ID'] ?? null,
                                'category_id' => $deal['CATEGORY_ID'] ?? null,
                                'source_description' => $deal['SOURCE_DESCRIPTION'] ?? 'Не указан',
                                'assigned_by_name' => $assignedByName, // Имя пользователя
                            ]);
                    }
                    break; // Успешно, выходим из цикла методов
                    
                } catch (\Throwable $e) {
                    $this->error("Исключение для метода $method: " . $e->getMessage());
                    continue;
                }
            }
            
            if (!$success) {
                $this->error("Не удалось получить данные ни одним методом для chunk");
            }
            
            usleep(250000); // Rate limiting
        }
    }
}

