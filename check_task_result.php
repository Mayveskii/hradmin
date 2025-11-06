<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Services\Bitrix24Client;

echo "=== ПРОВЕРКА РЕЗУЛЬТАТА ЗАДАЧИ 347737 ===\n\n";

$taskId = 347737;
$client = new Bitrix24Client();

try {
    // Получаем полную информацию о задаче
    $data = $client->get('tasks.task.get', [
        'taskId' => $taskId,
        'select' => ['*', 'UF_*']
    ]);
    
    if (isset($data['result']['task'])) {
        $task = $data['result']['task'];
        
        echo "Task ID: {$task['id']}\n";
        echo "Название: {$task['title']}\n";
        echo "Статус: {$task['status']}\n\n";
        
        echo "Все поля задачи:\n";
        foreach ($task as $key => $value) {
            if (is_array($value)) {
                $value = json_encode($value, JSON_UNESCAPED_UNICODE);
            }
            echo "  {$key}: {$value}\n";
        }
    }
    
    echo "\n\n=== РЕЗУЛЬТАТ ЗАДАЧИ (tasks.task.result.list) ===\n";
    
    // Получаем результат задачи
    $resultData = $client->get('tasks.task.result.list', [
        'taskId' => $taskId
    ]);
    
    if (isset($resultData['result'])) {
        echo "Найдено результатов: " . count($resultData['result']) . "\n\n";
        foreach ($resultData['result'] as $result) {
            echo "Result ID: {$result['id']}\n";
            echo "Комментарий ID: {$result['commentId']}\n";
            echo "Статус: {$result['status']}\n";
            echo "Текст: " . substr($result['text'], 0, 200) . "...\n";
            echo "---\n";
        }
    } else {
        echo "Результатов не найдено\n";
    }
    
} catch (\Exception $e) {
    echo "Ошибка: " . $e->getMessage() . "\n";
}

echo "\n✅ Проверка завершена\n";

