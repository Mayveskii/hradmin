<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ПРОВЕРКА КАРИМОВОЙ ЗА 6 НОЯБРЯ ===\n\n";

$dealId = 14869;

// Получаем записи за 6 ноября
$deals = DealStageSnapshot::where('deal_id', $dealId)
    ->whereDate('changed_at', '2025-11-06')
    ->get();

echo "Записей за 6 ноября: " . $deals->count() . "\n\n";

foreach ($deals as $deal) {
    echo "ID записи: {$deal->id}\n";
    echo "Дата: {$deal->changed_at}\n";
    echo "Стадия: {$deal->stage_id}\n";
    echo "Interview Result: " . (!empty($deal->interview_result) ? 'ЕСТЬ (' . substr($deal->interview_result, 0, 50) . '...)' : 'ПУСТО!!!') . "\n";
    echo "---\n";
}

echo "\nЛогика отчета:\n";
echo "- Собеседование запланировано (C1:3): " . (in_array('C1:3', $deals->pluck('stage_id')->toArray()) ? 'ДА' : 'НЕТ') . "\n";
echo "- Собеседование с заказчиком (interview_result): " . (!empty($deals->first()->interview_result) ? 'ДА' : 'НЕТ') . "\n";

echo "\n✅ Проверка завершена\n";

