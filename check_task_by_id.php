<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Services\Bitrix24Client;

echo "=== ПРОВЕРКА КОНКРЕТНОЙ ЗАДАЧИ ===\n\n";

$client = new Bitrix24Client();

// ID задачи из скриншота: 347737
$taskId = 347737;

echo "Получаем задачу {$taskId}...\n\n";

// Попытка 1: tasks.task.get
echo "1. Метод tasks.task.get:\n";
try {
    $response = $client->get('tasks.task.get', ['taskId' => $taskId]);
    
    echo "  RAW RESPONSE:\n";
    print_r($response);
    echo "\n";
} catch (\Exception $e) {
    echo "  Ошибка: " . $e->getMessage() . "\n\n";
}

// Попытка 2: tasks.task.list по ID
echo "2. Метод tasks.task.list с фильтром ID:\n";
try {
    $response = $client->get('tasks.task.list', [
        'filter' => ['ID' => $taskId],
        'select' => ['*']
    ]);
    
    echo "  RAW RESPONSE:\n";
    print_r($response);
    echo "\n";
} catch (\Exception $e) {
    echo "  Ошибка: " . $e->getMessage() . "\n\n";
}

echo "\n✅ Проверка завершена\n";

