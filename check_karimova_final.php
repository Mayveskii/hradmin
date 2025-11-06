<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ПРОВЕРКА КАРИМОВА АЛИНА В БАЗЕ ===\n\n";

$deal = DealStageSnapshot::where('deal_id', 14869)
    ->orderBy('changed_at', 'desc')
    ->first();

if ($deal) {
    echo "Deal ID: {$deal->deal_id}\n";
    echo "Название: {$deal->deal_title}\n";
    echo "Стадия: {$deal->stage_id}\n";
    echo "Interview Result: " . ($deal->interview_result ? substr($deal->interview_result, 0, 100) . '...' : 'NULL') . "\n";
    echo "\n";
    
    if (!empty($deal->interview_result)) {
        echo "✅ Результат собеседования ЕСТЬ - галочка должна отображаться в отчете\n";
    } else {
        echo "❌ Результат собеседования ОТСУТСТВУЕТ\n";
    }
} else {
    echo "Сделка не найдена\n";
}

echo "\n✅ Проверка завершена\n";

