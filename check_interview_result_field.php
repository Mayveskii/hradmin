<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ПРОВЕРКА ПОЛЯ INTERVIEW_RESULT ===\n\n";

// Статистика
$total = DealStageSnapshot::distinct('deal_id')->count();
$withResult = DealStageSnapshot::whereNotNull('interview_result')
    ->where('interview_result', '!=', '')
    ->distinct('deal_id')
    ->count();

echo "Всего уникальных сделок: {$total}\n";
echo "С заполненным результатом собеседования: {$withResult}\n\n";

// Примеры с заполненным полем
$samples = DealStageSnapshot::whereNotNull('interview_result')
    ->where('interview_result', '!=', '')
    ->orderBy('changed_at', 'desc')
    ->limit(5)
    ->get(['deal_id', 'deal_title', 'interview_result']);

if ($samples->count() > 0) {
    echo "Примеры сделок с заполненным результатом:\n";
    foreach ($samples as $sample) {
        echo "  Deal ID: {$sample->deal_id}\n";
        echo "  Название: {$sample->deal_title}\n";
        echo "  Результат: {$sample->interview_result}\n";
        echo "  ---\n";
    }
} else {
    echo "Нет сделок с заполненным результатом (синхронизация еще не завершилась или поле пустое у всех)\n";
}

echo "\n✅ Проверка завершена\n";

