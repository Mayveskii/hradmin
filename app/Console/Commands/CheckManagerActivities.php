<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\Bitrix24Client;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class CheckManagerActivities extends Command
{
    protected $signature = 'report:check-manager-activities 
                            {date : Дата YYYY-MM-DD} 
                            {responsible_name : Часть имени ответственного}';
    
    protected $description = 'Проверяем были ли реальные активности менеджера по сделкам';

    public function handle()
    {
        $date = $this->argument('date');
        $responsibleName = $this->argument('responsible_name');
        $client = app(Bitrix24Client::class);

        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->info("ПРОВЕРКА: Активности менеджера по сделкам");
        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->info("Дата: {$date}");
        $this->info("Менеджер: {$responsibleName}");
        $this->line("");

        // Получаем ID менеджера из БД
        $manager = DB::table('deal_stage_snapshots')
            ->where('assigned_by_name', 'LIKE', '%' . $responsibleName . '%')
            ->whereNotNull('assigned_by_id')
            ->first();

        if (!$manager) {
            $this->error("Не найден менеджер с именем '{$responsibleName}'");
            return 1;
        }

        $managerId = $manager->assigned_by_id;
        $managerName = $manager->assigned_by_name;

        $this->info("Найден менеджер: {$managerName} (ID: {$managerId})");
        $this->line("");

        // Получаем сделки менеджера за день
        $deals = DB::table('deal_stage_snapshots')
            ->select('deal_id', 'deal_title')
            ->whereDate('changed_at', $date)
            ->where('assigned_by_id', $managerId)
            ->distinct()
            ->get();

        if ($deals->isEmpty()) {
            $this->warn("Нет сделок за {$date}");
            return 0;
        }

        $this->info("Сделок за день: " . $deals->count());
        $this->line("");

        $dayStart = Carbon::parse($date)->startOfDay();
        $dayEnd = Carbon::parse($date)->endOfDay();

        $dealsWithActivities = 0;
        $dealsWithoutActivities = 0;
        $dealsWithStrangeTime = 0;

        // Проверяем первые 5 сделок
        foreach ($deals->take(5) as $deal) {
            $this->line("─────────────────────────────────────────────────────────────────────────");
            $this->info("Сделка #{$deal->deal_id}: {$deal->deal_title}");
            $this->line("─────────────────────────────────────────────────────────────────────────");

            // Проверяем переходы стадий
            $stages = DB::table('deal_stage_snapshots')
                ->where('deal_id', $deal->deal_id)
                ->whereDate('changed_at', $date)
                ->whereRaw("EXTRACT(HOUR FROM changed_at) + EXTRACT(MINUTE FROM changed_at) + EXTRACT(SECOND FROM changed_at) > 0")
                ->orderBy('changed_at')
                ->get();

            if ($stages->isNotEmpty()) {
                $this->comment("Переходы стадий:");
                foreach ($stages as $stage) {
                    $time = Carbon::parse($stage->changed_at);
                    $hour = $time->hour;
                    
                    if ($hour >= 0 && $hour < 2) {
                        $this->warn("  └─ {$time->format('H:i:s')} | {$stage->stage_id} [НОЧНОЕ ВРЕМЯ - ПОДОЗРИТЕЛЬНО]");
                    } else {
                        $this->line("  └─ {$time->format('H:i:s')} | {$stage->stage_id}");
                    }
                }
                $this->line("");
            }

            // Проверяем активности (звонки, задачи, комментарии)
            try {
                $response = $client->get('crm.activity.list', [
                    'filter' => [
                        'OWNER_TYPE_ID' => 2,
                        'OWNER_ID' => $deal->deal_id,
                    ],
                ]);

                $activities = $response['result'] ?? [];
                
                // Фильтруем активности за нужную дату
                $activitiesForDate = array_filter($activities, function($item) use ($dayStart, $dayEnd) {
                    $created = $item['CREATED'] ?? null;
                    if (!$created) return false;
                    
                    $createdAt = Carbon::parse($created);
                    return $createdAt->between($dayStart, $dayEnd);
                });

                if (empty($activitiesForDate)) {
                    $this->warn("✗ НЕТ активностей за {$date}");
                    $dealsWithoutActivities++;
                } else {
                    $this->info("✓ Активностей: " . count($activitiesForDate));
                    
                    // Проверяем кто автор активностей
                    $hasManagerActivity = false;
                    foreach ($activitiesForDate as $activity) {
                        $authorId = $activity['AUTHOR_ID'] ?? null;
                        $responsibleId = $activity['RESPONSIBLE_ID'] ?? null;
                        $created = Carbon::parse($activity['CREATED'])->format('H:i:s');
                        $subject = $activity['SUBJECT'] ?? '';
                        
                        if ($authorId == $managerId || $responsibleId == $managerId) {
                            $this->comment("  └─ {$created} | {$subject} [МЕНЕДЖЕР УЧАСТВОВАЛ]");
                            $hasManagerActivity = true;
                        } else {
                            $this->line("  └─ {$created} | {$subject} (автор: {$authorId}, ответ.: {$responsibleId})");
                        }
                    }
                    
                    if ($hasManagerActivity) {
                        $dealsWithActivities++;
                    } else {
                        $this->warn("  Менеджер НЕ участвовал в активностях (ID: {$managerId})");
                        $dealsWithoutActivities++;
                    }
                }

            } catch (\Exception $e) {
                $this->error("Ошибка получения активностей: " . $e->getMessage());
            }

            $this->line("");
        }

        // Статистика
        $this->line("═══════════════════════════════════════════════════════════════════════════");
        $this->info("ИТОГО (из проверенных 5 сделок):");
        $this->line("═══════════════════════════════════════════════════════════════════════════");
        $this->info("С активностями менеджера: {$dealsWithActivities}");
        $this->warn("Без активностей менеджера: {$dealsWithoutActivities}");
        $this->line("");
        $this->comment("РЕКОМЕНДАЦИЯ:");
        $this->comment("Считать 'Просмотренными' только сделки где менеджер:");
        $this->comment("- Создал активность (AUTHOR_ID = ID менеджера)");
        $this->comment("- ИЛИ был ответственным за активность (RESPONSIBLE_ID = ID менеджера)");
        $this->comment("- И ИСКЛЮЧИТЬ переходы стадий между 00:00-02:00 (ночная автоматика)");

        return 0;
    }
}

