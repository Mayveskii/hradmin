<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

// Ищем сделку Легошина
$deal = DealStageSnapshot::where('deal_title', 'LIKE', '%Легошин%')
    ->where('deal_title', 'LIKE', '%Алексей%')
    ->where('deal_title', 'LIKE', '%Павлович%')
    ->orderBy('changed_at', 'desc')
    ->first();

if (!$deal) {
    echo "Сделка не найдена в БД\n";
    exit(1);
}

echo "=== НАЙДЕНА СДЕЛКА В БД ===\n";
echo "Deal ID: {$deal->deal_id}\n";
echo "Title: {$deal->deal_title}\n";
echo "Stage: {$deal->stage_id}\n";
echo "Changed at: {$deal->changed_at}\n\n";

// Все записи по этой сделке
echo "=== ВСЕ ЗАПИСИ ПО ЭТОЙ СДЕЛКЕ ===\n";
$snapshots = DealStageSnapshot::where('deal_id', $deal->deal_id)
    ->orderBy('changed_at', 'desc')
    ->get();

foreach ($snapshots as $snap) {
    echo "{$snap->changed_at} | {$snap->stage_id} | {$snap->deal_title}\n";
}

echo "\n=== ЗАПРОС К BITRIX24 API ===\n";

$baseUrl = env('B24_BASE_URL');
$dealId = $deal->deal_id;

// Получаем данные сделки из B24
$url = $baseUrl . "crm.deal.get?ID={$dealId}";
$response = file_get_contents($url);
$data = json_decode($response, true);

if (!isset($data['result'])) {
    echo "Ошибка получения данных из B24\n";
    var_dump($data);
    exit(1);
}

$b24Deal = $data['result'];

echo "B24 Title: {$b24Deal['TITLE']}\n";
echo "B24 Stage: {$b24Deal['STAGE_ID']}\n";
echo "B24 Moved: {$b24Deal['MOVED_TIME']}\n";
echo "B24 Date Create: {$b24Deal['DATE_CREATE']}\n";

// Получаем историю стадий из B24
echo "\n=== ИСТОРИЯ СТАДИЙ ИЗ B24 ===\n";
$url = $baseUrl . "crm.timeline.list?filter[ASSOCIATED_ENTITY_ID]={$dealId}&filter[ASSOCIATED_ENTITY_TYPE_ID]=2";
$response = file_get_contents($url);
$timeline = json_decode($response, true);

if (isset($timeline['result'])) {
    foreach ($timeline['result'] as $event) {
        if (isset($event['CREATED']) && isset($event['TEXT'])) {
            echo "{$event['CREATED']} | {$event['TEXT']}\n";
        }
    }
}

echo "\n=== РАЗЛИЧИЯ ===\n";
echo "Текущая стадия в БД: {$deal->stage_id}\n";
echo "Текущая стадия в B24: {$b24Deal['STAGE_ID']}\n";
echo "СОВПАДАЮТ: " . ($deal->stage_id === $b24Deal['STAGE_ID'] ? "ДА" : "НЕТ") . "\n";

