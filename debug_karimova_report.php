<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;
use Illuminate\Support\Facades\DB;

echo "=== ДЕБАГ ОТЧЕТА ДЛЯ КАРИМОВОЙ ===\n\n";

$date = '2025-11-06';
$dealId = 14869;

// Воспроизводим логику отчета
$dealsWithActivity = DB::table('deal_stage_snapshots')
    ->select('deal_id')
    ->whereDate('changed_at', $date)
    ->get()
    ->pluck('deal_id')
    ->unique()
    ->toArray();

echo "Есть ли deal_id 14869 в списке активных за {$date}: " . (in_array($dealId, $dealsWithActivity) ? 'ДА' : 'НЕТ') . "\n\n";

// Получаем данные как в отчете
$deal = DealStageSnapshot::where('deal_id', $dealId)
    ->whereDate('changed_at', $date)
    ->orderBy('changed_at', 'desc')
    ->first();

if ($deal) {
    echo "Найдена запись:\n";
    echo "  ID: {$deal->id}\n";
    echo "  Deal ID: {$deal->deal_id}\n";
    echo "  Deal Title: {$deal->deal_title}\n";
    echo "  Stage ID: {$deal->stage_id}\n";
    echo "  Changed At: {$deal->changed_at}\n";
    echo "  Interview Result: " . (empty($deal->interview_result) ? 'ПУСТО!!!' : 'ЗАПОЛНЕНО: ' . substr($deal->interview_result, 0, 50)) . "\n";
    echo "  Interview Result is empty: " . (empty($deal->interview_result) ? 'TRUE (НЕ БУДЕТ ГАЛКИ!)' : 'FALSE (ГАЛКА ДОЛЖНА БЫТЬ)') . "\n";
    echo "  !empty(\$deal->interview_result): " . (!empty($deal->interview_result) ? 'TRUE (ГАЛКА)' : 'FALSE (НЕТ ГАЛКИ)') . "\n";
} else {
    echo "Запись НЕ найдена!\n";
}

echo "\n✅ Дебаг завершен\n";

