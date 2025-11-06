<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;
use App\Services\Bitrix24Client;

echo "=== СОЗДАНИЕ ЗАПИСИ ДЛЯ КАРИМОВОЙ ===\n\n";

$dealId = 14869;
$resultDate = '2025-11-06 08:29:15'; // Дата фиксации результата

// Получаем последнюю запись по сделке
$lastRecord = DealStageSnapshot::where('deal_id', $dealId)
    ->orderBy('changed_at', 'desc')
    ->first();

if (!$lastRecord) {
    echo "Сделка не найдена\n";
    exit;
}

echo "Последняя запись:\n";
echo "  Deal ID: {$lastRecord->deal_id}\n";
echo "  Стадия: {$lastRecord->stage_id}\n";
echo "  Дата изменения: {$lastRecord->changed_at}\n";
echo "  Interview Result: " . (!empty($lastRecord->interview_result) ? 'ЕСТЬ' : 'НЕТ') . "\n\n";

// Создаем новую запись за дату фиксации результата
$newRecord = $lastRecord->replicate();
$newRecord->changed_at = $resultDate;
$newRecord->synced_at = now();
$newRecord->save();

echo "✅ Создана новая запись с ID: {$newRecord->id}\n";
echo "✅ Дата: {$newRecord->changed_at}\n";
echo "✅ Теперь Каримова появится в отчете за 6 ноября\n";

