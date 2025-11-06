<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Services\Bitrix24Client;

echo "=== ПРОВЕРКА СВЯЗИ ЗАДАЧИ С CRM ===\n\n";

$client = new Bitrix24Client();

$taskId = 347737;

echo "Получаем полную информацию о задаче {$taskId}...\n\n";

try {
    $response = $client->get('tasks.task.get', [
        'taskId' => $taskId,
        'select' => ['*', 'UF_*']
    ]);
    
    if (isset($response['result']['task'])) {
        $task = $response['result']['task'];
        
        echo "Название: {$task['title']}\n";
        echo "Статус: {$task['status']}\n";
        echo "Закрыта: " . ($task['closedDate'] ?? 'НЕТ') . "\n";
        echo "Комментариев: {$task['commentsCount']}\n\n";
        
        // Ищем UF поля (связь с CRM)
        echo "UF_ поля (связь с CRM):\n";
        foreach ($task as $key => $value) {
            if (strpos($key, 'UF_') === 0 || strpos($key, 'uf') === 0) {
                echo "  {$key}: ";
                if (is_array($value)) {
                    echo json_encode($value, JSON_UNESCAPED_UNICODE);
                } else {
                    echo $value;
                }
                echo "\n";
            }
        }
    }
} catch (\Exception $e) {
    echo "Ошибка: " . $e->getMessage() . "\n";
}

// Проверяем можем ли найти задачи по CRM-сущности
echo "\n\nПопытка найти задачи для сделки 305199 (из описания задачи):\n";
try {
    $response = $client->get('tasks.task.list', [
        'filter' => ['UF_CRM_TASK' => 'D_305199'],
        'select' => ['ID', 'TITLE', 'STATUS', 'CLOSED_DATE', 'UF_CRM_TASK']
    ]);
    
    if (isset($response['result']['tasks'])) {
        echo "Найдено задач: " . count($response['result']['tasks']) . "\n";
        foreach ($response['result']['tasks'] as $task) {
            echo "  ID: {$task['id']}, Статус: {$task['status']}, UF_CRM_TASK: ";
            print_r($task['ufCrmTask'] ?? 'нет');
            echo "\n";
        }
    } else {
        echo "Задачи не найдены\n";
    }
} catch (\Exception $e) {
    echo "Ошибка: " . $e->getMessage() . "\n";
}

echo "\n✅ Проверка завершена\n";

