<?php

namespace App\Console\Commands;

use App\Models\DealStageSnapshot;
use App\Services\StageSyncService;
use Illuminate\Console\Command;

class UpdateStageNames extends Command
{
    protected $signature = 'app:update-stage-names {--force : Force update all records}';
    protected $description = 'Update stage names for existing records';

    public function handle(): int
    {
        $this->info("Обновляем названия стадий...");
        
        $stageSync = new StageSyncService();
        
        // Синхронизируем стадии из Bitrix24
        $this->info("Синхронизируем стадии из Bitrix24...");
        $stages = $stageSync->refreshStages();
        $this->info("Получено " . count($stages) . " стадий");
        
        if (empty($stages)) {
            $this->error("Не удалось получить стадии из Bitrix24");
            return 1;
        }
        
        // Получаем записи без названий стадий
        $query = DealStageSnapshot::whereNull('stage_name');
        
        if (!$this->option('force')) {
            $query->where('synced_at', '>=', now()->subDays(7)); // Только за последнюю неделю
        }
        
        $totalRecords = $query->count();
        $this->info("Найдено {$totalRecords} записей для обновления");
        
        if ($totalRecords === 0) {
            $this->info("Нет записей для обновления");
            return 0;
        }
        
        $updated = 0;
        $batchSize = 1000;
        
        $query->chunk($batchSize, function ($records) use ($stages, &$updated) {
            $updates = [];
            
            foreach ($records as $record) {
                $stageId = $record->stage_id;
                $stageName = $stages[$stageId] ?? null;
                
                if ($stageName) {
                    $updates[] = [
                        'id' => $record->id,
                        'stage_name' => $stageName
                    ];
                }
            }
            
            if (!empty($updates)) {
                // Массовое обновление
                foreach ($updates as $update) {
                    DealStageSnapshot::where('id', $update['id'])
                        ->update(['stage_name' => $update['stage_name']]);
                }
                
                $updated += count($updates);
                $this->info("Обновлено {$updated} записей...");
            }
        });
        
        $this->info("✓ Обновление завершено: {$updated} записей");
        
        return 0;
    }
}
