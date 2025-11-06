<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$webhook = config('services.bitrix24.webhook');
$client = new \GuzzleHttp\Client(['base_uri' => $webhook]);

echo "=== ПРОВЕРКА ЗАДАЧИ КАРИМОВА АЛИНА ===\n\n";

$dealId = 14869;

try {
    // Получаем задачи по сделке
    $response = $client->get('tasks.task.list', [
        'query' => [
            'filter' => [
                'UF_CRM_TASK' => 'D_' . $dealId
            ],
            'select' => ['ID', 'TITLE', 'STATUS', 'CREATED_DATE', 'CLOSED_DATE']
        ]
    ]);
    
    $data = json_decode($response->getBody()->getContents(), true);
    
    echo "Найдено задач: " . (isset($data['result']['tasks']) ? count($data['result']['tasks']) : 0) . "\n\n";
    
    if (isset($data['result']['tasks']) && count($data['result']['tasks']) > 0) {
        foreach ($data['result']['tasks'] as $task) {
            echo "Task ID: {$task['id']}\n";
            echo "Название: {$task['title']}\n";
            echo "Статус: {$task['status']}\n";
            echo "Создана: {$task['createdDate']}\n";
            echo "Закрыта: " . ($task['closedDate'] ?? 'НЕТ') . "\n";
            
            // Получаем комментарии к задаче
            $commResponse = $client->get('task.commentitem.getlist', [
                'query' => [
                    'TASKID' => $task['id']
                ]
            ]);
            
            $commData = json_decode($commResponse->getBody()->getContents(), true);
            $commCount = isset($commData['result']) ? count($commData['result']) : 0;
            
            echo "Комментариев: {$commCount}\n";
            
            if ($commCount > 0) {
                echo "Последний комментарий:\n";
                $lastComment = end($commData['result']);
                echo "  Автор ID: {$lastComment['AUTHOR_ID']}\n";
                echo "  Дата: {$lastComment['POST_DATE']}\n";
                echo "  Текст: " . substr($lastComment['POST_MESSAGE'], 0, 100) . "...\n";
            }
            
            echo "---\n";
        }
    }
    
} catch (\Exception $e) {
    echo "Ошибка: " . $e->getMessage() . "\n";
}

echo "\n✅ Проверка завершена\n";

