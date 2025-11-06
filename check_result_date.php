<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Services\Bitrix24Client;

echo "=== ПРОВЕРКА ДАТЫ РЕЗУЛЬТАТА ===\n\n";

$taskId = 347737;
$client = new Bitrix24Client();

$resultResponse = $client->get('tasks.task.result.list', ['taskId' => $taskId]);

echo "Полный ответ API:\n";
print_r($resultResponse);

echo "\n✅ Проверка завершена\n";

