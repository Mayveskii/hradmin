<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ПРОВЕРКА ПОЛЕЙ КАРИМОВОЙ ===\n\n";

$deal = DealStageSnapshot::where('deal_id', 14869)
    ->whereDate('changed_at', '2025-11-06')
    ->first();

if ($deal) {
    echo "Deal ID: {$deal->deal_id}\n";
    echo "Название: {$deal->deal_title}\n";
    echo "Стадия: {$deal->stage_id}\n\n";
    
    echo "ПОЛЯ:\n";
    echo "  interview_completed (UF_CRM_1760529061059): " . ($deal->interview_completed ? 'TRUE (✓ Интервью проведено)' : 'FALSE') . "\n";
    echo "  interview_result (результат в задаче): " . (!empty($deal->interview_result) ? 'ЗАПОЛНЕНО (✓ Собеседование с заказчиком)' : 'ПУСТО') . "\n";
    
    echo "\nКолонки в отчете:\n";
    echo "  4. Интервью проведено: " . ($deal->interview_completed ? '✓' : '') . "\n";
    echo "  7. Собеседование с заказчиком: " . (!empty($deal->interview_result) ? '✓' : '') . "\n";
} else {
    echo "Запись не найдена\n";
}

echo "\n✅ Проверка завершена\n";

