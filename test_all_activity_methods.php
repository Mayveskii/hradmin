<?php

require __DIR__.'/vendor/autoload.php';

$baseUrl = 'https://danila-master.bitrix24.ru/rest/6935/fwolas3pa4er0a6g/';
$dealId = 13873; // Каримова

echo "=== ТЕСТ ВСЕХ СПОСОБОВ ПОЛУЧИТЬ АКТИВНОСТИ ===\n\n";

$methods = [
    'crm.activity.list' => "?filter[OWNER_ID]={$dealId}&filter[OWNER_TYPE_ID]=2",
    'crm.activity.get' => "?id=1", // тестовый ID
    'crm.deal.activity.list' => "?id={$dealId}",
    'calendar.accessibility.get' => "?users[]=6265&from=2025-11-01&to=2025-11-10",
    'calendar.event.get' => "?type=user&ownerId=6265&from=2025-11-01",
];

foreach ($methods as $method => $params) {
    echo "Тест: {$method}\n";
    $url = $baseUrl . $method . $params;
    
    $context = stream_context_create([
        'http' => [
            'ignore_errors' => true,
            'timeout' => 5
        ]
    ]);
    
    $response = @file_get_contents($url, false, $context);
    
    if ($response) {
        $data = json_decode($response, true);
        if (isset($data['result'])) {
            echo "✓ РАБОТАЕТ! Результат: " . (is_array($data['result']) ? count($data['result']) . " записей" : "есть данные") . "\n";
            if ($method === 'crm.activity.list' && is_array($data['result']) && count($data['result']) > 0) {
                echo "ПЕРВАЯ АКТИВНОСТЬ:\n";
                print_r($data['result'][0]);
            }
        } else if (isset($data['error'])) {
            echo "✗ Ошибка: {$data['error']} - {$data['error_description']}\n";
        } else {
            echo "? Неизвестный ответ\n";
        }
    } else {
        echo "✗ Нет ответа\n";
    }
    echo "\n";
}

echo "\n=== ВЫВОД ===\n";
echo "Если ни один метод не работает = у webhook нет прав на чтение активностей\n";
echo "Решение: использовать DATE_MODIFY или другие поля сделки\n";

