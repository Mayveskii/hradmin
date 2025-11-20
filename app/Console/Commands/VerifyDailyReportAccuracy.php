<?php

namespace App\Console\Commands;

use App\Services\Bitrix24Client;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class VerifyDailyReportAccuracy extends Command
{
    /**
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * КОМАНДА ПРОВЕРКИ ТОЧНОСТИ ЕЖЕДНЕВНОГО ОТЧЁТА
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * Проверяет каждую галочку в отчёте DetailedDailyReportExport
     * Сравнивает что показывает отчёт VS что должно быть по данным из Bitrix24
     * 
     * Использование:
     * php artisan app:verify-daily-report-accuracy 2025-11-17 --responsible=4826
     * php artisan app:verify-daily-report-accuracy 2025-11-17 --responsible-name="Пономарёва"
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     */
    
    protected $signature = 'app:verify-daily-report-accuracy 
                            {date : Дата отчёта Y-m-d} 
                            {--responsible= : ID ответственного}
                            {--responsible-name= : Имя ответственного (поиск по LIKE)}';
    
    protected $description = 'Проверяет точность всех галочек в детальном ежедневном отчёте';

    private Bitrix24Client $client;
    private array $discrepancies = [];
    private int $totalChecks = 0;
    private int $correctChecks = 0;
    private string $date;  // Добавлено для метода hasInterviewOnDate()

    public function handle(): int
    {
        $this->date = $this->argument('date');
        $date = $this->date;
        $responsibleId = $this->option('responsible');
        $responsibleName = $this->option('responsible-name');
        
        try {
            Carbon::parse($date);
        } catch (\Exception $e) {
            $this->error("Неверный формат даты. Используйте Y-m-d");
            return 1;
        }

        $this->client = app(Bitrix24Client::class);
        
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("  ПРОВЕРКА ТОЧНОСТИ ОТЧЁТА ЗА {$date}");
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ СПИСОК СДЕЛОК ИЗ ОТЧЁТА (КАК В DetailedDailyReportExport::collection)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $dealsQuery = DB::table('deal_stage_snapshots')
            ->select('deal_id')
            ->whereDate('changed_at', $date);
        
        if ($responsibleId) {
            $dealsQuery->where('assigned_by_id', $responsibleId);
        }
        
        if ($responsibleName) {
            $dealsQuery->where('assigned_by_name', 'LIKE', "%{$responsibleName}%");
        }
        
        $dealIds = $dealsQuery->distinct()->pluck('deal_id')->toArray();
        
        if (empty($dealIds)) {
            $this->warn("Сделки не найдены в отчёте за {$date}");
            return 0;
        }
        
        $this->info("Найдено сделок в отчёте: " . count($dealIds));
        $this->info("");
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПРОВЕРЯЕМ КАЖДУЮ СДЕЛКУ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $progressBar = $this->output->createProgressBar(count($dealIds));
        $progressBar->start();
        
        foreach ($dealIds as $dealId) {
            $this->verifyDeal($dealId, $date);
            $progressBar->advance();
        }
        
        $progressBar->finish();
        $this->newLine(2);
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ИТОГОВЫЙ ОТЧЁТ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("  ИТОГИ ПРОВЕРКИ");
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("Проверено сделок: " . count($dealIds));
        $this->info("Всего проверок галочек: {$this->totalChecks}");
        $this->info("Правильных: {$this->correctChecks}");
        $this->info("Ошибок: " . count($this->discrepancies));
        
        $accuracy = $this->totalChecks > 0 ? round(($this->correctChecks / $this->totalChecks) * 100, 2) : 0;
        $this->info("Точность: {$accuracy}%");
        $this->info("═══════════════════════════════════════════════════════════════════════════════");
        
        if (!empty($this->discrepancies)) {
            $this->newLine();
            $this->error("ОБНАРУЖЕНЫ РАСХОЖДЕНИЯ:");
            $this->newLine();
            
            foreach ($this->discrepancies as $disc) {
                $this->line("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");
                $this->line("Сделка #{$disc['deal_id']}: {$disc['name']}");
                $this->line("Колонка: {$disc['column']}");
                $this->line("  В отчёте: " . ($disc['report_value'] ? '✓' : 'пусто'));
                $this->line("  Должно быть: " . ($disc['expected_value'] ? '✓' : 'пусто'));
                $this->line("  Причина: {$disc['reason']}");
            }
        } else {
            $this->newLine();
            $this->info("✅ ВСЕ ГАЛОЧКИ ПРАВИЛЬНЫЕ! Расхождений не обнаружено.");
        }
        
        return count($this->discrepancies) > 0 ? 1 : 0;
    }

    /**
     * Проверяет одну сделку - сравнивает что в отчёте VS что должно быть
     */
    private function verifyDeal(int $dealId, string $date): void
    {
        try {
            $dayStart = Carbon::parse($date)->startOfDay();
            $dayEnd = Carbon::parse($date)->endOfDay();
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ЧТО ПОКАЗЫВАЕТ ОТЧЁТ (из БД)
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            $latestDealRow = DB::table('deal_stage_snapshots')
                ->where('deal_id', $dealId)
                ->whereDate('changed_at', $date)
                ->orderBy('changed_at', 'desc')
                ->first();
            
            if (!$latestDealRow) {
                return;
            }
            
            // Стадии за день из БД (как в отчёте строка 157-163)
            $stagesFromDB = DB::table('deal_stage_snapshots')
                ->where('deal_id', $dealId)
                ->whereDate('changed_at', $date)
                ->whereRaw("EXTRACT(HOUR FROM changed_at) + EXTRACT(MINUTE FROM changed_at) + EXTRACT(SECOND FROM changed_at) > 0")
                ->orderBy('changed_at', 'asc')
                ->pluck('stage_id')
                ->toArray();
            
            // Фильтруем дневные переходы (06:00+) как в отчёте
            $stageTransitions = DB::table('deal_stage_snapshots')
                ->where('deal_id', $dealId)
                ->whereDate('changed_at', $date)
                ->whereRaw("EXTRACT(HOUR FROM changed_at) + EXTRACT(MINUTE FROM changed_at) + EXTRACT(SECOND FROM changed_at) > 0")
                ->get(['stage_id', 'changed_at']);
            
            $dayTimeStages = $stageTransitions->filter(function($t) {
                return Carbon::parse($t->changed_at)->hour >= 6;
            })->pluck('stage_id')->toArray();
            
            // Что показывает отчёт (применяем ТУ ЖЕ логику что в DetailedDailyReportExport)
            $wasMovedFromNew = in_array('C1:NEW', $stagesFromDB) && count($stagesFromDB) > 1;
            $reportShows = [
                'viewed' => $wasMovedFromNew, // Просмотрено ТОЛЬКО если переход из NEW в этот день
                'not_reached' => in_array('C1:UC_C6GKX5', $stagesFromDB), // строка 235
                'selected' => $this->isSelectedInReport($latestDealRow, $stagesFromDB), // строки 206-208
                'interview_completed' => (bool)$latestDealRow->interview_completed, // строка 170
                'passed_to_client' => in_array('C1:1', $stagesFromDB), // строка 238
                'interview_scheduled' => in_array('C1:3', $stagesFromDB), // строка 239
                'client_interview' => (bool)$latestDealRow->client_interview_completed, // строка 173
                'offer_made' => in_array('C1:6', $stagesFromDB), // строка 241
                'hired' => in_array('C1:WON', $stagesFromDB), // строка 242
                'rejected_after_response' => in_array('C1:LOSE', $stagesFromDB), // строка 243
                'rejected_after_interview' => in_array('C1:14', $stagesFromDB), // строка 244
                'rejected_no_contact' => in_array('C1:13', $stagesFromDB), // строка 245
                'rejected_by_candidate' => in_array('C1:9', $stagesFromDB), // строка 246
            ];
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // ЧТО ДОЛЖНО БЫТЬ (запрашиваем из Bitrix24)
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            
            // 1. История стадий из Bitrix24
            $stageHistoryB24 = $this->getStageHistoryFromB24($dealId, $dayStart, $dayEnd);
            $stagesFromB24 = array_column($stageHistoryB24, 'stage_id');
            
            // Фильтруем "дневные" переходы (после 06:00) - как в отчете
            $dayTimeStagesB24 = array_filter($stageHistoryB24, function($item) {
                return $item['changed_at']->hour >= 6;
            });
            $dayTimeStagesB24 = array_column($dayTimeStagesB24, 'stage_id');
            
            // 2. Задачи из Bitrix24
            $tasksFromB24 = $this->getTasksFromB24($dealId, $dayStart, $dayEnd);
            
            // 3. Определяем что ДОЛЖНО быть
            // "Просмотрено" = переход из NEW в другую стадию (ТОЛЬКО первичный переход!)
            $wasMovedFromNewB24 = in_array('C1:NEW', $stagesFromB24) && count($stagesFromB24) > 1;
            $shouldBe = [
                'viewed' => $wasMovedFromNewB24, // Просмотрено ТОЛЬКО если переход из NEW в этот день
                'not_reached' => in_array('C1:UC_C6GKX5', $stagesFromB24),
                'selected' => $this->shouldBeSelected($dealId, $stagesFromB24, $tasksFromB24),
                'interview_completed' => $this->hasInterviewOnDate($dealId, $this->date),  // ✅ Проверяем поле UF_CRM_1731322785
                'passed_to_client' => in_array('C1:1', $stagesFromB24),
                'interview_scheduled' => in_array('C1:3', $stagesFromB24),
                'client_interview' => $this->hasClientInterview($tasksFromB24),
                'offer_made' => in_array('C1:6', $stagesFromB24),
                'hired' => in_array('C1:WON', $stagesFromB24),
                'rejected_after_response' => in_array('C1:LOSE', $stagesFromB24),
                'rejected_after_interview' => in_array('C1:14', $stagesFromB24),
                'rejected_no_contact' => in_array('C1:13', $stagesFromB24),
                'rejected_by_candidate' => in_array('C1:9', $stagesFromB24),
            ];
            
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            // СРАВНИВАЕМ
            // ═══════════════════════════════════════════════════════════════════════════════════════════
            $columnNames = [
                'viewed' => 'Просмотрено',
                'not_reached' => 'Не дозвонились',
                'selected' => 'Отобрано',
                'interview_completed' => 'Интервью проведено',
                'passed_to_client' => 'Передано на рассмотрение',
                'interview_scheduled' => 'Собеседование запланировано',
                'client_interview' => 'Собеседование с заказчиком',
                'offer_made' => 'Предложение о работе',
                'hired' => 'Трудоустройство',
                'rejected_after_response' => 'Отказ после отклика',
                'rejected_after_interview' => 'Отказ после интервью',
                'rejected_no_contact' => 'Отказ/Не выходит на связь',
                'rejected_by_candidate' => 'Отказ кандидата',
            ];
            
            foreach ($columnNames as $key => $columnName) {
                $this->totalChecks++;
                
                if ($reportShows[$key] !== $shouldBe[$key]) {
                    // РАСХОЖДЕНИЕ!
                    $reason = $this->getReason($key, $stagesFromDB, $stagesFromB24, $tasksFromB24, $latestDealRow);
                    
                    $this->discrepancies[] = [
                        'deal_id' => $dealId,
                        'name' => $latestDealRow->deal_title ?? "Сделка #{$dealId}",
                        'column' => $columnName,
                        'report_value' => $reportShows[$key],
                        'expected_value' => $shouldBe[$key],
                        'reason' => $reason,
                    ];
                } else {
                    $this->correctChecks++;
                }
            }
            
        } catch (\Exception $e) {
            $this->warn("Ошибка проверки сделки #{$dealId}: " . $e->getMessage());
        }
    }

    /**
     * Получить историю стадий из Bitrix24 за день (с временными метками)
     */
    private function getStageHistoryFromB24(int $dealId, Carbon $dayStart, Carbon $dayEnd): array
    {
        $stages = [];
        
        try {
            foreach ($this->client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                if (isset($page['error'])) {
                    break;
                }
                
                $items = $page['result']['items'] ?? ($page['result'] ?? []);
                if (!is_array($items)) {
                    continue;
                }
                
                foreach ($items as $item) {
                    $timestamp = $item['__ts'] ?? $item['CREATED_TIME'] ?? $item['CREATED_DATE'] ?? null;
                    if (!$timestamp) {
                        continue;
                    }
                    
                    $changedAt = Carbon::parse($timestamp);
                    if ($changedAt->between($dayStart, $dayEnd)) {
                        $stageId = $item['__stage_id'] ?? $item['STAGE_ID'] ?? $item['STATUS_ID'] ?? null;
                        if ($stageId) {
                            $stages[] = [
                                'stage_id' => $stageId,
                                'changed_at' => $changedAt,
                            ];
                        }
                    }
                }
            }
        } catch (\Exception $e) {
            // Игнорируем ошибки
        }
        
        return $stages;
    }

    /**
     * Получить задачи из Bitrix24 за день
     */
    private function getTasksFromB24(int $dealId, Carbon $dayStart, Carbon $dayEnd): array
    {
        $tasks = [];
        
        try {
            $response = $this->client->get('tasks.task.list', [
                'filter' => [
                    'UF_CRM_TASK' => 'D_' . $dealId,
                    '>=CLOSED_DATE' => $dayStart->format('Y-m-d\TH:i:s'),
                    '<CLOSED_DATE' => $dayEnd->format('Y-m-d\TH:i:s'),
                ],
                'select' => ['ID', 'TITLE', 'CLOSED_DATE']
            ]);
            
            $taskList = $response['result']['tasks'] ?? [];
            
            foreach ($taskList as $task) {
                $taskId = $task['id'] ?? $task['ID'] ?? null;
                $taskTitle = mb_strtolower($task['title'] ?? $task['TITLE'] ?? '');
                
                if (!$taskId) {
                    continue;
                }
                
                // Получаем результаты задачи
                $resultsResponse = $this->client->get('tasks.task.result.list', ['taskId' => $taskId]);
                $results = $resultsResponse['result'] ?? [];
                
                $hasResultToday = false;
                foreach ($results as $result) {
                    $createdDate = $result['createdDate'] ?? $result['CREATED_DATE'] ?? null;
                    if ($createdDate) {
                        $createdAt = Carbon::parse($createdDate);
                        if ($createdAt->between($dayStart, $dayEnd)) {
                            $hasResultToday = true;
                            break;
                        }
                    }
                }
                
                if ($hasResultToday) {
                    $tasks[] = [
                        'id' => $taskId,
                        'title' => $taskTitle,
                        'has_result_today' => true,
                    ];
                }
            }
        } catch (\Exception $e) {
            // Игнорируем ошибки
        }
        
        return $tasks;
    }

    /**
     * Проверить "Интервью проведено" по полю UF_CRM_1731322785 из Bitrix24.
     * 
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * ВАЖНО: UF_CRM_1731322785 - это "Дата и время интервью" из раздела "Информация по ТИ"
     * Это интервью с HR (рекрутером), НЕ собеседование с заказчиком! Не путать!
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * 
     * @param int $dealId - ID сделки
     * @param string $reportDate - Дата отчета для проверки
     * @return bool - true если дата интервью совпадает с датой отчета
     */
    private function hasInterviewOnDate(int $dealId, string $reportDate): bool
    {
        try {
            // ✅ ИСПРАВЛЕНО: используем $this->client вместо Http::get() для правильной авторизации
            $response = $this->client->get('crm.deal.get', [
                'id' => $dealId,
            ]);

            $deal = $response['result'] ?? [];
            $interviewDateTimeRaw = $deal['UF_CRM_1731322785'] ?? null;

            if (!$interviewDateTimeRaw) {
                return false;
            }

            // Парсим дату интервью и сравниваем с датой отчета
            $interviewDate = Carbon::parse($interviewDateTimeRaw)->format('Y-m-d');
            $reportDateFormatted = Carbon::parse($reportDate)->format('Y-m-d');

            return ($interviewDate === $reportDateFormatted);
        } catch (\Exception $e) {
            return false;
        }
    }

    /**
     * Определить "Собеседование с заказчиком" по задачам
     */
    private function hasClientInterview(array $tasks): bool
    {
        foreach ($tasks as $task) {
            // Задача с результатом за день, СО словом "собеседование"
            if ($task['has_result_today'] && str_contains($task['title'], 'собеседование')) {
                return true;
            }
        }
        return false;
    }

    /**
     * Определить "Отобрано" (как в отчёте строки 206-208)
     */
    private function isSelectedInReport($dealRow, array $stages): bool
    {
        $interviewCompleted = (bool)$dealRow->interview_completed;
        $ufSelected = $this->normalizeBoolean($dealRow->uf_crm_selected ?? null) || ($dealRow->uf_crm_selected === 'Y');
        
        // Проверка отказа
        $isRefusal = false;
        if (!empty($dealRow->uf_crm_selected) && (
            stripos($dealRow->uf_crm_selected, 'Отказ') !== false || 
            $dealRow->uf_crm_selected === 'Y'
        )) {
            $isRefusal = true;
        }
        if (!empty($dealRow->deal_title) && stripos($dealRow->deal_title, 'Отказ') !== false) {
            $isRefusal = true;
        }
        
        $movedFromNew = in_array('C1:NEW', $stages) && count(array_diff($stages, ['C1:NEW', 'C1:LOSE', 'C1:9', 'C1:13', 'C1:14', 'C1:15'])) > 0;
        
        return $ufSelected || $interviewCompleted || (!$isRefusal && $movedFromNew);
    }

    /**
     * Определить "Отобрано" правильно (по стадиям и дате интервью)
     */
    private function shouldBeSelected(int $dealId, array $stages, array $tasks): bool
    {
        // Переход из NEW в рабочую стадию за этот день
        $movedFromNew = in_array('C1:NEW', $stages) && count(array_diff($stages, ['C1:NEW', 'C1:LOSE', 'C1:9', 'C1:13', 'C1:14', 'C1:15'])) > 0;
        
        // ИЛИ интервью проведено за этот день (проверяем поле UF_CRM_1731322785)
        $interviewToday = $this->hasInterviewOnDate($dealId, $this->date);
        
        return $movedFromNew || $interviewToday;
    }

    /**
     * Получить причину расхождения
     */
    private function getReason(string $column, array $stagesDB, array $stagesB24, array $tasks, $dealRow): string
    {
        switch ($column) {
            case 'viewed':
                $hasNewDB = in_array('C1:NEW', $stagesDB) ? 'да' : 'нет';
                $hasNewB24 = in_array('C1:NEW', $stagesB24) ? 'да' : 'нет';
                return "БД: стадий=" . count($stagesDB) . ", NEW={$hasNewDB} | B24: стадий=" . count($stagesB24) . ", NEW={$hasNewB24}";
            
            case 'interview_completed':
                // Проверяем поле UF_CRM_1731322785 "Дата и время интервью" (раздел "Информация по ТИ", интервью с HR)
                $interviewOnDate = $this->hasInterviewOnDate($dealRow->deal_id, $this->date);
                return "БД: interview_completed={$dealRow->interview_completed} | B24: поле UF_CRM_1731322785 совпадает с датой отчета=" . ($interviewOnDate ? 'да' : 'нет');
            
            case 'client_interview':
                $clientTasks = count(array_filter($tasks, fn($t) => str_contains($t['title'], 'собеседование')));
                return "БД поле client_interview_completed={$dealRow->client_interview_completed}, B24 задач 'собеседование' с результатом: {$clientTasks}";
            
            case 'interview_scheduled':
                $inDB = in_array('C1:3', $stagesDB) ? 'да' : 'нет';
                $inB24 = in_array('C1:3', $stagesB24) ? 'да' : 'нет';
                return "C1:3 в БД: {$inDB}, C1:3 в B24: {$inB24}";
            
            default:
                return "Стадии БД: " . implode(', ', $stagesDB) . " | B24: " . implode(', ', $stagesB24);
        }
    }

    private function normalizeBoolean($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int)$value === 1;
        }
        if (is_string($value)) {
            $normalized = trim(mb_strtolower($value));
            return in_array($normalized, ['1', 'y', 'yes', 'да', 'true'], true);
        }
        return false;
    }
}

