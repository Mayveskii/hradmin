<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ПРОВЕРКА КАРИМОВА АЛИНА ===\n\n";

// Ищем сделку
$deals = DealStageSnapshot::where('deal_title', 'LIKE', '%Каримова%Алина%')
    ->orWhere('candidate_name', 'LIKE', '%Каримова%Алина%')
    ->get();

if ($deals->count() === 0) {
    echo "Сделка не найдена\n";
    exit;
}

foreach ($deals as $deal) {
    echo "Deal ID: {$deal->deal_id}\n";
    echo "Название: {$deal->deal_title}\n";
    echo "Стадия: {$deal->stage_id}\n";
    echo "Дата изменения: {$deal->changed_at}\n";
    echo "Interview Result (UF_CRM_1744097031): " . ($deal->interview_result ?? 'NULL') . "\n";
    echo "Interview Completed (UF_CRM_1760529061059): " . ($deal->interview_completed ? 'ДА' : 'НЕТ') . "\n";
    echo "---\n";
}

// Проверяем через API
$webhook = config('services.bitrix24.webhook');
$client = new \GuzzleHttp\Client(['base_uri' => $webhook]);

try {
    // Ищем сделку по имени
    $response = $client->get('crm.deal.list', [
        'query' => [
            'filter' => ['TITLE' => '%Каримова%'],
            'select' => ['ID', 'TITLE', 'STAGE_ID', 'UF_CRM_1744097031']
        ]
    ]);
    
    $data = json_decode($response->getBody()->getContents(), true);
    
    echo "\n=== ДАННЫЕ ИЗ B24 API ===\n";
    if (isset($data['result']) && count($data['result']) > 0) {
        foreach ($data['result'] as $deal) {
            echo "Deal ID: {$deal['ID']}\n";
            echo "Название: {$deal['TITLE']}\n";
            echo "Стадия: {$deal['STAGE_ID']}\n";
            echo "UF_CRM_1744097031: " . ($deal['UF_CRM_1744097031'] ?? 'ПУСТО') . "\n";
            echo "---\n";
        }
    } else {
        echo "Сделка не найдена в B24\n";
    }
} catch (\Exception $e) {
    echo "Ошибка API: " . $e->getMessage() . "\n";
}

echo "\n✅ Проверка завершена\n";

