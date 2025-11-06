<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ТЕСТ ЛОГИКИ ОТЧЕТА ДЛЯ КАРИМОВОЙ ===\n\n";

$dealId = 14869;
$reportDate = '2025-11-05'; // Дата отчета

// Получаем все записи по этой сделке за день
$deals = DealStageSnapshot::where('deal_id', $dealId)
    ->whereDate('changed_at', $reportDate)
    ->get();

echo "Записей по сделке {$dealId} за {$reportDate}: " . $deals->count() . "\n\n";

if ($deals->count() > 0) {
    foreach ($deals as $deal) {
        echo "Stage: {$deal->stage_id}\n";
        echo "Changed at: {$deal->changed_at}\n";
        echo "Interview Result: " . (!empty($deal->interview_result) ? 'ЕСТЬ' : 'НЕТ') . "\n";
        echo "---\n";
    }
    
    // Берем первую запись (как в отчете)
    $deal = $deals->first();
    echo "\nПроверка логики для отчета:\n";
    echo "Interview Result не пустой: " . (!empty($deal->interview_result) ? 'ДА' : 'НЕТ') . "\n";
    echo "Галочка должна быть: " . (!empty($deal->interview_result) ? 'ДА' : 'НЕТ') . "\n";
} else {
    echo "Записей за эту дату нет\n";
}

echo "\n✅ Тест завершен\n";

