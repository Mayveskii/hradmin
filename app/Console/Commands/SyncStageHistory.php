<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use App\Models\SyncStatus;
use App\Services\Bitrix24Client;
use App\Services\StageSyncService;
use App\Services\VacancyDataExtractor;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

class SyncStageHistory extends Command
{
    protected $signature = 'app:sync-stage-history {--full : Full sync from scratch} {--gap-analysis : Find and sync missing deals} {--force-update-details : Force update deal details for all existing deals}';
    protected $description = 'Sync stage history from Bitrix24 to local DB';

    public function handle(): int
    {
        $startTime = now();
        $syncKey = 'stage_history';
        
        $status = SyncStatus::firstOrCreate(['sync_key' => $syncKey], [
            'status' => 'idle',
            'total_records' => 0,
            'initial_sync_completed' => false,
        ]);

        $status->update(['status' => 'running']);
        $this->info("Starting sync at {$startTime}");

        // Force Update Details Mode
        if ($this->option('force-update-details')) {
            try {
                return $this->handleForceUpdateDetails($status, $startTime);
            } catch (\Throwable $e) {
                $status->update(['status' => 'failed', 'errors' => $e->getMessage()]);
                $this->error("Force Update Details failed: " . $e->getMessage());
                return 1;
            }
        }
        
        // Gap Analysis Mode
        if ($this->option('gap-analysis')) {
            try {
                return $this->handleGapAnalysis($status, $startTime);
            } catch (\Throwable $e) {
                $status->update(['status' => 'failed', 'errors' => $e->getMessage()]);
                $this->error("Gap Analysis failed: " . $e->getMessage());
                return 1;
            }
        }
        
        $client = new Bitrix24Client();
        $stageSync = new StageSyncService($client);
        
        // Синхронизируем названия стадий
        $this->info("Синхронизируем названия стадий...");
        $stages = $stageSync->getAllStatuses();
        $this->info("Синхронизировано " . count($stages) . " стадий");
        
        $filter = [];
        
        if (!$this->option('full') && $status->last_sync_at) {
            // New Incremental Sync: 2-stage approach
            $this->info("Incremental sync from {$status->last_sync_at}");
            try {
                return $this->handleIncrementalSync($client, $status, $startTime);
            } catch (\Throwable $e) {
                $status->update(['status' => 'failed', 'errors' => $e->getMessage()]);
                $this->error("Incremental sync failed: " . $e->getMessage());
                return 1;
            }
        } else {
            // Full sync: last 90 days to avoid overwhelming Bitrix
            $this->info("Full sync from last 90 days");
            $changedDeals = $this->getChangedDeals($client, now()->subDays(90));
            
            // ПРИНУДИТЕЛЬНО обновляем детали для всех измененных сделок
            $this->info("Updating details for " . count($changedDeals) . " changed deals...");
            foreach (array_chunk($changedDeals, 50) as $chunk) {
                $this->syncDealDetails($client, $chunk);
                $this->handleRateLimit();
            }
        }

        $totalProcessed = 0;
        $errors = [];

        // Get stage history for all changed deals in batches
        $this->info("Processing " . count($changedDeals) . " changed deals");
        
        try {
            foreach ($client->listAllStageHistory(['OWNER_ID' => $changedDeals]) as $page) {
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

                        $stageName = $stageSync->getStageName($stageId);
                        
                        $batch[] = [
                            'deal_id' => (int) $dealId,
                            'stage_id' => (string) $stageId,
                            'stage_name' => $stageName,
                            'changed_at' => $changedAt,
                            'synced_at' => now(),
                        ];
                        
                        $dealIds[] = (int) $dealId;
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
                            // Получаем данные сделок для заполнения новых записей
                            $dealIds = array_unique(array_column($newBatch, 'deal_id'));
                            $dealDataMap = [];
                            
                            foreach ($dealIds as $dealId) {
                                $dealData = DealStageSnapshot::where('deal_id', $dealId)
                                    ->whereNotNull('deal_title')
                                    ->orderBy('changed_at', 'desc')
                                    ->first();
                                
                                if ($dealData) {
                                    $dealDataMap[$dealId] = [
                                        'deal_title' => $dealData->deal_title,
                                        'source_description' => $dealData->source_description,
                                        'assigned_by_id' => $dealData->assigned_by_id,
                                        'assigned_by_name' => $dealData->assigned_by_name,
                                        'category_id' => $dealData->category_id,
                                        'source_id' => $dealData->source_id,
                                        'city' => $dealData->city,
                                        'vacancy_title' => $dealData->vacancy_title,
                                        'candidate_name' => $dealData->candidate_name,
                                        'customer_name' => $dealData->customer_name,
                                        'interview_completed' => $dealData->interview_completed,
                                    ];
                                }
                            }
                            
                            // Заполняем новые записи данными сделок
                            foreach ($newBatch as &$item) {
                                if (isset($dealDataMap[$item['deal_id']])) {
                                    $item = array_merge($item, $dealDataMap[$item['deal_id']]);
                                }
                            }
                            
                            // Используем upsert с правильными уникальными полями
                            DealStageSnapshot::upsert(
                                $newBatch,
                                ['deal_id', 'changed_at', 'stage_id'], // уникальные поля
                                ['synced_at', 'stage_name', 'deal_title', 'source_description', 'assigned_by_id', 'assigned_by_name', 'category_id', 'source_id', 'city', 'vacancy_title', 'candidate_name', 'customer_name', 'interview_completed'] // поля для обновления
                            );
                            $totalProcessed += count($newBatch);
                            $this->info("Processed batch: {$totalProcessed} records (пропущено дубликатов: " . (count($batch) - count($newBatch)) . ")");
                        } else {
                            $this->info("Все записи уже синхронизированы, пропускаем");
                        }
                    }

                    // Синхронизируем детали сделок (всегда, даже если батч пустой)
                    if (!empty($dealIds)) {
                        $this->syncDealDetails($client, array_unique($dealIds));
                    }

                    // Динамический rate limiting с обработкой ошибок
                    $this->handleRateLimit();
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
            
            $userIds = [];
            $contactIds = [];
            $companyIds = [];
            
            $success = false;
            foreach ($methods as $method) {
                $this->info("Пробуем метод: $method");
                
                try {
                        $response = $client->get($method, [
                            'filter' => ['ID' => $chunk],
                            'select' => ['ID', 'TITLE', 'CONTACT_ID', 'ASSIGNED_BY_ID', 'CATEGORY_ID', 'SOURCE_DESCRIPTION', 'SOURCE_ID', 'UF_CRM_1758696624647', 'COMPANY_ID', 'UF_CRM_HH_TITLE_VACANCY', 'COMMENTS', 'UF_CRM_VAC_CITY', 'UF_CRM_1731319113', 'UF_CRM_1760529061059', 'UF_CRM_1744097031', 'DATE_CREATE', 'DATE_MODIFY']
                        ]);
                    
                    // Логируем только метаданные без чувствительных данных
                    $totalItems = isset($response['result']) ? count($response['result']) : 0;
                    $this->info("Получено записей: {$totalItems}");
                    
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
                        $customerIds[] = $deal['UF_CRM_1731319113'] ?? null;
                        $contactIds[] = $deal['CONTACT_ID'] ?? null;
                        $companyIds[] = $deal['COMPANY_ID'] ?? null;
                        
                        // Извлечь данные о вакансии
                        $vacancyTitle = $deal['UF_CRM_HH_TITLE_VACANCY'] ?? null;
                        $comments = $deal['COMMENTS'] ?? '';
                        
                        $vacancyData = [];
                        if (!empty($comments)) {
                            $vacancyData = VacancyDataExtractor::extract($comments);
                        }
                        
                        // Сохраняем базовые данные сразу
                        $sourceDescription = $deal['SOURCE_DESCRIPTION'] ?? null;
                        $sourceId = $deal['SOURCE_ID'] ?? null;
                        
                        // Если SOURCE_DESCRIPTION пустой, используем маппинг по SOURCE_ID
                        if (empty($sourceDescription) && !empty($sourceId)) {
                            $sourceMapping = config('source_mapping', []);
                            $sourceDescription = $sourceMapping[$sourceId] ?? $sourceId;
                        }
                        
                        if (empty($sourceDescription)) {
                            $sourceDescription = 'Не указан';
                        }
                        
                        // Проверяем наличие результата в задачах по сделке
                        $interviewResult = null;
                        $resultDate = null;
                        try {
                            $tasksResponse = $client->get('tasks.task.list', [
                                'filter' => ['UF_CRM_TASK' => 'D_' . $dealId],
                                'select' => ['ID', 'TITLE']
                            ]);
                            
                            if (isset($tasksResponse['result']['tasks']) && count($tasksResponse['result']['tasks']) > 0) {
                                foreach ($tasksResponse['result']['tasks'] as $task) {
                                    $resultResponse = $client->get('tasks.task.result.list', ['taskId' => $task['id']]);
                                    if (isset($resultResponse['result']) && count($resultResponse['result']) > 0) {
                                        $result = $resultResponse['result'][0];
                                        $interviewResult = $result['text'] ?? 'Результат зафиксирован';
                                        $resultDate = $result['createdAt'] ?? null;
                                        break;
                                    }
                                }
                            }
                        } catch (\Exception $e) {
                            // Игнорируем ошибки при получении задач
                        }
                        
                        $interviewCompletedRaw = $deal['UF_CRM_1760529061059'] ?? null;
                        $interviewCompleted = $this->normalizeInterviewCompletedFlag($interviewCompletedRaw);

                        // Если есть результат и дата - создаем запись за эту дату
                        if ($interviewResult && $resultDate) {
                            $resultDateTime = \Carbon\Carbon::parse($resultDate);
                            
                            // Проверяем есть ли уже запись за эту дату
                            $existingRecord = DealStageSnapshot::where('deal_id', $dealId)
                                ->whereDate('changed_at', $resultDateTime->toDateString())
                                ->first();
                            
                            if (!$existingRecord) {
                                // Берем последнюю запись для копирования данных
                                $lastRecord = DealStageSnapshot::where('deal_id', $dealId)
                                    ->orderBy('changed_at', 'desc')
                                    ->first();
                                
                                if ($lastRecord) {
                                    $newRecord = $lastRecord->replicate();
                                    $newRecord->changed_at = $resultDateTime;
                                    $newRecord->synced_at = now();
                                    $newRecord->interview_result = $interviewResult;
                                    $newRecord->interview_completed = true;
                                    // stage_id копируем, но в отчете не учитываем если есть interview_result
                                    $newRecord->save();
                                }
                            }
                        }
                        
                        DealStageSnapshot::where('deal_id', $dealId)
                            ->update([
                                'deal_title' => $deal['TITLE'] ?? '',
                                'assigned_by_id' => $deal['ASSIGNED_BY_ID'] ?? null,
                                'category_id' => $deal['CATEGORY_ID'] ?? null,
                                'source_description' => $sourceDescription,
                                'source_id' => $sourceId,
                                'city' => $deal['UF_CRM_VAC_CITY'] ?? null,
                                'uf_crm_selected' => $deal['UF_CRM_1758696624647'] ?? null,
                                'vacancy_title' => $deal['UF_CRM_HH_TITLE_VACANCY'] ?? null,
                                'interview_completed' => $interviewCompleted || (bool) $interviewResult,
                                'candidate_name' => $vacancyData['candidate_name'] ?? null,
                                'candidate_age' => $vacancyData['candidate_age'] ?? null,
                                'candidate_profession' => $vacancyData['candidate_profession'] ?? null,
                                'candidate_experience' => $vacancyData['candidate_experience'] ?? null,
                                'candidate_skills' => $vacancyData['candidate_skills'] ?? null,
                                'date_create' => $deal['DATE_CREATE'] ?? null,
                                'date_modify' => $deal['DATE_MODIFY'] ?? null,
                            ]);
                    }
                    
                    // БАТЧ-ЗАПРОСЫ: получаем всех пользователей и контакты ОДНИМ ЗАПРОСОМ
                    if (!empty($userIds) || !empty($customerIds)) {
                        $allUserIds = array_unique(array_filter(array_merge($userIds, $customerIds)));
                        
                        // Ограничиваем размер батча до 100 ID
                        if (count($allUserIds) > 100) {
                            $this->warn("Батч пользователей превышает 100 ID (" . count($allUserIds) . "), ограничиваем");
                            $allUserIds = array_slice($allUserIds, 0, 100);
                        }
                        
                        $this->info("Получаем пользователей: " . count($allUserIds));
                        $usersResponse = $client->get('user.get', ['ID' => $allUserIds]);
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
                        
                        // Обновляем имена заказчиков
                        foreach ($result as $deal) {
                            if (!empty($deal['UF_CRM_1731319113']) && isset($users[$deal['UF_CRM_1731319113']])) {
                                DealStageSnapshot::where('deal_id', $deal['ID'])
                                    ->update(['customer_name' => $users[$deal['UF_CRM_1731319113']]]);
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
                    
                    if (!empty($companyIds)) {
                        $this->info("Получаем компании: " . count(array_filter($companyIds)));
                        $companiesResponse = $client->get('crm.company.list', [
                            'select' => ['ID','TITLE'],
                            'filter' => ['ID' => array_filter($companyIds)]
                        ]);
                        $companies = [];
                        if (isset($companiesResponse['result'])) {
                            foreach ($companiesResponse['result'] as $company) {
                                $companies[$company['ID']] = $company['TITLE'] ?? '';
                            }
                        }
                        
                        // Обновляем названия компаний (заказчиков)
                        foreach ($result as $deal) {
                            if (!empty($deal['COMPANY_ID']) && isset($companies[$deal['COMPANY_ID']])) {
                                DealStageSnapshot::where('deal_id', $deal['ID'])
                                    ->update(['customer_name' => $companies[$deal['COMPANY_ID']]]);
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

    private function normalizeInterviewCompletedFlag($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        if (is_string($value)) {
            $normalized = trim(mb_strtolower($value));
            return in_array($normalized, ['1', 'y', 'yes', 'да', 'true'], true);
        }

        return false;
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
        
        // Экспоненциальный backoff на основе количества ошибок
        if (count($rateLimitErrors) > 0) {
            $errorCount = min(count($rateLimitErrors), 5); // Макс 5 уровней
            $multiplier = pow(2, $errorCount); // 2^n: 2, 4, 8, 16, 32
            $baseDelay *= $multiplier;
            $this->warn("Обнаружено {$errorCount} ошибок лимитов, увеличиваем паузу до " . ($baseDelay / 1000) . "ms");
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

    /**
     * Handle Gap Analysis Mode - find and sync missing deals
     */
    private function handleGapAnalysis(SyncStatus $status, \Carbon\Carbon $startTime): int
    {
        $this->info("🔍 Gap Analysis Mode: Finding missing deals...");
        
        try {
            $client = new Bitrix24Client();
            
            // Get all deal IDs from Bitrix (last 90 days)
            $this->info("Fetching all deal IDs from Bitrix...");
            $bitrixDealIds = [];
            $filter = ['>=DATE_CREATE' => now()->subDays(90)->format('Y-m-d H:i:s')];
            
            $pageCount = 0;
            foreach ($client->listAllDeals($filter) as $page) {
                $pageCount++;
                $this->info("Processing page {$pageCount}...");
                
                if (isset($page['error'])) {
                    $this->error("Error fetching deals: " . json_encode($page));
                    return 1;
                }
                
                $result = $page['result'] ?? [];
                $this->info("Found " . count($result) . " deals on page {$pageCount}");
                
                foreach ($result as $deal) {
                    $bitrixDealIds[] = (int) $deal['ID'];
                }
            }
            
            $this->info("Found " . count($bitrixDealIds) . " deals in Bitrix");
            
            // Get deal IDs from local DB
            $dbDealIds = DealStageSnapshot::distinct()->pluck('deal_id')->toArray();
            $this->info("Found " . count($dbDealIds) . " deals in local DB");
            
            // Find missing deals
            $missingDealIds = array_diff($bitrixDealIds, $dbDealIds);
            $this->info("Missing " . count($missingDealIds) . " deals in local DB");
            
            if (empty($missingDealIds)) {
                $this->info("✅ No gaps found - all deals are synced!");
                $status->update(['status' => 'success']);
                return 0;
            }
            
            // Sync missing deals
            $this->info("Syncing " . count($missingDealIds) . " missing deals...");
            $totalProcessed = 0;
            
            foreach (array_chunk($missingDealIds, 10) as $chunk) {
                foreach ($chunk as $dealId) {
                    $this->info("Processing missing deal ID: {$dealId}");
                    $processed = $this->syncSingleDeal($client, $dealId);
                    $totalProcessed += $processed;
                }
                $this->handleRateLimit();
            }
            
            $finishTime = now();
            $status->update([
                'status' => 'success',
                'last_sync_at' => $finishTime,
                'total_records' => $status->total_records + $totalProcessed,
            ]);
            
            $this->info("✅ Gap Analysis completed: {$totalProcessed} records synced in " . $startTime->diffInSeconds($finishTime) . "s");
            return 0;
            
        } catch (\Throwable $e) {
            $status->update(['status' => 'failed', 'errors' => $e->getMessage()]);
            $this->error("Gap Analysis failed: " . $e->getMessage());
            return 1;
        }
    }

    private function handleIncrementalSync(Bitrix24Client $client, SyncStatus $status, $startTime): int
    {
        $this->info("🔄 Incremental Sync: Processing new and modified deals...");
        
        $lastSyncAt = $status->last_sync_at;
        $lastDealId = $status->last_deal_id ?? 0;
        
        $this->info("Last sync: {$lastSyncAt}, Last deal ID: {$lastDealId}");
        
        $totalProcessed = 0;
        $errors = [];
        
        // Stage A: New deals (ID > last_deal_id)
        $this->info("📋 Stage A: Processing new deals...");
        $newDeals = $this->getNewDeals($client, $lastDealId, $lastSyncAt);
        $this->info("Found " . count($newDeals) . " new deals");
        
        foreach ($newDeals as $dealId) {
            try {
                $this->syncSingleDeal($client, $dealId);
                $totalProcessed++;
            } catch (\Exception $e) {
                $errors[] = "Deal {$dealId}: " . $e->getMessage();
            }
        }
        
        // Stage B: Modified deals (ID <= last_deal_id, DATE_MODIFY >= last_sync_at)
        $this->info("📋 Stage B: Processing modified deals...");
        $modifiedDeals = $this->getModifiedDeals($client, $lastDealId, $lastSyncAt);
        $this->info("Found " . count($modifiedDeals) . " modified deals");
        
        foreach ($modifiedDeals as $dealId) {
            try {
                // Check if deal was actually modified
                if ($this->isDealActuallyModified($client, $dealId, $lastSyncAt)) {
                    $this->syncSingleDeal($client, $dealId);
                    $totalProcessed++;
                } else {
                    $this->info("Deal {$dealId} not actually modified, skipping");
                }
            } catch (\Exception $e) {
                $errors[] = "Deal {$dealId}: " . $e->getMessage();
            }
        }
        
        // Update sync status
        $status->updateTracking($totalProcessed);
        
        $this->info("✅ Incremental sync completed: {$totalProcessed} deals processed");
        
        if (count($errors) > 0) {
            $this->error("Errors: " . implode(', ', $errors));
        }
        
        return 0;
    }

    private function getNewDeals(Bitrix24Client $client, int $lastDealId, $lastSyncAt): array
    {
        $filter = [
            '>ID' => $lastDealId,
            '>=DATE_CREATE' => $lastSyncAt->format('Y-m-d H:i:s')
        ];
        
        $dealIds = [];
        foreach ($client->listAllDeals($filter) as $page) {
            $result = $page['result'] ?? [];
            foreach ($result as $deal) {
                $dealIds[] = (int) $deal['ID'];
            }
        }
        
        return $dealIds;
    }

    private function getModifiedDeals(Bitrix24Client $client, int $lastDealId, $lastSyncAt): array
    {
        $filter = [
            '<=ID' => $lastDealId,
            '>=DATE_MODIFY' => $lastSyncAt->format('Y-m-d H:i:s')
        ];
        
        $dealIds = [];
        foreach ($client->listAllDeals($filter) as $page) {
            $result = $page['result'] ?? [];
            foreach ($result as $deal) {
                $dealIds[] = (int) $deal['ID'];
            }
        }
        
        return $dealIds;
    }

    private function isDealActuallyModified(Bitrix24Client $client, int $dealId, $lastSyncAt): bool
    {
        // Get deal from Bitrix
        $deal = $client->getDeal($dealId);
        if (!$deal) {
            return false;
        }
        
        $bitrixDateModify = $deal['DATE_MODIFY'] ?? null;
        if (!$bitrixDateModify) {
            return false;
        }
        
        // Get deal from local DB
        $localDeal = DealStageSnapshot::where('deal_id', $dealId)
            ->orderBy('changed_at', 'desc')
            ->first();
        
        if (!$localDeal) {
            return true; // Deal not in DB, consider it modified
        }
        
        $localDateModify = $localDeal->changed_at->format('Y-m-d H:i:s');
        
        // Compare timestamps
        return $bitrixDateModify > $localDateModify;
    }

    /**
     * Синхронизировать отдельную сделку
     */
    private function syncSingleDeal(Bitrix24Client $client, int $dealId): int
    {
        try {
            $batch = [];
            $stageSync = new StageSyncService($client);
            
            // Получаем историю стадий для сделки
            foreach ($client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                if (isset($page['error'])) {
                    $this->error("API error for deal {$dealId}: " . json_encode($page));
                    return 0;
                }
                
                $result = $page['result'] ?? [];
                if (empty($result)) continue;
                
                foreach ($result as $item) {
                    $dealId = (int) ($item['__deal_id'] ?? $item['OWNER_ID'] ?? $item['ENTITY_ID'] ?? $item['DEAL_ID'] ?? 0);
                    $stageId = (string) ($item['__stage_id'] ?? $item['STAGE_ID'] ?? $item['STATUS_ID'] ?? '');
                    $changedAt = $item['__ts'] ?? $item['CREATED_TIME'] ?? $item['CREATED_DATE'] ?? $item['MODIFY_TIME'] ?? null;
                    
                    if (!$dealId || !$stageId || !$changedAt) continue;
                    
                    $changedAt = \Carbon\Carbon::parse($changedAt);
                    $stageName = $stageSync->getStageName($stageId);
                    
                    $batch[] = [
                        'deal_id' => $dealId,
                        'stage_id' => $stageId,
                        'stage_name' => $stageName,
                        'changed_at' => $changedAt,
                        'synced_at' => now(),
                    ];
                }
            }
            
            if (!empty($batch)) {
                // Синхронизируем детали сделки
                $this->syncDealDetails($client, [$dealId]);
                
                // Получаем данные сделки для заполнения новых записей
                $dealData = DealStageSnapshot::where('deal_id', $dealId)
                    ->whereNotNull('deal_title')
                    ->orderBy('changed_at', 'desc')
                    ->first();
                
                // Заполняем новые записи данными сделки
                if ($dealData) {
                    foreach ($batch as &$item) {
                        $item['deal_title'] = $dealData->deal_title;
                        $item['source_description'] = $dealData->source_description;
                        $item['assigned_by_id'] = $dealData->assigned_by_id;
                        $item['category_id'] = $dealData->category_id;
                        $item['source_id'] = $dealData->source_id;
                        $item['city'] = $dealData->city;
                        $item['vacancy_title'] = $dealData->vacancy_title;
                        $item['candidate_name'] = $dealData->candidate_name;
                        $item['customer_name'] = $dealData->customer_name;
                    }
                }
                
                // Сохраняем в БД
                DealStageSnapshot::upsert(
                    $batch,
                    ['deal_id', 'changed_at', 'stage_id'],
                    ['synced_at', 'stage_name', 'deal_title', 'source_description', 'assigned_by_id', 'category_id', 'source_id', 'city', 'vacancy_title', 'candidate_name', 'customer_name']
                );
                
                return count($batch);
            }
            
            return 0;
        } catch (\Exception $e) {
            $this->error("Error syncing deal {$dealId}: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Handle Force Update Details Mode - update details for all existing deals
     */
    private function handleForceUpdateDetails(SyncStatus $status, \Carbon\Carbon $startTime): int
    {
        $this->info("🔄 Force Update Details Mode: Updating details for all existing deals...");
        
        try {
            $client = new Bitrix24Client();
            
            // Get all deal IDs from local DB
            $this->info("Fetching all deal IDs from local DB...");
            $dealIds = DealStageSnapshot::distinct()->pluck('deal_id')->toArray();
            $this->info("Found " . count($dealIds) . " deals in local DB");
            
            if (empty($dealIds)) {
                $this->info("No deals found in local DB");
                $status->update(['status' => 'success']);
                return 0;
            }
            
            // Update details for all deals
            $this->info("Updating details for " . count($dealIds) . " deals...");
            $totalProcessed = 0;
            
            foreach (array_chunk($dealIds, 50) as $chunk) {
                $this->info("Processing chunk of " . count($chunk) . " deals...");
                $this->syncDealDetails($client, $chunk);
                $totalProcessed += count($chunk);
                $this->handleRateLimit();
            }
            
            $finishTime = now();
            $status->update([
                'status' => 'success',
                'last_sync_at' => $finishTime,
                'total_records' => $totalProcessed,
            ]);
            
            $this->info("✅ Force Update Details completed: {$totalProcessed} deals processed in " . $startTime->diffInSeconds($finishTime) . "s");
            return 0;
            
        } catch (\Throwable $e) {
            $status->update(['status' => 'failed', 'errors' => $e->getMessage()]);
            $this->error("Force Update Details failed: " . $e->getMessage());
            return 1;
        }
    }

}

