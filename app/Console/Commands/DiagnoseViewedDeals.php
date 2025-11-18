<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class DiagnoseViewedDeals extends Command
{
    protected $signature = 'report:diagnose-viewed 
                            {date : Дата в формате YYYY-MM-DD} 
                            {responsible_name : Часть имени ответственного}';

    protected $description = 'Диагностика попадания сделок в раздел "Просмотренные"';

    public function handle()
    {
        $date = $this->argument('date');
        $responsibleName = $this->argument('responsible_name');

        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->info("ДИАГНОСТИКА: Почему сделки попали в 'Просмотренные'");
        $this->info("═══════════════════════════════════════════════════════════════════════════");
        $this->info("Дата: {$date}");
        $this->info("Ответственный: {$responsibleName}");
        $this->line("");

        // Получаем все сделки этого ответственного за день
        $deals = DB::table('deal_stage_snapshots')
            ->select('deal_id', 'deal_title', 'assigned_by_name')
            ->whereDate('changed_at', $date)
            ->where('assigned_by_name', 'LIKE', '%' . $responsibleName . '%')
            ->distinct()
            ->get();

        if ($deals->isEmpty()) {
            $this->warn("Нет сделок для '{$responsibleName}' за {$date}");
            return 0;
        }

        $this->info("Найдено сделок: " . $deals->count());
        $this->line("");

        // Показываем первые 3 сделки для примера
        foreach ($deals->take(3) as $deal) {
            $this->line("─────────────────────────────────────────────────────────────────────────");
            $this->info("Сделка #{$deal->deal_id}: {$deal->deal_title}");
            $this->line("─────────────────────────────────────────────────────────────────────────");

            // Получаем ВСЕ записи за день для этой сделки
            $allRecords = DB::table('deal_stage_snapshots')
                ->where('deal_id', $deal->deal_id)
                ->whereDate('changed_at', $date)
                ->orderBy('changed_at', 'asc')
                ->get();

            $this->info("Всего записей: " . $allRecords->count());
            $this->line("");

            // Группируем
            $snapshots = $allRecords->filter(function ($record) {
                $time = \Carbon\Carbon::parse($record->changed_at);
                return $time->format('H:i:s') === '00:00:00';
            });

            $realMoves = $allRecords->filter(function ($record) {
                $time = \Carbon\Carbon::parse($record->changed_at);
                return $time->format('H:i:s') !== '00:00:00';
            });

            // Показываем snapshot
            if ($snapshots->isNotEmpty()) {
                $this->warn("▶ Snapshot записи (00:00:00) - НЕ считаются:");
                foreach ($snapshots as $snap) {
                    $stageName = $snap->stage_name ?: '(нет названия)';
                    $this->line("  └─ {$snap->changed_at} | {$stageName} | stage_id: {$snap->stage_id}");
                }
                $this->line("");
            }

            // Показываем реальные переходы
            if ($realMoves->isNotEmpty()) {
                $this->info("▶ РЕАЛЬНЫЕ переходы (считаются как 'Просмотрено'):");
                foreach ($realMoves as $move) {
                    $time = \Carbon\Carbon::parse($move->changed_at);
                    $stageName = $move->stage_name ?: '(нет названия)';
                    $this->line("  └─ {$time->format('H:i:s')} | {$stageName} | stage_id: {$move->stage_id}");
                }
                $this->line("");
                $this->comment("  ✓ Сделка ПОПАДЁТ в 'Просмотренные'");
                $this->comment("  Причина: Битрикс24 зафиксировал переход стадии в это время");
            } else {
                $this->warn("  ✗ НЕТ реальных переходов");
                $this->warn("  Сделка НЕ должна попасть в 'Просмотренные'");
            }

            $this->line("");
        }

        // Статистика
        $this->line("═══════════════════════════════════════════════════════════════════════════");
        $this->info("ИТОГОВАЯ СТАТИСТИКА:");
        $this->line("═══════════════════════════════════════════════════════════════════════════");

        $totalDeals = 0;
        $dealsWithRealMoves = 0;
        $dealsWithOnlySnapshots = 0;

        foreach ($deals as $deal) {
            $totalDeals++;
            
            $realMoves = DB::table('deal_stage_snapshots')
                ->where('deal_id', $deal->deal_id)
                ->whereDate('changed_at', $date)
                ->whereRaw("EXTRACT(HOUR FROM changed_at) + EXTRACT(MINUTE FROM changed_at) + EXTRACT(SECOND FROM changed_at) > 0")
                ->count();

            if ($realMoves > 0) {
                $dealsWithRealMoves++;
            } else {
                $dealsWithOnlySnapshots++;
            }
        }

        $this->info("Всего сделок: {$totalDeals}");
        $this->info("С реальными переходами (попадут в 'Просмотренные'): {$dealsWithRealMoves}");
        $this->warn("Только snapshot'ы (НЕ попадут в 'Просмотренные'): {$dealsWithOnlySnapshots}");
        $this->line("");

        return 0;
    }
}

