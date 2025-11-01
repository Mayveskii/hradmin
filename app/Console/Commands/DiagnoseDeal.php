<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use Illuminate\Console\Command;

class DiagnoseDeal extends Command
{
    protected $signature = 'app:diagnose-deal {search}';
    protected $description = 'Diagnose a specific deal by name or ID';

    public function handle(): int
    {
        $search = $this->argument('search');
        
        $this->info("🔍 Поиск сделки: {$search}");
        
        // Поиск по ID или имени
        $query = DealStageSnapshot::query();
        
        if (is_numeric($search)) {
            $query->where('deal_id', $search);
        } else {
            $query->where('deal_title', 'LIKE', '%' . $search . '%');
        }
        
        $snapshots = $query->orderBy('changed_at', 'asc')->get();
        
        if ($snapshots->isEmpty()) {
            $this->error("❌ Сделка не найдена!");
            return 1;
        }
        
        $dealId = $snapshots->first()->deal_id;
        $this->info("✅ Найдена сделка ID: {$dealId}");
        $this->info("Всего записей в истории: " . $snapshots->count());
        $this->newLine();
        
        // Последняя запись (самые актуальные данные)
        $latest = $snapshots->last();
        
        $this->info("📋 ДЕТАЛИ СДЕЛКИ (последняя запись):");
        $this->table(
            ['Поле', 'Значение'],
            [
                ['ID сделки', $latest->deal_id],
                ['Название', $latest->deal_title ?? '❌ НЕТ'],
                ['Ответственный ID', $latest->assigned_by_id ?? '❌ НЕТ'],
                ['Ответственный ИМЯ', $latest->assigned_by_name ?? '❌ НЕТ'],
                ['Телефон', $latest->deal_phone ?? '❌ НЕТ'],
                ['Email', $latest->deal_email ?? '❌ НЕТ'],
                ['Вакансия', $latest->vacancy_title ?? '❌ НЕТ'],
                ['Город', $latest->city ?? '❌ НЕТ'],
                ['Заказчик', $latest->customer_name ?? '❌ НЕТ'],
                ['Кандидат', $latest->candidate_name ?? '❌ НЕТ'],
                ['Категория ID', $latest->category_id ?? '❌ НЕТ'],
                ['Источник', $latest->source_description ?? '❌ НЕТ'],
                ['Текущая стадия', $latest->stage_id],
                ['Название стадии', $latest->stage_name ?? '❌ НЕТ'],
                ['Последнее изменение', $latest->changed_at->format('Y-m-d H:i:s')],
                ['Синхронизировано', $latest->synced_at ? $latest->synced_at->format('Y-m-d H:i:s') : '❌ НЕТ'],
            ]
        );
        
        $this->newLine();
        $this->info("📊 ИСТОРИЯ ПЕРЕХОДОВ ПО СТАДИЯМ:");
        
        $history = [];
        foreach ($snapshots as $snap) {
            $history[] = [
                $snap->changed_at->format('Y-m-d H:i:s'),
                $snap->stage_id,
                $snap->stage_name ?? '❌ НЕТ',
                $snap->assigned_by_id ?? '❌',
                $snap->assigned_by_name ?? '❌ НЕТ',
            ];
        }
        
        $this->table(
            ['Дата и время', 'Stage ID', 'Название стадии', 'Ответств. ID', 'Ответств. ИМЯ'],
            $history
        );
        
        $this->newLine();
        $this->info("🔍 ДИАГНОСТИКА:");
        
        $issues = [];
        
        if (empty($latest->assigned_by_name)) {
            $issues[] = "❌ НЕТ имени ответственного (assigned_by_name)";
            if (!empty($latest->assigned_by_id)) {
                $issues[] = "   → assigned_by_id есть ({$latest->assigned_by_id}), но имя не синхронизировано";
            } else {
                $issues[] = "   → assigned_by_id тоже пустой - нет ответственного в Bitrix24";
            }
        }
        
        if ($snapshots->count() === 1) {
            $issues[] = "⚠️  Только одна запись в истории - возможно, история стадий не синхронизируется";
        }
        
        if (empty($latest->deal_phone) && empty($latest->deal_email)) {
            $issues[] = "⚠️  Нет контактных данных (телефон и email пустые)";
        }
        
        if (empty($latest->synced_at)) {
            $issues[] = "❌ synced_at пустой - запись не была синхронизирована";
        }
        
        if (empty($issues)) {
            $this->info("✅ Проблем не обнаружено!");
        } else {
            foreach ($issues as $issue) {
                $this->warn($issue);
            }
        }
        
        $this->newLine();
        $this->info("💡 РЕКОМЕНДАЦИИ:");
        
        if (!empty($latest->assigned_by_id) && empty($latest->assigned_by_name)) {
            $this->info("1. Запустите принудительное обновление деталей:");
            $this->info("   php artisan app:sync-stage-history --force-update-details");
        }
        
        if ($snapshots->count() === 1) {
            $this->info("2. Синхронизируйте историю для этой сделки:");
            $this->info("   php artisan app:sync-stage-history --full");
        }
        
        return 0;
    }
}

