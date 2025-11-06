<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;
use App\Services\Bitrix24Client;
use Illuminate\Support\Facades\DB;

echo "=== ЗАПОЛНЕНИЕ ПРОПУЩЕННЫХ DATE_CREATE/DATE_MODIFY ===\n\n";

$client = new Bitrix24Client();

// Получаем уникальные deal_id где date_create или date_modify пустые
$dealsToUpdate = DealStageSnapshot::select('deal_id')
    ->where(function($q) {
        $q->whereNull('date_create')
          ->orWhereNull('date_modify');
    })
    ->distinct()
    ->pluck('deal_id')
    ->toArray();

echo "Найдено сделок для обновления: " . count($dealsToUpdate) . "\n\n";

$updated = 0;
$chunks = array_chunk($dealsToUpdate, 50);

foreach ($chunks as $i => $chunk) {
    echo "Обрабатываю chunk " . ($i + 1) . "/" . count($chunks) . "...\n";
    
    try {
        $deals = $client->get('crm.deal.list', [
            'filter' => ['ID' => $chunk],
            'select' => ['ID', 'DATE_CREATE', 'DATE_MODIFY']
        ]);
        
        foreach ($deals as $deal) {
            $dealId = $deal['ID'];
            $dateCreate = $deal['DATE_CREATE'] ?? null;
            $dateModify = $deal['DATE_MODIFY'] ?? null;
            
            if ($dateCreate && $dateModify) {
                DB::table('deal_stage_snapshots')
                    ->where('deal_id', $dealId)
                    ->update([
                        'date_create' => $dateCreate,
                        'date_modify' => $dateModify
                    ]);
                $updated++;
            }
        }
        
        echo "  Обновлено: {$updated}\n";
        
    } catch (\Exception $e) {
        echo "  Ошибка: " . $e->getMessage() . "\n";
    }
}

echo "\n✅ Готово! Обновлено сделок: {$updated}\n";

