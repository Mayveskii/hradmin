<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Carbon\Carbon;

class InvestigateInterviewData extends Command
{
    protected $signature = 'app:investigate-interview {dealId} {--date=}';
    protected $description = 'Глубокий анализ сделки для поиска источника данных об интервью с HR';

    private $bitrixUrl;

    public function __construct()
    {
        parent::__construct();
        $this->bitrixUrl = rtrim(env('B24_BASE_URL'), '/');
    }

    public function handle()
    {
        $dealId = $this->argument('dealId');
        $date = $this->option('date') ?: now()->format('Y-m-d');
        
        $this->info("═══════════════════════════════════════════════════════════════");
        $this->info("🔍 ГЛУБОКИЙ АНАЛИЗ СДЕЛКИ #{$dealId} ЗА ДАТУ {$date}");
        $this->info("═══════════════════════════════════════════════════════════════\n");

        // 1. Основные данные сделки
        $this->section1_DealFields($dealId);
        
        // 2. История изменения поля interview_completed
        $this->section2_FieldHistory($dealId, $date);
        
        // 3. Все задачи
        $this->section3_Tasks($dealId, $date);
        
        // 4. Все активности
        $this->section4_Activities($dealId, $date);
        
        // 5. Timeline события
        $this->section5_Timeline($dealId, $date);
        
        $this->info("\n═══════════════════════════════════════════════════════════════");
        $this->info("✅ АНАЛИЗ ЗАВЕРШЕН");
        $this->info("═══════════════════════════════════════════════════════════════");
    }

