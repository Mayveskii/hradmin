<?php
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$dealId = 16845;
echo "Принудительная синхронизация сделки #{$dealId} (Чанышев)...\n\n";

$syncService = app(\App\Services\IncrementalSyncService::class);

echo "1. Синхронизация свежих данных сделки...\n";
$syncService->syncRecentDeals([$dealId], now()->subDay(1)); // За последние сутки
echo "   ✓ Готово\n\n";

echo "2. Синхронизация результатов задач...\n";
$syncService->syncTaskResults([$dealId], now()->subDays(7), now());
echo "   ✓ Готово\n\n";

echo "3. Синхронизация истории стадий...\n";
$syncService->syncStageHistory([$dealId], now()->subDays(7), now());
echo "   ✓ Готово\n\n";

// Проверяем результат
echo "=== ПРОВЕРКА РЕЗУЛЬТАТА ===\n";
$snapshot = \App\Models\DealStageSnapshot::where('deal_id', $dealId)
    ->orderBy('changed_at', 'desc')
    ->first();

echo "Interview Completed: " . ($snapshot->interview_completed ? 'ДА' : 'НЕТ') . "\n";
echo "Interview Result: " . ($snapshot->interview_result ?: 'N/A') . "\n";
echo "Synced At: {$snapshot->synced_at}\n";

if ($snapshot->interview_completed) {
    echo "\n✅ ИСПРАВЛЕНО! Интервью проведено теперь отмечено.\n";
} else {
    echo "\n❌ Проблема НЕ решена. Требуется дополнительное исследование.\n";
}

