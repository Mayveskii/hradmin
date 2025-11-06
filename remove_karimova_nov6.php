<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== УДАЛЕНИЕ ТЕСТОВОЙ ЗАПИСИ КАРИМОВОЙ ЗА 6 НОЯБРЯ ===\n\n";

$dealId = 14869;

// Находим и удаляем запись за 6 ноября (она была создана вручную для теста)
$record = DealStageSnapshot::where('deal_id', $dealId)
    ->whereDate('changed_at', '2025-11-06')
    ->first();

if ($record) {
    echo "Найдена запись ID: {$record->id}\n";
    echo "Deal ID: {$record->deal_id}\n";
    echo "Дата: {$record->changed_at}\n";
    echo "Стадия: {$record->stage_id}\n\n";
    
    $record->delete();
    echo "✅ Запись удалена\n";
    echo "Теперь Каримова не появится в отчете за 6 ноября\n";
} else {
    echo "Запись не найдена\n";
}

