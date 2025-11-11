<?php
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo "Проверка всех сделок из сегодняшнего отчёта...\n\n";

$today = now()->format('Y-m-d');
$dealIds = \App\Models\DealStageSnapshot::whereDate('changed_at', $today)
    ->distinct()
    ->pluck('deal_id')
    ->take(10)
    ->toArray();

echo "Найдено сделок: " . count($dealIds) . "\n\n";

// Синхронизируем
$syncService = app(\App\Services\IncrementalSyncService::class);
$dayStart = \Carbon\Carbon::parse($today)->startOfDay();
$dayEnd = (clone $dayStart)->endOfDay();

echo "Синхронизация...\n";
$syncService->syncRecentDeals($dealIds, $dayStart);
$syncService->syncTaskResults($dealIds, $dayStart, $dayEnd);
$syncService->syncStageHistory($dealIds, $dayStart, $dayEnd);
echo "✓ Синхронизация завершена\n\n";

// Проверяем результаты
echo "Проверка ответственных:\n";
$empty = 0;
$filled = 0;

foreach ($dealIds as $dealId) {
    $snap = \App\Models\DealStageSnapshot::where('deal_id', $dealId)
        ->orderBy('changed_at', 'desc')
        ->first();
    
    if (empty($snap->assigned_by_name)) {
        $empty++;
        echo "❌ Deal #{$dealId}: ПУСТО (ID: {$snap->assigned_by_id})\n";
    } else {
        $filled++;
    }
}

echo "\n=== ИТОГО ===\n";
echo "Заполнено: {$filled}\n";
echo "Пусто: {$empty}\n";
echo "Процент актуальности: " . round(($filled / count($dealIds)) * 100, 1) . "%\n";

if ($empty === 0) {
    echo "\n✅ 100% АКТУАЛЬНОСТЬ ДОСТИГНУТА!\n";
} else {
    echo "\n❌ ЕСТЬ ПРОБЛЕМЫ С АКТУАЛЬНОСТЬЮ\n";
}

