<?php
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$dealId = 16845;
$snap = \App\Models\DealStageSnapshot::where('deal_id', $dealId)->orderBy('changed_at', 'desc')->first();
echo "Deal ID: {$dealId}\n";
echo "Assigned By ID: " . ($snap->assigned_by_id ?: 'ПУСТО') . "\n";
echo "Assigned By Name: " . ($snap->assigned_by_name ?: 'ПУСТО') . "\n";

// Проверяем в Bitrix24
$client = app(\App\Services\Bitrix24Client::class);
$response = $client->get('crm.deal.get.json', ['ID' => $dealId]);
if (isset($response['result'])) {
    echo "\nВ Bitrix24:\n";
    echo "ASSIGNED_BY_ID: " . ($response['result']['ASSIGNED_BY_ID'] ?? 'null') . "\n";
}

