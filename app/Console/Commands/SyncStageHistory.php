<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use App\Models\SyncStatus;
use App\Services\Bitrix24Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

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
                // Incremental: get changed deals first, then their stage history
                $this->info("Incremental sync from {$status->last_sync_at} (with 30min buffer)");
                $changedDeals = $this->getChangedDeals($client, $status->last_sync_at->subMinutes(30));
                if (empty($changedDeals)) {
                    $this->info("No changed deals found, skipping sync");
                    return 0;
                }
                $this->info("Found " . count($changedDeals) . " changed deals");
            } else {
                // Full sync: last 90 days to avoid overwhelming Bitrix
                $this->info("Full sync from last 90 days");
                $changedDeals = $this->getChangedDeals($client, now()->subDays(90));
            }

            $totalProcessed = 0;
            $errors = [];

            // Get stage history only for changed deals
            foreach ($changedDeals as $dealId) {
                $this->info("Processing deal ID: {$dealId}");
                foreach ($client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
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
                        // Проверяем дубликаты перед upsert с нормализацией временных зон
                        $existingKeys = DealStageSnapshot::whereIn('deal_id', array_column($batch, 'deal_id'))
                            ->where('changed_at', '>=', now()->subMinutes(30))
                            ->get()
                            ->mapWithKeys(function ($snap) {
                                // Нормализуем время к UTC для сравнения
                                $normalizedTime = \Carbon\Carbon::parse($snap->changed_at)->utc()->format('Y-m-d H:i:s');
                                $key = "{$snap->deal_id}|{$normalizedTime}|{$snap->stage_id}";
                                return [$key => true];
                            })
                            ->toArray();

                        // Фильтруем только новые записи с нормализацией времени
                        $newBatch = array_filter($batch, function ($item) use ($existingKeys) {
                            // Нормализуем время к UTC для сравнения
                            $normalizedTime = \Carbon\Carbon::parse($item['changed_at'])->utc()->format('Y-m-d H:i:s');
                            $key = "{$item['deal_id']}|{$normalizedTime}|{$item['stage_id']}";
                            return !isset($existingKeys[$key]);
                        });

                        if (!empty($newBatch)) {
                            // Используем upsert с правильными уникальными полями
                            DealStageSnapshot::upsert(
                                $newBatch,
                                ['deal_id', 'changed_at', 'stage_id'], // уникальные поля
                                ['synced_at'] // поля для обновления
                            );
                            $totalProcessed += count($newBatch);
                            $this->info("Processed batch: {$totalProcessed} records (пропущено дубликатов: " . (count($batch) - count($newBatch)) . ")");
                        } else {
                            $this->info("Все записи уже синхронизированы, пропускаем");
                        }
                    }

                    // Динамический rate limiting с обработкой ошибок
                    $this->handleRateLimit();
                }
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
            
            // Автоматическая верификация после синхронизации
            $this->info("Запускаем проверку консистентности...");
            $verifyResult = $this->call('app:verify-sync', ['--limit' => 1000]);
            if ($verifyResult !== 0) {
                $this->warn("⚠ Обнаружены расхождения в данных!");
            }
            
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
                            'select' => ['ID', 'TITLE', 'CONTACT_ID', 'ASSIGNED_BY_ID', 'CATEGORY_ID', 'SOURCE_DESCRIPTION', 'SOURCE_ID']
                        ]);
                    
                    $this->info("Ответ API: " . json_encode($response, JSON_UNESCAPED_UNICODE));
                    
                    if (isset($response['error'])) {
                        $errorCode = $response['error']['error'] ?? '';
                        if ($errorCode === 'RATE_LIMIT_EXCEEDED') {
                            $this->logApiError('RATE_LIMIT_EXCEEDED', 'Превышен лимит запросов');
                            $this->warn("Превышен лимит API, увеличиваем паузу");
                            usleep(2000000); // 2 секунды при превышении лимитов
                            continue;
                        }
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
                        
                        // Собираем ID для батч-запросов
                        $userIds[] = $deal['ASSIGNED_BY_ID'] ?? null;
                        $contactIds[] = $deal['CONTACT_ID'] ?? null;
                        
                        // Сохраняем базовые данные сразу
                            DealStageSnapshot::where('deal_id', $dealId)
                                ->update([
                                    'deal_title' => $deal['TITLE'] ?? '',
                                    'assigned_by_id' => $deal['ASSIGNED_BY_ID'] ?? null,
                                    'category_id' => $deal['CATEGORY_ID'] ?? null,
                                    'source_description' => $deal['SOURCE_DESCRIPTION'] ?? 'Не указан',
                                    'source_id' => $deal['SOURCE_ID'] ?? null,
                                ]);
                    }
                    
                    // БАТЧ-ЗАПРОСЫ: получаем всех пользователей и контакты ОДНИМ ЗАПРОСОМ
                    if (!empty($userIds)) {
                        $this->info("Получаем пользователей: " . count(array_filter($userIds)));
                        $usersResponse = $client->get('user.get', ['ID' => array_filter($userIds)]);
                        $users = [];
                        if (isset($usersResponse['result'])) {
                            foreach ($usersResponse['result'] as $user) {
                                $users[$user['ID']] = $user['NAME'] . ' ' . $user['LAST_NAME'];
                            }
                        }
                        
                        // Обновляем имена пользователей
                        foreach ($result as $deal) {
                            if (!empty($deal['ASSIGNED_BY_ID']) && isset($users[$deal['ASSIGNED_BY_ID']])) {
                                DealStageSnapshot::where('deal_id', $deal['ID'])
                                    ->update(['assigned_by_name' => $users[$deal['ASSIGNED_BY_ID']]]);
                            }
                        }
                    }
                    
                    if (!empty($contactIds)) {
                        $this->info("Получаем контакты: " . count(array_filter($contactIds)));
                        $contactsResponse = $client->get('crm.contact.list', [
                            'select' => ['ID','PHONE','EMAIL'],
                            'filter' => ['ID' => array_filter($contactIds)]
                        ]);
                        $contacts = [];
                        if (isset($contactsResponse['result'])) {
                            foreach ($contactsResponse['result'] as $contact) {
                                $contacts[$contact['ID']] = [
                                    'phone' => $contact['PHONE'][0]['VALUE'] ?? '',
                                    'email' => $contact['EMAIL'][0]['VALUE'] ?? ''
                                ];
                            }
                        }
                        
                        // Обновляем контактные данные
                        foreach ($result as $deal) {
                            if (!empty($deal['CONTACT_ID']) && isset($contacts[$deal['CONTACT_ID']])) {
                                $contact = $contacts[$deal['CONTACT_ID']];
                                DealStageSnapshot::where('deal_id', $deal['ID'])
                                    ->update([
                                        'deal_phone' => $contact['phone'],
                                        'deal_email' => $contact['email']
                                    ]);
                            }
                        }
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
            
                $this->handleRateLimit(); // Динамический rate limiting
        }
    }
    
    private function handleRateLimit(): void
    {
        // Базовая пауза 500ms (безопасно для 2 req/sec)
        $baseDelay = 500000; // 500ms
        
        // Проверяем последние ошибки API
        $recentErrors = Cache::get('b24:recent_errors', []);
        $now = now();
        
        // Если были ошибки лимитов в последние 5 минут, увеличиваем паузу
        $rateLimitErrors = array_filter($recentErrors, function($error) use ($now) {
            return $error['type'] === 'RATE_LIMIT_EXCEEDED' && 
                   $now->diffInMinutes($error['time']) < 5;
        });
        
        if (count($rateLimitErrors) > 0) {
            $baseDelay *= 2; // Удваиваем паузу при ошибках лимитов
            $this->warn("Обнаружены ошибки лимитов, увеличиваем паузу до " . ($baseDelay / 1000) . "ms");
        }
        
        usleep($baseDelay);
        
        // Очищаем старые ошибки (старше 10 минут)
        $recentErrors = array_filter($recentErrors, function($error) use ($now) {
            return $now->diffInMinutes($error['time']) < 10;
        });
        Cache::put('b24:recent_errors', $recentErrors, 600);
    }
    
    private function logApiError(string $type, string $message): void
    {
        $errors = Cache::get('b24:recent_errors', []);
        $errors[] = [
            'type' => $type,
            'message' => $message,
            'time' => now()
        ];
        Cache::put('b24:recent_errors', $errors, 600);
    }

    private function getChangedDeals(Bitrix24Client $client, \Carbon\Carbon $since): array
    {
        $changedDeals = [];
        $filter = ['>=DATE_MODIFY' => $since->format('Y-m-d H:i:s')];
        
        foreach ($client->listAllDeals($filter) as $page) {
            if (isset($page['error'])) {
                $this->error("Error fetching changed deals: " . json_encode($page));
                break;
            }
            
            $result = $page['result'] ?? [];
            if (empty($result)) {
                break;
            }
            
            foreach ($result as $deal) {
                $changedDeals[] = (int) $deal['ID'];
            }
        }
        
        return array_unique($changedDeals);
    }
}

