<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;

$dealId = 14869; // Каримова Алина

echo "=== СИНХРОНИЗАЦИЯ СДЕЛКИ {$dealId} ===\n\n";

$client = new Bitrix24Client();

try {
    // Проверяем наличие результата в задачах по сделке
    $interviewResult = null;
    $tasksResponse = $client->get('tasks.task.list', [
        'filter' => ['UF_CRM_TASK' => 'D_' . $dealId],
        'select' => ['ID', 'TITLE']
    ]);
    
    echo "Найдено задач: " . (isset($tasksResponse['result']['tasks']) ? count($tasksResponse['result']['tasks']) : 0) . "\n";
    
    if (isset($tasksResponse['result']['tasks']) && count($tasksResponse['result']['tasks']) > 0) {
        foreach ($tasksResponse['result']['tasks'] as $task) {
            echo "Проверяю задачу {$task['id']}: {$task['title']}\n";
            $resultResponse = $client->get('tasks.task.result.list', ['taskId' => $task['id']]);
            if (isset($resultResponse['result']) && count($resultResponse['result']) > 0) {
                $interviewResult = $resultResponse['result'][0]['text'] ?? 'Результат зафиксирован';
                echo "  ✓ Найден результат: " . substr($interviewResult, 0, 100) . "...\n";
                break;
            } else {
                echo "  - Результата нет\n";
            }
        }
    }
    
    if ($interviewResult) {
        echo "\n✓ Обновляю сделку {$dealId} с результатом собеседования\n";
        DealStageSnapshot::where('deal_id', $dealId)
            ->update(['interview_result' => $interviewResult]);
        
        echo "✓ Сделка обновлена\n";
    } else {
        echo "\n✗ Результат не найден, сделка не обновлена\n";
    }
    
} catch (\Exception $e) {
    echo "Ошибка: " . $e->getMessage() . "\n";
}

echo "\n✅ Синхронизация завершена\n";

