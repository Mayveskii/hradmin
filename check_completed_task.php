<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Services\Bitrix24Client;

echo "=== ПРОВЕРКА ЗАВЕРШЕННОЙ ЗАДАЧИ ===\n\n";

$client = new Bitrix24Client();

$dealId = 14869; // Из ufCrmTask задачи 347737

echo "Ищем задачи для сделки {$dealId}...\n\n";

try {
    $response = $client->get('tasks.task.list', [
        'filter' => ['UF_CRM_TASK' => 'D_' . $dealId],
        'select' => ['ID', 'TITLE', 'STATUS', 'CLOSED_DATE', 'COMMENTS_COUNT', 'UF_CRM_TASK']
    ]);
    
    if (isset($response['result']['tasks']) && !empty($response['result']['tasks'])) {
        echo "Найдено задач: " . count($response['result']['tasks']) . "\n\n";
        
        foreach ($response['result']['tasks'] as $task) {
            echo "Задача ID: {$task['id']}\n";
            echo "Название: {$task['title']}\n";
            echo "Статус: {$task['status']} (5 = завершена)\n";
            echo "Закрыта: " . ($task['closedDate'] ?? 'НЕТ') . "\n";
            echo "Комментариев: {$task['commentsCount']}\n";
            echo "UF_CRM_TASK: " . json_encode($task['ufCrmTask'] ?? []) . "\n";
            
            // Критерий для галочки: status=5 (завершена) И есть комментарии (>0)
            $shouldHaveCheckmark = ($task['status'] == 5 && $task['commentsCount'] > 0);
            echo "✓ Должна быть галка в отчете: " . ($shouldHaveCheckmark ? 'ДА' : 'НЕТ') . "\n";
            echo "---\n\n";
        }
    } else {
        echo "Задачи не найдены\n";
    }
} catch (\Exception $e) {
    echo "Ошибка: " . $e->getMessage() . "\n";
}

echo "\n=== ВЫВОД ===\n";
echo "Логика для галочки 'Собеседование с заказчиком':\n";
echo "1. Получаем задачи для сделки через tasks.task.list с фильтром UF_CRM_TASK = 'D_{dealId}'\n";
echo "2. Если есть хотя бы одна задача со status=5 (завершена) И commentsCount>0 - ставим галку\n";
echo "\n✅ Проверка завершена\n";

