<?php

namespace App\Console\Commands;

use App\Services\Bitrix24Client;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReportDiagnoseDetailed extends Command
{
    /**
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * ДЕТАЛЬНАЯ ДИАГНОСТИКА ЕЖЕДНЕВНОГО ОТЧЁТА
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     * Показывает пошагово как формируется каждая галочка в отчёте
     * Объясняет логику и показывает данные из БД
     * 
     * Использование:
     * php artisan report:diagnose 2024-11-17                          # Все сделки за дату
     * php artisan report:diagnose today                                # За сегодня
     * php artisan report:diagnose yesterday                            # За вчера
     * php artisan report:diagnose 2024-11-17 --responsible="Пономарёва" # Только Пономарёва
     * php artisan report:diagnose 2024-11-17 --deal=12345             # Конкретная сделка
     * php artisan report:diagnose 2024-11-17 --compare-b24            # Сравнить с B24
     * ═══════════════════════════════════════════════════════════════════════════════════════════════════
     */
    
    protected $signature = 'report:diagnose 
                            {date=today : Дата отчёта (Y-m-d, today, yesterday)} 
                            {--responsible= : Имя ответственного (поиск по LIKE)}
                            {--deal= : ID конкретной сделки}
                            {--limit=5 : Максимум сделок для показа (0 = все)}
                            {--compare-b24 : Сравнить данные с Bitrix24}';
    
    protected $description = 'Детальная диагностика формирования ежедневного отчёта с пояснениями';

    private Bitrix24Client $client;
    private bool $compareWithB24 = false;

    public function handle(): int
    {
        $dateInput = $this->argument('date');
        $responsibleName = $this->option('responsible');
        $dealId = $this->option('deal');
        $limit = (int)$this->option('limit');
        $this->compareWithB24 = $this->option('compare-b24');
        
        // Парсим дату
        $date = match($dateInput) {
            'today' => Carbon::today()->format('Y-m-d'),
            'yesterday' => Carbon::yesterday()->format('Y-m-d'),
            default => $dateInput
        };
        
        try {
            Carbon::parse($date);
        } catch (\Exception $e) {
            $this->error("❌ Неверный формат даты. Используйте Y-m-d, today или yesterday");
            return 1;
        }

        if ($this->compareWithB24) {
            $this->client = app(Bitrix24Client::class);
        }
        
        $this->showHeader($date, $responsibleName, $dealId);
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ СПИСОК СДЕЛОК ИЗ БД (как в DetailedDailyReportExport)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $dealsQuery = DB::table('deal_stage_snapshots')
            ->select('deal_id')
            ->whereDate('changed_at', $date);
        
        if ($responsibleName) {
            $dealsQuery->where('assigned_by_name', 'LIKE', "%{$responsibleName}%");
        }
        
        if ($dealId) {
            $dealsQuery->where('deal_id', $dealId);
        }
        
        $dealIds = $dealsQuery->distinct()
            ->orderBy('deal_id')
            ->pluck('deal_id')
            ->toArray();
        
        if (empty($dealIds)) {
            $this->warn("⚠️  Сделки не найдены в БД за {$date}");
            $this->newLine();
            $this->info("Возможные причины:");
            $this->info("  1. Отчёт за эту дату ещё не синхронизирован");
            $this->info("  2. В этот день не было активности по сделкам");
            $this->info("  3. Фильтр по ответственному не дал результатов");
            $this->newLine();
            $this->info("💡 Попробуйте сначала скачать отчёт через веб-интерфейс");
            return 0;
        }
        
        $totalDeals = count($dealIds);
        $this->info("📊 Найдено сделок в БД: {$totalDeals}");
        $this->newLine();
        
        // Ограничиваем количество для вывода
        if ($limit > 0 && $totalDeals > $limit) {
            $dealIds = array_slice($dealIds, 0, $limit);
            $this->warn("⚠️  Показаны первые {$limit} из {$totalDeals} сделок. Используйте --limit=0 для показа всех");
            $this->newLine();
        }
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ДИАГНОСТИРУЕМ КАЖДУЮ СДЕЛКУ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        foreach ($dealIds as $index => $dealId) {
            $this->diagnoseDeal($dealId, $date, $index + 1);
            $this->newLine();
        }
        
        $this->showFooter($totalDeals, count($dealIds));
        
        return 0;
    }

    /**
     * Показывает шапку отчёта
     */
    private function showHeader(string $date, ?string $responsible, ?string $dealId): void
    {
        $this->line("═══════════════════════════════════════════════════════════════════════════════");
        $this->line("  🔍 ДЕТАЛЬНАЯ ДИАГНОСТИКА ЕЖЕДНЕВНОГО ОТЧЁТА");
        $this->line("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("📅 Дата отчёта: {$date}");
        
        if ($responsible) {
            $this->info("👤 Ответственный: {$responsible}");
        }
        
        if ($dealId) {
            $this->info("🎯 Конкретная сделка: #{$dealId}");
        }
        
        if ($this->compareWithB24) {
            $this->info("🔄 Режим сравнения с Bitrix24: ВКЛ");
        }
        
        $this->line("═══════════════════════════════════════════════════════════════════════════════");
        $this->newLine();
    }

    /**
     * Диагностирует одну сделку - показывает как формируется каждая галочка
     */
    private function diagnoseDeal(int $dealId, string $date, int $number): void
    {
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ ПОСЛЕДНЕЕ СОСТОЯНИЕ СДЕЛКИ ЗА ДЕНЬ (как в отчёте строки 127-135)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $latestDealRow = DB::table('deal_stage_snapshots')
            ->where('deal_id', $dealId)
            ->whereDate('changed_at', $date)
            ->orderBy('changed_at', 'desc')
            ->first();
        
        if (!$latestDealRow) {
            return;
        }
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОЛУЧАЕМ ВСЕ СТАДИИ ЗА ДЕНЬ (как в отчёте строки 157-163)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $stagesWithTime = DB::table('deal_stage_snapshots')
            ->select('stage_id', 'stage_name', 'changed_at')
            ->where('deal_id', $dealId)
            ->whereDate('changed_at', $date)
            ->whereRaw("EXTRACT(HOUR FROM changed_at) + EXTRACT(MINUTE FROM changed_at) + EXTRACT(SECOND FROM changed_at) > 0")
            ->orderBy('changed_at', 'asc')
            ->get();
        
        $stages = $stagesWithTime->pluck('stage_id')->toArray();
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ЗАГОЛОВОК СДЕЛКИ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $isColdSearch = empty($latestDealRow->deal_title) || str_starts_with($latestDealRow->deal_title, 'Сделка #');
        $dealTitle = $isColdSearch ? "Холодный поиск #{$dealId}" : $latestDealRow->deal_title;
        
        $this->line("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");
        $this->line("  <fg=cyan>#{$number}. Сделка #{$dealId}</> │ {$dealTitle}");
        $this->line("━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━");
        
        // Основная информация
        $this->line("  📌 Вакансия: " . ($latestDealRow->vacancy_title ?: '<не указана>'));
        $this->line("  🏙  Город: " . ($latestDealRow->city ?: '<не указан>'));
        $this->line("  👤 Ответственный: " . ($latestDealRow->assigned_by_name ?: '<не указан>'));
        $this->line("  🏢 Заказчик: " . ($latestDealRow->customer_name ?: '<не указан>'));
        $this->line("  📱 Телефон: " . ($latestDealRow->deal_phone ?: '<не указан>'));
        $this->newLine();
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ПОКАЗЫВАЕМ ИСТОРИЮ СТАДИЙ
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $this->line("  <fg=yellow>📊 ИСТОРИЯ СТАДИЙ ЗА ДЕНЬ:</>");
        if (empty($stagesWithTime) || $stagesWithTime->isEmpty()) {
            $this->line("     ⚠️  Нет переходов по стадиям (записи 00:00:00 исключены)");
        } else {
            foreach ($stagesWithTime as $idx => $stage) {
                $time = Carbon::parse($stage->changed_at)->format('H:i:s');
                $arrow = $idx < count($stagesWithTime) - 1 ? '  ↓' : '';
                $this->line("     {$time} → <fg=green>{$stage->stage_name}</> ({$stage->stage_id}){$arrow}");
            }
        }
        $this->newLine();
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // РАСЧЁТ ГАЛОЧЕК (ТОЧНАЯ ЛОГИКА ИЗ DetailedDailyReportExport)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $this->line("  <fg=yellow>✓ РАСЧЁТ ГАЛОЧЕК В ОТЧЁТЕ:</>");
        $this->newLine();
        
        // 1. ПРОСМОТРЕНО (строка 211)
        $isViewed = !empty($stages);
        $this->showCheckmark('Просмотрено', $isViewed, 
            $isViewed ? "Есть движение по стадиям (" . count($stages) . " стадий)" : "Нет движения по стадиям"
        );
        
        // 2. НЕ ДОЗВОНИЛИСЬ (строка 235)
        $notReached = in_array('C1:UC_C6GKX5', $stages);
        $this->showCheckmark('Не дозвонились', $notReached,
            $notReached ? "Была стадия C1:UC_C6GKX5" : "Не было стадии C1:UC_C6GKX5"
        );
        
        // 3. ОТОБРАНО (строки 206-208)
        $interviewCompleted = (bool)$latestDealRow->interview_completed;
        $ufSelected = $this->normalizeBoolean($latestDealRow->uf_crm_selected ?? null) || ($latestDealRow->uf_crm_selected === 'Y');
        
        // Проверка отказа
        $isRefusal = false;
        if (!empty($latestDealRow->uf_crm_selected) && (
            stripos($latestDealRow->uf_crm_selected, 'Отказ') !== false || 
            $latestDealRow->uf_crm_selected === 'Y'
        )) {
            $isRefusal = true;
        }
        if (!empty($latestDealRow->deal_title) && stripos($latestDealRow->deal_title, 'Отказ') !== false) {
            $isRefusal = true;
        }
        
        $movedFromNew = in_array('C1:NEW', $stages) && count(array_diff($stages, ['C1:NEW', 'C1:LOSE', 'C1:9', 'C1:13', 'C1:14', 'C1:15'])) > 0;
        $isSelected = $ufSelected || $interviewCompleted || (!$isRefusal && $movedFromNew);
        
        $selectedReason = [];
        if ($ufSelected) $selectedReason[] = "uf_crm_selected='Y'";
        if ($interviewCompleted) $selectedReason[] = "interview_completed=true";
        if ($movedFromNew && !$isRefusal) $selectedReason[] = "переход с NEW на рабочую стадию";
        if (empty($selectedReason)) $selectedReason[] = "нет условий для отбора";
        
        $this->showCheckmark('Отобрано', $isSelected, implode(' ИЛИ ', $selectedReason));
        
        // 4. ИНТЕРВЬЮ ПРОВЕДЕНО (строка 170, 237)
        $this->showCheckmark('Интервью проведено', $interviewCompleted,
            "Поле interview_completed = " . ($interviewCompleted ? 'true (галочка UF_CRM_1760529061059)' : 'false')
        );
        
        // 5. ПЕРЕДАНО НА РАССМОТРЕНИЕ (строка 238)
        $passedToClient = in_array('C1:1', $stages);
        $this->showCheckmark('Передано на рассмотрение', $passedToClient,
            $passedToClient ? "Была стадия C1:1" : "Не было стадии C1:1"
        );
        
        // 6. СОБЕСЕДОВАНИЕ ЗАПЛАНИРОВАНО (строка 239)
        $interviewScheduled = in_array('C1:3', $stages);
        $this->showCheckmark('Собеседование запланировано', $interviewScheduled,
            $interviewScheduled ? "Была стадия C1:3" : "Не было стадии C1:3"
        );
        
        // 7. СОБЕСЕДОВАНИЕ С ЗАКАЗЧИКОМ (строка 173, 240)
        $clientInterview = (bool)$latestDealRow->client_interview_completed;
        $this->showCheckmark('Собеседование с заказчиком', $clientInterview,
            $clientInterview ? "Поле client_interview_completed=true (задача с 'собеседование' закрыта с результатом)" : "Нет завершённых задач с 'собеседование' в названии"
        );
        
        // 8. ПРЕДЛОЖЕНИЕ О РАБОТЕ (строка 241)
        $offerMade = in_array('C1:6', $stages);
        $this->showCheckmark('Предложение о работе', $offerMade,
            $offerMade ? "Была стадия C1:6" : "Не было стадии C1:6"
        );
        
        // 9. ТРУДОУСТРОЙСТВО (строка 242)
        $hired = in_array('C1:WON', $stages);
        $this->showCheckmark('Трудоустройство', $hired,
            $hired ? "Была стадия C1:WON" : "Не было стадии C1:WON"
        );
        
        // 10. ОТКАЗЫ
        $rejectedAfterResponse = in_array('C1:LOSE', $stages);
        $this->showCheckmark('Отказ после отклика', $rejectedAfterResponse,
            $rejectedAfterResponse ? "Была стадия C1:LOSE" : "Не было стадии C1:LOSE"
        );
        
        $rejectedAfterInterview = in_array('C1:14', $stages);
        $this->showCheckmark('Отказ после интервью', $rejectedAfterInterview,
            $rejectedAfterInterview ? "Была стадия C1:14" : "Не было стадии C1:14"
        );
        
        $rejectedNoContact = in_array('C1:13', $stages);
        $this->showCheckmark('Отказ/Не выходит на связь', $rejectedNoContact,
            $rejectedNoContact ? "Была стадия C1:13" : "Не было стадии C1:13"
        );
        
        $rejectedByCandidate = in_array('C1:9', $stages);
        $this->showCheckmark('Отказ кандидата', $rejectedByCandidate,
            $rejectedByCandidate ? "Была стадия C1:9" : "Не было стадии C1:9"
        );
        
        // 11. ХОЛОДНЫЙ ПОИСК (строка 176, 247)
        $this->showCheckmark('Холодный поиск', $isColdSearch,
            $isColdSearch ? "Название пустое или 'Сделка #'" : "Есть нормальное название"
        );
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // ДОПОЛНИТЕЛЬНАЯ ИНФОРМАЦИЯ ИЗ БД
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        $this->newLine();
        $this->line("  <fg=yellow>🗄️  ДАННЫЕ ИЗ БД (поля deal_stage_snapshots):</>");
        $this->line("     • uf_crm_selected: " . ($latestDealRow->uf_crm_selected ?: '<пусто>'));
        $this->line("     • interview_completed: " . ($latestDealRow->interview_completed ? 'true' : 'false'));
        $this->line("     • client_interview_completed: " . ($latestDealRow->client_interview_completed ? 'true' : 'false'));
        $this->line("     • interview_result: " . ($latestDealRow->interview_result ?: '<пусто>'));
        $this->line("     • category_id: " . ($latestDealRow->category_id ?: '<пусто>'));
        $this->line("     • source_id: " . ($latestDealRow->source_id ?: '<пусто>'));
        
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        // СРАВНЕНИЕ С BITRIX24 (если включено)
        // ═══════════════════════════════════════════════════════════════════════════════════════════════
        if ($this->compareWithB24) {
            $this->newLine();
            $this->compareWithBitrix24($dealId, $date, $stages);
        }
    }

    /**
     * Показывает галочку с пояснением
     */
    private function showCheckmark(string $label, bool $value, string $reason): void
    {
        $icon = $value ? '<fg=green>✓</>' : '<fg=gray> </>';
        $valueText = $value ? '<fg=green>ДА</>' : '<fg=gray>НЕТ</>';
        
        $this->line(sprintf("     %s <fg=cyan>%-35s</> %s", $icon, $label . ':', $valueText));
        $this->line(sprintf("        └─ <fg=gray>%s</>", $reason));
    }

    /**
     * Сравнивает данные из БД с Bitrix24
     */
    private function compareWithBitrix24(int $dealId, string $date, array $stagesFromDB): void
    {
        $this->line("  <fg=yellow>🔄 СРАВНЕНИЕ С BITRIX24:</>");
        
        try {
            $dayStart = Carbon::parse($date)->startOfDay();
            $dayEnd = Carbon::parse($date)->endOfDay();
            
            // История стадий из B24
            $stagesFromB24 = [];
            foreach ($this->client->listAllStageHistory(['OWNER_ID' => $dealId]) as $page) {
                if (isset($page['error'])) {
                    break;
                }
                
                $items = $page['result']['items'] ?? ($page['result'] ?? []);
                if (!is_array($items)) {
                    continue;
                }
                
                foreach ($items as $item) {
                    $timestamp = $item['__ts'] ?? $item['CREATED_TIME'] ?? null;
                    if (!$timestamp) {
                        continue;
                    }
                    
                    $changedAt = Carbon::parse($timestamp);
                    if ($changedAt->between($dayStart, $dayEnd)) {
                        $stageId = $item['__stage_id'] ?? $item['STAGE_ID'] ?? null;
                        if ($stageId) {
                            $stagesFromB24[] = [
                                'stage_id' => $stageId,
                                'time' => $changedAt->format('H:i:s')
                            ];
                        }
                    }
                }
            }
            
            // Показываем стадии из B24
            $this->line("     • Стадии из Bitrix24 за {$date}:");
            if (empty($stagesFromB24)) {
                $this->line("       <fg=red>⚠️  Нет стадий в B24 за этот день</>");
            } else {
                foreach ($stagesFromB24 as $stage) {
                    $inDB = in_array($stage['stage_id'], $stagesFromDB) ? '✓' : '✗';
                    $this->line("       {$stage['time']} → {$stage['stage_id']} [{$inDB} в БД]");
                }
            }
            
            // Сравниваем
            $dbStageIds = $stagesFromDB;
            $b24StageIds = array_column($stagesFromB24, 'stage_id');
            
            $onlyInDB = array_diff($dbStageIds, $b24StageIds);
            $onlyInB24 = array_diff($b24StageIds, $dbStageIds);
            
            if (empty($onlyInDB) && empty($onlyInB24)) {
                $this->line("     <fg=green>✅ Стадии в БД и B24 совпадают</>");
            } else {
                if (!empty($onlyInDB)) {
                    $this->line("     <fg=yellow>⚠️  Только в БД:</> " . implode(', ', $onlyInDB));
                }
                if (!empty($onlyInB24)) {
                    $this->line("     <fg=yellow>⚠️  Только в B24:</> " . implode(', ', $onlyInB24));
                }
            }
            
        } catch (\Exception $e) {
            $this->line("     <fg=red>❌ Ошибка запроса к B24: {$e->getMessage()}</>");
        }
    }

    /**
     * Показывает футер с итогами
     */
    private function showFooter(int $total, int $shown): void
    {
        $this->line("═══════════════════════════════════════════════════════════════════════════════");
        $this->info("✅ Диагностика завершена");
        $this->info("   Показано сделок: {$shown} из {$total}");
        $this->line("═══════════════════════════════════════════════════════════════════════════════");
        
        $this->newLine();
        $this->line("💡 <fg=yellow>ПОДСКАЗКИ:</>");
        $this->line("   • Используйте <fg=cyan>--limit=0</> для показа всех сделок");
        $this->line("   • Используйте <fg=cyan>--deal=ID</> для проверки конкретной сделки");
        $this->line("   • Используйте <fg=cyan>--compare-b24</> для сравнения с Bitrix24");
        $this->line("   • Используйте <fg=cyan>--responsible=\"ФИО\"</> для фильтра по ответственному");
        $this->newLine();
        $this->line("📚 <fg=yellow>ЛОГИКА ФОРМИРОВАНИЯ ОТЧЁТА:</>");
        $this->line("   1. Сделка попадает в отчёт если есть записи в БД за эту дату");
        $this->line("   2. Исключаются записи со временем 00:00:00 (технические снимки)");
        $this->line("   3. Галочка ✓ ставится если выполнено условие (стадия или поле)");
        $this->line("   4. Исходный код: app/Exports/DetailedDailyReportExport.php");
    }

    /**
     * Нормализация boolean значений (как в отчёте строка 498-514)
     */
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