    private function section1_DealFields($dealId)
    {
        $this->info("1️⃣ ПОЛЯ СДЕЛКИ:");
        $this->info("─────────────────────────────────────────────────────────────");
        
        $response = Http::get("{$this->bitrixUrl}/crm.deal.get", [
            'id' => $dealId,
        ]);

        if (!$response->successful()) {
            $this->error("Ошибка получения данных сделки");
            return;
        }

        $deal = $response->json()['result'] ?? [];
        
        $this->line("ID: {$deal['ID']}");
        $this->line("Название: {$deal['TITLE']}");
        $this->line("Стадия: {$deal['STAGE_ID']}");
        $this->line("Ответственный: {$deal['ASSIGNED_BY_ID']}");
        
        $this->newLine();
        $this->line("🎯 КЛЮЧЕВЫЕ ПОЛЯ ДЛЯ ИНТЕРВЬЮ:");
        
        // Все UF поля что могут быть связаны с интервью
        $interviewFields = [
            'UF_CRM_1668518016' => 'interview_completed (основное)',
            'UF_CRM_1668518134' => 'client_interview_completed',
            'UF_CRM_1731319113' => 'customer_name (заказчик)',
        ];
        
        foreach ($interviewFields as $field => $description) {
            $value = $deal[$field] ?? 'НЕТ';
            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPING_UNICODE);
            }
            $this->line("  • {$description}: {$value}");
        }
        
        $this->newLine();
    }

    private function section2_FieldHistory($dealId, $date)
    {
        $this->info("2️⃣ ИСТОРИЯ ИЗМЕНЕНИЯ ПОЛЯ interview_completed:");
        $this->info("─────────────────────────────────────────────────────────────");
        
        // Пробуем получить историю изменений через crm.timeline.list
        $response = Http::get("{$this->bitrixUrl}/crm.timeline.list", [
            'filter' => [
                'ENTITY_ID' => $dealId,
                'ENTITY_TYPE_ID' => 2, // 2 = deal
            ],
            'select' => ['*'],
        ]);

        if ($response->successful()) {
            $items = $response->json()['result'] ?? [];
            
            $fieldChanges = array_filter($items, function($item) {
                return isset($item['TYPE_ID']) && $item['TYPE_ID'] == 7; // 7 = modification
            });
            
            if (empty($fieldChanges)) {
                $this->line("❌ История изменений полей не найдена через timeline");
            } else {
                foreach ($fieldChanges as $change) {
                    $created = Carbon::parse($change['CREATED'])->format('Y-m-d H:i:s');
                    $this->line("  📅 {$created}: " . json_encode($change, JSON_UNESCAPING_UNICODE));
                }
            }
        } else {
            $this->line("❌ Не удалось получить timeline");
        }
        
        $this->newLine();
    }

    private function section3_Tasks($dealId, $date)
    {
        $this->info("3️⃣ ЗАДАЧИ ПО СДЕЛКЕ ЗА {$date}:");
        $this->info("─────────────────────────────────────────────────────────────");
        
        $response = Http::get("{$this->bitrixUrl}/tasks.task.list", [
            'filter' => [
                'UF_CRM_TASK' => "D_{$dealId}",
            ],
            'select' => ['ID', 'TITLE', 'DESCRIPTION', 'CREATED_DATE', 'CLOSED_DATE', 'STATUS', 'CREATED_BY', 'RESPONSIBLE_ID', 'TAGS'],
        ]);

        if (!$response->successful()) {
            $this->error("Ошибка получения задач");
            return;
        }

        $tasks = $response->json()['result']['tasks'] ?? [];
        
        if (empty($tasks)) {
            $this->line("❌ Задач не найдено");
        } else {
            foreach ($tasks as $task) {
                $created = $task['createdDate'] ?? 'N/A';
                $closed = $task['closedDate'] ?? 'не закрыта';
                $title = $task['title'] ?? '';
                $description = $task['description'] ?? '';
                $tags = is_array($task['tags'] ?? null) ? implode(', ', $task['tags']) : '';
                
                $this->line("\n  📋 Задача #{$task['id']}:");
                $this->line("     Название: {$title}");
                $this->line("     Описание: " . mb_substr(strip_tags($description), 0, 100) . '...');
                $this->line("     Теги: {$tags}");
                $this->line("     Создана: {$created}");
                $this->line("     Закрыта: {$closed}");
                $this->line("     Создатель: {$task['createdBy']}");
                $this->line("     Исполнитель: {$task['responsibleId']}");
                
                // Проверяем ключевые слова
                $keywords = ['интервью', 'собеседование', 'interview', 'hr'];
                $found = [];
                foreach ($keywords as $keyword) {
                    if (mb_stripos($title . ' ' . $description, $keyword) !== false) {
                        $found[] = $keyword;
                    }
                }
                if (!empty($found)) {
                    $this->line("     🎯 КЛЮЧЕВЫЕ СЛОВА: " . implode(', ', $found));
                }
            }
        }
        
        $this->newLine();
    }

    private function section4_Activities($dealId, $date)
    {
        $this->info("4️⃣ АКТИВНОСТИ ПО СДЕЛКЕ ЗА {$date}:");
        $this->info("─────────────────────────────────────────────────────────────");
        
        $startDate = Carbon::parse($date)->startOfDay()->toIso8601String();
        $endDate = Carbon::parse($date)->endOfDay()->toIso8601String();
        
        $response = Http::get("{$this->bitrixUrl}/crm.activity.list", [
            'filter' => [
                'OWNER_TYPE_ID' => 2, // deal
                'OWNER_ID' => $dealId,
                '>=CREATED' => $startDate,
                '<=CREATED' => $endDate,
            ],
            'select' => ['*'],
        ]);

        if (!$response->successful()) {
            $this->error("Ошибка получения активностей");
            return;
        }

        $activities = $response->json()['result'] ?? [];
        
        if (empty($activities)) {
            $this->line("❌ Активностей за {$date} не найдено");
        } else {
            foreach ($activities as $activity) {
                $type = $this->getActivityTypeName($activity['TYPE_ID'] ?? 0);
                $direction = $this->getDirectionName($activity['DIRECTION'] ?? 0);
                $subject = $activity['SUBJECT'] ?? '';
                $description = $activity['DESCRIPTION'] ?? '';
                $created = $activity['CREATED'] ?? '';
                $author = $activity['AUTHOR_ID'] ?? '';
                $responsible = $activity['RESPONSIBLE_ID'] ?? '';
                
                $this->line("\n  📞 Активность #{$activity['ID']}:");
                $this->line("     Тип: {$type} ({$direction})");
                $this->line("     Тема: {$subject}");
                $this->line("     Описание: " . mb_substr(strip_tags($description), 0, 100));
                $this->line("     Создана: {$created}");
                $this->line("     Автор: {$author}");
                $this->line("     Ответственный: {$responsible}");
                
                // Ищем ключевые слова
                $keywords = ['интервью', 'собеседование', 'interview', 'hr'];
                $found = [];
                foreach ($keywords as $keyword) {
                    if (mb_stripos($subject . ' ' . $description, $keyword) !== false) {
                        $found[] = $keyword;
                    }
                }
                if (!empty($found)) {
                    $this->line("     🎯 КЛЮЧЕВЫЕ СЛОВА: " . implode(', ', $found));
                }
            }
        }
        
        $this->newLine();
    }

    private function section5_Timeline($dealId, $date)
    {
        $this->info("5️⃣ TIMELINE СОБЫТИЯ ЗА {$date}:");
        $this->info("─────────────────────────────────────────────────────────────");
        
        $response = Http::get("{$this->bitrixUrl}/crm.timeline.list", [
            'filter' => [
                'ENTITY_ID' => $dealId,
                'ENTITY_TYPE_ID' => 2,
            ],
            'select' => ['*'],
        ]);

        if (!$response->successful()) {
            $this->error("Ошибка получения timeline");
            return;
        }

        $items = $response->json()['result'] ?? [];
        
        // Фильтруем по дате
        $filtered = array_filter($items, function($item) use ($date) {
            $created = Carbon::parse($item['CREATED'] ?? '1970-01-01');
            return $created->format('Y-m-d') === $date;
        });
        
        if (empty($filtered)) {
            $this->line("❌ События в timeline за {$date} не найдены");
        } else {
            foreach ($filtered as $item) {
                $typeId = $item['TYPE_ID'] ?? 0;
                $typeName = $this->getTimelineTypeName($typeId);
                $created = $item['CREATED'] ?? '';
                
                $this->line("\n  🔔 Timeline #{$item['ID']}:");
                $this->line("     Тип: {$typeName} (TYPE_ID={$typeId})");
                $this->line("     Создано: {$created}");
                $this->line("     Данные: " . json_encode($item, JSON_UNESCAPING_UNICODE | JSON_PRETTY_PRINT));
            }
        }
        
        $this->newLine();
    }

    private function getActivityTypeName($typeId)
    {
        $types = [
            1 => 'Звонок',
            2 => 'Встреча',
            3 => 'Задача',
            4 => 'Email',
            6 => 'Письмо',
        ];
        return $types[$typeId] ?? "Неизвестно ({$typeId})";
    }

    private function getDirectionName($direction)
    {
        $directions = [
            0 => 'Неопределено',
            1 => 'Входящее',
            2 => 'Исходящее',
        ];
        return $directions[$direction] ?? "Неизвестно ({$direction})";
    }

    private function getTimelineTypeName($typeId)
    {
        $types = [
            1 => 'Создание',
            2 => 'Активность',
            3 => 'Комментарий',
            4 => 'Документ',
            5 => 'Email',
            6 => 'Звонок',
            7 => 'Изменение',
            8 => 'Задача',
        ];
        return $types[$typeId] ?? "Неизвестно";
    }
}

