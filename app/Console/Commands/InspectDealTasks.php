<?php

namespace App\Console\Commands;

use App\Services\Bitrix24Client;
use Carbon\Carbon;
use Illuminate\Console\Command;

class InspectDealTasks extends Command
{
    protected $signature = 'app:inspect-deal-tasks {dealId : ID сделки}';
    protected $description = 'Показывает ВСЕ задачи и результаты по сделке за последние 30 дней';

    public function handle(): int
    {
        $dealId = $this->argument('dealId');
        $client = app(Bitrix24Client::class);
        
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("  ДЕТАЛЬНАЯ ПРОВЕРКА ЗАДАЧ ПО СДЕЛКЕ #{$dealId}");
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        
        // Получаем сделку
        try {
            $dealResponse = $client->get('crm.deal.get', ['ID' => $dealId]);
            $deal = $dealResponse['result'] ?? null;
            
            if (!$deal) {
                $this->error("Сделка не найдена");
                return 1;
            }
            
            $this->line("Название: " . ($deal['TITLE'] ?? 'Не указано'));
            $this->line("Текущая стадия: " . ($deal['STAGE_ID'] ?? 'Не указано'));
            $this->line("UF_CRM_1760529061059 (Интервью проведено): " . ($deal['UF_CRM_1760529061059'] ?? 'не установлено'));
            $this->line("");
            
        } catch (\Exception $e) {
            $this->error("Ошибка получения сделки: " . $e->getMessage());
            return 1;
        }
        
        // Получаем историю стадий за последние 30 дней
        $this->info("📋 ИСТОРИЯ СТАДИЙ ЗА ПОСЛЕДНИЕ 30 ДНЕЙ:");
        $this->line("");
        
        try {
            $thirtyDaysAgo = Carbon::now()->subDays(30);
            
            foreach ($client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                $items = $page['result']['items'] ?? [];
                
                foreach ($items as $item) {
                    $timestamp = $item['__ts'] ?? $item['CREATED_TIME'] ?? $item['CREATED_DATE'] ?? null;
                    if (!$timestamp) continue;
                    
                    $changedAt = Carbon::parse($timestamp);
                    if ($changedAt->lt($thirtyDaysAgo)) continue;
                    
                    $stageId = $item['__stage_id'] ?? $item['STAGE_ID'] ?? 'не указано';
                    $this->line("  {$changedAt->format('Y-m-d H:i:s')} → {$stageId}");
                }
            }
        } catch (\Exception $e) {
            $this->error("Ошибка получения истории стадий: " . $e->getMessage());
        }
        
        $this->line("");
        
        // Получаем ВСЕ задачи по сделке
        $this->info("📝 ВСЕ ЗАДАЧИ ПО СДЕЛКЕ:");
        $this->line("");
        
        try {
            $response = $client->get('tasks.task.list', [
                'filter' => ['UF_CRM_TASK' => 'D_' . $dealId],
                'select' => ['ID', 'TITLE', 'CREATED_DATE', 'CLOSED_DATE', 'RESPONSIBLE_ID', 'STATUS']
            ]);
            
            $tasks = $response['result']['tasks'] ?? [];
            
            if (empty($tasks)) {
                $this->warn("  Задач не найдено");
            } else {
                $this->info("  Найдено задач: " . count($tasks));
                $this->line("");
                
                foreach ($tasks as $task) {
                    $taskId = $task['id'] ?? $task['ID'] ?? null;
                    $taskTitle = $task['title'] ?? $task['TITLE'] ?? 'Без названия';
                    $createdDate = $task['createdDate'] ?? $task['CREATED_DATE'] ?? 'не указано';
                    $closedDate = $task['closedDate'] ?? $task['CLOSED_DATE'] ?? 'не закрыта';
                    $status = $task['status'] ?? $task['STATUS'] ?? 'не указан';
                    
                    $this->line("  ━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");
                    $this->line("  Задача #{$taskId}");
                    $this->line("  Название: {$taskTitle}");
                    $this->line("  Создана: {$createdDate}");
                    $this->line("  Закрыта: {$closedDate}");
                    $this->line("  Статус: {$status}");
                    
                    // Проверяем название на ключевые слова
                    $titleLower = mb_strtolower($taskTitle);
                    if (str_contains($titleLower, 'собеседование')) {
                        $this->line("  🔍 Содержит 'собеседование' → СОБЕСЕДОВАНИЕ С ЗАКАЗЧИКОМ");
                    } elseif (str_contains($titleLower, 'интервью')) {
                        $this->line("  🔍 Содержит 'интервью' → ИНТЕРВЬЮ С HR");
                    }
                    
                    // Получаем результаты задачи
                    if ($taskId) {
                        $resultsResponse = $client->get('tasks.task.result.list', ['taskId' => $taskId]);
                        $results = $resultsResponse['result'] ?? [];
                        
                        if (!empty($results)) {
                            $this->line("  📌 РЕЗУЛЬТАТЫ:");
                            foreach ($results as $result) {
                                $resultText = $result['text'] ?? 'пусто';
                                $resultCreated = $result['createdAt'] ?? $result['CREATED_DATE'] ?? 'не указано';
                                $this->line("    • {$resultCreated}: {$resultText}");
                            }
                        } else {
                            $this->line("  📌 Результатов нет");
                        }
                    }
                    
                    $this->line("");
                }
            }
            
        } catch (\Exception $e) {
            $this->error("Ошибка получения задач: " . $e->getMessage());
            return 1;
        }
        
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        
        return 0;
    }
}

