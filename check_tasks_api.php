<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Services\Bitrix24Client;

echo "=== ПРОВЕРКА API ЗАДАЧ B24 ===\n\n";

$client = new Bitrix24Client();

// Тестовая сделка из примера
$testDealId = 305199; // Каримова Алина

echo "Проверяем задачи для сделки {$testDealId}...\n\n";

// Попытка 1: tasks.task.list с фильтром по UF_CRM_TASK (связь с CRM)
echo "1. Метод tasks.task.list с фильтром UF_CRM_TASK:\n";
try {
    $response = $client->get('tasks.task.list', [
        'filter' => [
            'UF_CRM_TASK' => ['D_' . $testDealId]
        ],
        'select' => ['ID', 'TITLE', 'STATUS', 'CLOSED_DATE', 'DESCRIPTION']
    ]);
    
    if (empty($response)) {
        echo "  Пусто (нет задач или нет доступа)\n\n";
    } else {
        echo "  Найдено задач: " . count($response) . "\n";
        foreach ($response as $task) {
            echo "  Задача ID: {$task['ID']}\n";
            echo "  Название: {$task['TITLE']}\n";
            echo "  Статус: {$task['STATUS']}\n";
            echo "  Закрыта: " . ($task['CLOSED_DATE'] ?? 'нет') . "\n";
            echo "  ---\n";
        }
    }
} catch (\Exception $e) {
    echo "  Ошибка: " . $e->getMessage() . "\n\n";
}

// Попытка 2: crm.timeline.list для получения активностей
echo "2. Метод crm.timeline.list:\n";
try {
    $response = $client->get('crm.timeline.list', [
        'filter' => [
            'ENTITY_TYPE_ID' => 2, // Deal
            'ENTITY_ID' => $testDealId,
            'TYPE_ID' => 2 // Task
        ],
        'select' => ['ID', 'TYPE_ID', 'ASSOCIATED_ENTITY_ID', 'CREATED', 'COMMENT']
    ]);
    
    if (empty($response)) {
        echo "  Пусто\n\n";
    } else {
        echo "  Найдено записей: " . count($response) . "\n";
        foreach ($response as $item) {
            echo "  Timeline ID: {$item['ID']}\n";
            echo "  Associated Entity: {$item['ASSOCIATED_ENTITY_ID']}\n";
            print_r($item);
        }
    }
} catch (\Exception $e) {
    echo "  Ошибка: " . $e->getMessage() . "\n\n";
}

echo "\n✅ Проверка завершена\n";

