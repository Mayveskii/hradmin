<?php
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo "Ищу Чанышева Шамиля...\n\n";

// Ищем сделку
$snapshots = \App\Models\DealStageSnapshot::where('deal_title', 'LIKE', '%Чанышев%Шамиль%')
    ->orWhere('candidate_name', 'LIKE', '%Чанышев%Шамиль%')
    ->orderBy('changed_at', 'desc')
    ->get();

if ($snapshots->isEmpty()) {
    echo "Сделка не найдена. Попробую другие варианты...\n";
    $snapshots = \App\Models\DealStageSnapshot::where('deal_title', 'LIKE', '%Чанышев%')
        ->orWhere('candidate_name', 'LIKE', '%Чанышев%')
        ->orderBy('changed_at', 'desc')
        ->limit(10)
        ->get();
}

if ($snapshots->isEmpty()) {
    echo "❌ Сделка не найдена в БД\n";
    exit(1);
}

echo "Найдено записей: " . $snapshots->count() . "\n\n";

$dealId = $snapshots->first()->deal_id;
echo "Deal ID: {$dealId}\n";
echo "Название: " . $snapshots->first()->deal_title . "\n\n";

// Проверяем в Bitrix24
echo "=== ПРОВЕРКА В BITRIX24 ===\n";
$client = app(\App\Services\Bitrix24Client::class);
$response = $client->get('crm.deal.get.json', ['ID' => $dealId]);

if (isset($response['result'])) {
    $deal = $response['result'];
    echo "UF_CRM_1760529061059 (interview_completed): " . ($deal['UF_CRM_1760529061059'] ?? 'null') . "\n";
    echo "UF_CRM_1758696624647 (uf_crm_selected): " . ($deal['UF_CRM_1758696624647'] ?? 'null') . "\n";
    echo "STAGE_ID: " . ($deal['STAGE_ID'] ?? 'null') . "\n";
    echo "DATE_MODIFY: " . ($deal['DATE_MODIFY'] ?? 'null') . "\n";
}

// Проверяем задачи
echo "\n=== ЗАДАЧИ ПО СДЕЛКЕ ===\n";
$tasksResponse = $client->get('tasks.task.list', [
    'filter' => [
        'UF_CRM_TASK' => "D_{$dealId}",
    ],
    'select' => ['ID', 'TITLE', 'STATUS', 'CHANGED_DATE'],
]);

$tasks = $tasksResponse['result']['tasks'] ?? [];
echo "Найдено задач: " . count($tasks) . "\n";

foreach ($tasks as $task) {
    echo "\nЗадача #{$task['id']}:\n";
    echo "  Название: {$task['title']}\n";
    echo "  Статус: {$task['status']}\n";
    echo "  Изменена: {$task['changedDate']}\n";
    
    // Проверяем результат задачи
    $resultResponse = $client->get('tasks.task.result.list', ['taskId' => $task['id']]);
    $results = $resultResponse['result'] ?? [];
    
    if (!empty($results)) {
        $latestResult = is_array($results) ? end($results) : $results;
        $resultText = $latestResult['text'] ?? $latestResult['TEXT'] ?? 'N/A';
        echo "  Результат: {$resultText}\n";
    } else {
        echo "  Результат: НЕТ\n";
    }
}

// Проверяем в БД
echo "\n=== ДАННЫЕ В БД ===\n";
$latestSnapshot = \App\Models\DealStageSnapshot::where('deal_id', $dealId)
    ->orderBy('changed_at', 'desc')
    ->first();

echo "Interview Completed: " . ($latestSnapshot->interview_completed ? 'ДА' : 'НЕТ') . "\n";
echo "Interview Result: " . ($latestSnapshot->interview_result ?: 'N/A') . "\n";
echo "Stage ID: {$latestSnapshot->stage_id}\n";
echo "Synced At: {$latestSnapshot->synced_at}\n";

// Проверяем записи за сегодня
echo "\n=== ЗАПИСИ ЗА СЕГОДНЯ ===\n";
$todaySnapshots = \App\Models\DealStageSnapshot::where('deal_id', $dealId)
    ->whereDate('changed_at', now()->format('Y-m-d'))
    ->orderBy('changed_at', 'desc')
    ->get();

foreach ($todaySnapshots as $snap) {
    echo "\n{$snap->changed_at} | Stage: {$snap->stage_id} | Interview: " . 
         ($snap->interview_completed ? 'ДА' : 'НЕТ') . 
         " | Result: " . ($snap->interview_result ?: 'N/A') . "\n";
}

