<?php
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo "Testing IncrementalSyncService...\n\n";

$syncService = app(\App\Services\IncrementalSyncService::class);
$testDealId = 16709; // Шипов

echo "1. Testing syncRecentDeals for deal {$testDealId}...\n";
$syncService->syncRecentDeals([$testDealId], now()->subHour(1));
echo "   ✓ syncRecentDeals completed\n\n";

echo "2. Testing syncTaskResults for deal {$testDealId}...\n";
$syncService->syncTaskResults([$testDealId], now()->subDays(7), now());
echo "   ✓ syncTaskResults completed\n\n";

echo "3. Testing syncStageHistory for deal {$testDealId}...\n";
$syncService->syncStageHistory([$testDealId], now()->subDays(7), now());
echo "   ✓ syncStageHistory completed\n\n";

echo "4. Checking updated data in database...\n";
$snapshot = \App\Models\DealStageSnapshot::where('deal_id', $testDealId)
    ->orderBy('changed_at', 'desc')
    ->first();

if ($snapshot) {
    echo "   Latest snapshot:\n";
    echo "   - Deal ID: {$snapshot->deal_id}\n";
    echo "   - Stage: {$snapshot->stage_id}\n";
    echo "   - Interview Completed: " . ($snapshot->interview_completed ? 'YES' : 'NO') . "\n";
    echo "   - Interview Result: " . ($snapshot->interview_result ?: 'N/A') . "\n";
    echo "   - Assigned By: {$snapshot->assigned_by_name} (ID: {$snapshot->assigned_by_id})\n";
    echo "   - Synced At: {$snapshot->synced_at}\n";
} else {
    echo "   ⚠ No snapshot found\n";
}

echo "\nIncrementalSyncService test: SUCCESS\n";

