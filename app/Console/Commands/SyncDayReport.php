<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use App\Services\Bitrix24Client;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SyncDayReport extends Command
{
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // КОМАНДА ДЛЯ СИНХРОНИЗАЦИИ ДАННЫХ ЗА ДЕНЬ (ДЛЯ ОТЧЕТА)
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // Назначение: синхронизирует ВСЕ данные за указанный день из Bitrix24 в БД
    // - Сделки (crm.deal.list)
    // - История стадий (crm.stagehistory.list)
    // - Задачи (tasks.task.list)
    // - Результаты задач (tasks.task.result.list)
    // - Детали контактов (crm.contact.get)
    // - Имена пользователей (user.get)
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // Использование:
    // php artisan app:sync-day-report 2025-11-12
    // ИЛИ добавить в cron:
    // 0 15 * * * cd /var/www/hr-filament-app && php artisan app:sync-day-report $(date +\%Y-\%m-\%d)
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    
    protected $signature = 'app:sync-day-report {date : Дата в формате Y-m-d}';
    protected $description = 'Синхронизирует все данные за день из Bitrix24 в БД (для детального отчета)';

    private array $userCache = [];

    public function handle(): int
    {
        $date = $this->argument('date');
        
        try {
            Carbon::parse($date);
        } catch (\Exception $e) {
            $this->error("Неверный формат даты. Используйте Y-m-d (например: 2025-11-12)");
            return 1;
        }

        $startTime = now();
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("  СИНХРОНИЗАЦИЯ ДАННЫХ ЗА {$date}");
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("Начало: {$startTime->format('Y-m-d H:i:s')}");
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ШАГ 1: УДАЛЯЕМ СТАРЫЕ ДАННЫЕ ЗА ЭТОТ ДЕНЬ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // Перед синхронизацией удаляем все записи за этот день, чтобы избежать дублей
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $this->info("\n[1/3] Удаление старых записей за {$date}...");
        $deleted = DB::table('deal_stage_snapshots')
            ->whereDate('changed_at', $date)
            ->delete();
        $this->info("✓ Удалено записей: {$deleted}");

        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ШАГ 2: ПОЛУЧАЕМ ВСЕ СДЕЛКИ ЗА ДЕНЬ ИЗ BITRIX24
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // Запрашиваем сделки измененные в этот день через DATE_MODIFY (как в syncDayDeals)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $this->info("\n[2/3] Получение списка сделок за {$date} из Bitrix24...");
        
        $client = app(Bitrix24Client::class);
        $nextDay = Carbon::parse($date)->addDay()->format('Y-m-d');
        
        $filter = [
            '>=DATE_MODIFY' => $date . 'T00:00:00',
            '<DATE_MODIFY' => $nextDay . 'T00:00:00',
        ];
        
        $dealIds = [];
        $start = 0;
        
        do {
            $response = $client->get('crm.deal.list', [
                'filter' => $filter,
                'select' => ['ID'],
                'start' => $start,
            ]);
            
            if (isset($response['error'])) {
                $this->error("Ошибка API Bitrix24: " . json_encode($response));
                return 1;
            }
            
            $items = $response['result'] ?? [];
            if (empty($items)) {
                break;
            }
            
            foreach ($items as $item) {
                $dealIds[] = (int) $item['ID'];
            }
            
            $start += 50;
        } while (count($items) === 50);
        
        $this->info("✓ Найдено сделок с активностью за день: " . count($dealIds));

        if (empty($dealIds)) {
            $this->warn("Нет сделок с активностью за {$date}");
            return 0;
        }

        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ШАГ 3: СИНХРОНИЗИРУЕМ КАЖДУЮ СДЕЛКУ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // Для каждой сделки:
        // - Получаем детали сделки (crm.deal.get)
        // - Получаем историю стадий (crm.stagehistory.list)
        // - Получаем задачи за день (tasks.task.list)
        // - Проверяем результаты задач (tasks.task.result.list)
        // - Определяем тип интервью (обычное или с заказчиком)
        // - Сохраняем всё в БД
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $this->info("\n[3/3] Синхронизация деталей сделок...");
        
        $progressBar = $this->output->createProgressBar(count($dealIds));
        $progressBar->start();
        
        $synced = 0;
        $errors = 0;
        
        foreach ($dealIds as $dealId) {
            try {
                $this->syncSingleDeal($client, $dealId, $date);
                $synced++;
            } catch (\Exception $e) {
                $errors++;
                $this->newLine();
                $this->error("Ошибка синхронизации сделки #{$dealId}: " . $e->getMessage());
            }
            
            $progressBar->advance();
        }
        
        $progressBar->finish();
        $this->newLine(2);

        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ИТОГИ СИНХРОНИЗАЦИИ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $endTime = now();
        $duration = $startTime->diffInSeconds($endTime);
        
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("  СИНХРОНИЗАЦИЯ ЗАВЕРШЕНА");
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("Успешно синхронизировано: {$synced}");
        $this->info("Ошибок: {$errors}");
        $this->info("Время выполнения: {$duration} сек");
        $this->info("Окончание: {$endTime->format('Y-m-d H:i:s')}");
        $this->info("═══════════════════════════════════════════════════════════════════════════════");

        return $errors > 0 ? 1 : 0;
    }

    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // СИНХРОНИЗАЦИЯ ОДНОЙ СДЕЛКИ
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // Получает из Bitrix24 и сохраняет в БД:
    // 1. Детали сделки (название, ответственный, город, вакансия, заказчик)
    // 2. Контакт кандидата (телефон)
    // 3. История стадий за день
    // 4. Задачи за день с результатами
    // 5. Определяет тип интервью (обычное / с заказчиком)
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    private function syncSingleDeal(Bitrix24Client $client, int $dealId, string $date): void
    {
        $dayStart = Carbon::parse($date)->startOfDay();
        $dayEnd = Carbon::parse($date)->endOfDay();

        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ ДЕТАЛИ СДЕЛКИ ИЗ BITRIX24
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $dealResponse = $client->get('crm.deal.get', ['ID' => $dealId]);
        $deal = $dealResponse['result'] ?? null;
        
        if (!$deal) {
            throw new \Exception("Сделка не найдена в Bitrix24");
        }

        $assignedById = $deal['ASSIGNED_BY_ID'] ?? null;
        $assignedByName = $this->resolveUserName((string) $assignedById);
        
        $contactId = $deal['CONTACT_ID'] ?? null;
        $dealPhone = '';
        
        // Получаем телефон контакта
        if ($contactId) {
            $contactResponse = $client->get('crm.contact.get', ['ID' => $contactId]);
            $contact = $contactResponse['result'] ?? [];
            if (!empty($contact)) {
                $phones = $contact['PHONE'] ?? [];
                if (!empty($phones) && is_array($phones)) {
                    $dealPhone = $phones[0]['VALUE'] ?? '';
                }
            }
        }
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ ВНУТРЕННЕГО ЗАКАЗЧИКА (ID и ИМЯ)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // UF_CRM_1731319113 - это ID пользователя (заказчика)
        // Используется для определения типа интервью:
        // - Если исполнитель задачи = заказчик → "Собеседование с заказчиком"
        // - Если исполнитель задачи != заказчик → "Обычное интервью"
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $customerUserId = $deal['UF_CRM_1731319113'] ?? null;
        $customerName = $customerUserId ? $this->resolveUserName((string) $customerUserId) : '';

        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ ИСТОРИЮ СТАДИЙ ЗА ДЕНЬ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $stageHistory = [];
        foreach ($client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
            foreach ($page['result']['items'] ?? [] as $item) {
                $createdTime = Carbon::parse($item['CREATED_TIME']);
                if ($createdTime->between($dayStart, $dayEnd)) {
                    $stageHistory[] = [
                        'stage_id' => $item['STAGE_ID'],
                        'changed_at' => $createdTime,
                    ];
                }
            }
        }

        if (empty($stageHistory)) {
            // Нет стадий за этот день - пропускаем
            return;
        }

        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ ЗАДАЧИ ЗА ДЕНЬ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $tasksResponse = $client->get('tasks.task.list', [
            'filter' => [
                'UF_CRM_TASK' => 'D_' . $dealId,
                '>=CLOSED_DATE' => $dayStart->format('Y-m-d\TH:i:s'),
                '<CLOSED_DATE' => $dayEnd->format('Y-m-d\TH:i:s'),
            ],
            'select' => ['ID', 'TITLE', 'CLOSED_DATE', 'RESPONSIBLE_ID']
        ]);

        $tasks = $tasksResponse['result']['tasks'] ?? [];

        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ОПРЕДЕЛЯЕМ "СОБЕСЕДОВАНИЕ С ЗАКАЗЧИКОМ"
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // КРИТЕРИИ (ВСЕ УСЛОВИЯ ДОЛЖНЫ ВЫПОЛНЯТЬСЯ):
        // 1. Задача ЗАВЕРШЕНА за этот день (CLOSED_DATE в диапазоне дня)
        // 2. В НАЗВАНИИ задачи есть слово "собеседование" (регистр не важен)
        // 3. У задачи ЕСТЬ РЕЗУЛЬТАТ (tasks.task.result.list не пустой)
        // 
        // ВАЖНО:
        // - НЕ проверяем кто исполнитель (может быть HR или заказчик)
        // - НЕ проверяем кто записал результат (может быть любой)
        // - Задача "Изучите резюме" НЕ считается (нет "собеседование" в названии)
        // - Задача "Проведите собеседование с кандидатом" → ДА, считается
        // - Задача "Интервью с кандидатом" → НЕТ (это НЕ собеседование с заказчиком)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $clientInterviewCompleted = false;
        
        foreach ($tasks as $task) {
            // Bitrix24 API возвращает смешанные ключи: id/ID, title/TITLE
            $taskId = $task['id'] ?? $task['ID'] ?? null;
            $taskTitle = mb_strtolower($task['title'] ?? $task['TITLE'] ?? '');
            
            if (!$taskId) {
                continue;
            }
            
            // Проверяем есть ли результат у задачи
            $taskResultsResponse = $client->get('tasks.task.result.list', [
                'taskId' => $taskId,
            ]);

            $taskResults = $taskResultsResponse['result'] ?? [];
            $hasResult = !empty($taskResults);
            
            if (!$hasResult) {
                continue;
            }
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ПРОВЕРЯЕМ НАЗВАНИЕ ЗАДАЧИ
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // Если в названии НЕТ слова "собеседование" - пропускаем
            // Примеры:
            // ✓ "Проведите собеседование с кандидатом Иванов"
            // ✓ "Собеседование с кандидатом Петров"
            // ✗ "Изучите резюме кандидата Сидоров"
            // ✗ "Интервью с кандидатом"
            // 
            // ВАЖНО: результат может записать HR или заказчик - НЕ ВАЖНО кто
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            if (str_contains($taskTitle, 'собеседование')) {
                $clientInterviewCompleted = true;
                break;
            }
        }
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // СОХРАНЯЕМ ВСЕ СТАДИИ ЗА ДЕНЬ В БД
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // Для каждого перехода стадии создаем запись в deal_stage_snapshots
        // Все поля заполняем одинаково (детали сделки), отличается только stage_id и changed_at
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        foreach ($stageHistory as $stage) {
            DealStageSnapshot::create([
                'deal_id' => $dealId,
                'stage_id' => $stage['stage_id'],
                'changed_at' => $stage['changed_at'],
                'deal_title' => $deal['TITLE'] ?? '',
                'assigned_by_id' => $assignedById,
                'assigned_by_name' => $assignedByName,
                'category_id' => $deal['CATEGORY_ID'] ?? null,
                'city' => $deal['UF_CRM_VAC_CITY'] ?? '',
                'vacancy_title' => $deal['UF_CRM_HH_TITLE_VACANCY'] ?? '',
                'customer_name' => $customerName,
                'deal_phone' => $dealPhone,
                'uf_crm_selected' => $deal['UF_CRM_1758696624647'] ?? null,
                'interview_completed' => $this->normalizeBoolean($deal['UF_CRM_1760529061059'] ?? null),
                'client_interview_completed' => $clientInterviewCompleted,
            ]);
        }
    }

    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // ПОЛУЧЕНИЕ ИМЕНИ ПОЛЬЗОВАТЕЛЯ ПО ID (С КЭШИРОВАНИЕМ)
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    private function resolveUserName(string $userId): string
    {
        if (empty($userId)) {
            return '';
        }

        if (isset($this->userCache[$userId])) {
            return $this->userCache[$userId];
        }

        $client = app(Bitrix24Client::class);
        $userResponse = $client->get('user.get', ['ID' => $userId]);
        $user = $userResponse['result'][0] ?? null;

        if ($user) {
            $name = trim(($user['NAME'] ?? '') . ' ' . ($user['LAST_NAME'] ?? ''));
            $this->userCache[$userId] = $name;
            return $name;
        }

        return '';
    }

    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // НОРМАЛИЗАЦИЯ БУЛЕВЫХ ЗНАЧЕНИЙ BITRIX24
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    // Bitrix24 возвращает булевы значения как: true/false/"1"/"0"/"Y"/"N"/1/0
    // Приводим всё к единому формату: true/false
    // ═══════════════════════════════════════════════════════════════════════════════════════════════════
    private function normalizeBoolean($value): bool
    {
        if ($value === null) {
            return false;
        }
        
        if (is_bool($value)) {
            return $value;
        }
        
        if (is_string($value)) {
            return in_array(strtolower($value), ['true', '1', 'y', 'yes'], true);
        }
        
        return (bool) $value;
    }
}

