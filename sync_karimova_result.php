<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;

echo "=== СИНХРОНИЗАЦИЯ РЕЗУЛЬТАТА КАРИМОВОЙ ===\n\n";

$dealId = 14869;
$client = new Bitrix24Client();

// Проверяем наличие результата в задачах
$interviewResult = null;
$resultDate = null;

$tasksResponse = $client->get('tasks.task.list', [
    'filter' => ['UF_CRM_TASK' => 'D_' . $dealId],
    'select' => ['ID', 'TITLE']
]);

if (isset($tasksResponse['result']['tasks']) && count($tasksResponse['result']['tasks']) > 0) {
    foreach ($tasksResponse['result']['tasks'] as $task) {
        echo "Проверяю задачу {$task['id']}: {$task['title']}\n";
        $resultResponse = $client->get('tasks.task.result.list', ['taskId' => $task['id']]);
        if (isset($resultResponse['result']) && count($resultResponse['result']) > 0) {
            $result = $resultResponse['result'][0];
            $interviewResult = $result['text'] ?? 'Результат зафиксирован';
            $resultDate = $result['createdDate'] ?? null;
            echo "  ✓ Найден результат\n";
            echo "  Дата: {$resultDate}\n";
            echo "  Текст: " . substr($interviewResult, 0, 50) . "...\n";
            break;
        }
    }
}

if ($interviewResult && $resultDate) {
    $resultDateTime = \Carbon\Carbon::parse($resultDate);
    
    echo "\n✓ Результат найден, дата: {$resultDateTime}\n";
    
    // Проверяем есть ли уже запись за эту дату
    $existingRecord = DealStageSnapshot::where('deal_id', $dealId)
        ->whereDate('changed_at', $resultDateTime->toDateString())
        ->first();
    
    if (!$existingRecord) {
        echo "Записи за эту дату нет, создаю...\n";
        
        // Берем последнюю запись для копирования данных
        $lastRecord = DealStageSnapshot::where('deal_id', $dealId)
            ->orderBy('changed_at', 'desc')
            ->first();
        
        if ($lastRecord) {
            $newRecord = $lastRecord->replicate();
            $newRecord->changed_at = $resultDateTime;
            $newRecord->synced_at = now();
            $newRecord->interview_result = $interviewResult;
            $newRecord->save();
            
            echo "✅ Создана запись ID: {$newRecord->id}\n";
            echo "✅ Каримова появится в отчете за {$resultDateTime->format('d.m.Y')} с галочкой 'Собеседование с заказчиком'\n";
        }
    } else {
        echo "Запись за эту дату уже существует (ID: {$existingRecord->id})\n";
        $existingRecord->interview_result = $interviewResult;
        $existingRecord->save();
        echo "✅ Обновлен результат в существующей записи\n";
    }
} else {
    echo "❌ Результат не найден\n";
}

echo "\n✅ Синхронизация завершена\n";

