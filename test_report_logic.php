<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ТЕСТ ЛОГИКИ ОТЧЕТА ДЛЯ КАРИМОВОЙ ===\n\n";

$dealId = 14869;

// Получаем ВСЕ записи по сделке
$allDeals = DealStageSnapshot::where('deal_id', $dealId)
    ->orderBy('changed_at', 'asc')
    ->get();

echo "Всего записей по сделке {$dealId}: " . $allDeals->count() . "\n\n";

echo "История стадий:\n";
foreach ($allDeals as $deal) {
    echo "Дата: {$deal->changed_at->format('Y-m-d H:i:s')}\n";
    echo "Стадия: {$deal->stage_id} ({$deal->stage_name})\n";
    echo "Interview Result: " . (!empty($deal->interview_result) ? substr($deal->interview_result, 0, 50) . '...' : 'НЕТ') . "\n";
    echo "---\n";
}

echo "\n✅ Тест завершен\n";

