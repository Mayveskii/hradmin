<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ВСЕ ЗАПИСИ КАРИМОВОЙ ЗА 6 НОЯБРЯ ===\n\n";

$deals = DealStageSnapshot::where('deal_id', 14869)
    ->whereDate('changed_at', '2025-11-06')
    ->get();

echo "Найдено записей: " . $deals->count() . "\n\n";

foreach ($deals as $deal) {
    echo "ID записи: {$deal->id}\n";
    echo "Deal ID: {$deal->deal_id}\n";
    echo "Дата: {$deal->changed_at}\n";
    echo "Стадия: {$deal->stage_id}\n";
    echo "interview_completed: " . ($deal->interview_completed ? 'TRUE' : 'FALSE') . "\n";
    echo "interview_result: " . (!empty($deal->interview_result) ? 'ЗАПОЛНЕНО' : 'ПУСТО') . "\n";
    echo "---\n";
}

echo "\n✅ Проверка завершена\n";

