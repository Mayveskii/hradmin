<?php
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$dealId = 16845;
echo "Тестируем синхронизацию ответственного для сделки #{$dealId}...\n\n";

$syncService = app(\App\Services\IncrementalSyncService::class);
$syncService->syncRecentDeals([$dealId], now()->subDay(1));

$snap = \App\Models\DealStageSnapshot::where('deal_id', $dealId)->orderBy('changed_at', 'desc')->first();
echo "Результат:\n";
echo "Assigned By ID: " . ($snap->assigned_by_id ?: 'ПУСТО') . "\n";
echo "Assigned By Name: " . ($snap->assigned_by_name ?: 'ПУСТО') . "\n";

if (!empty($snap->assigned_by_name)) {
    echo "\n✅ ИСПРАВЛЕНО! Ответственный заполнен.\n";
} else {
    echo "\n❌ Проблема НЕ решена.\n";
}

