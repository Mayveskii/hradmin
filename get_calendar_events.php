<?php

require __DIR__.'/vendor/autoload.php';

$baseUrl = 'https://danila-master.bitrix24.ru/rest/6935/fwolas3pa4er0a6g/';

echo "=== ПОЛУЧАЕМ СОБЫТИЯ КАЛЕНДАРЯ ===\n\n";

// Елена Пономарёва
$userId = 6265;

// Получаем события за последние 7 дней
$from = date('Y-m-d', strtotime('-7 days'));
$to = date('Y-m-d', strtotime('+1 day'));

// Пробуем разные типы календарей
$types = ['user', 'company'];

$allEvents = [];
foreach ($types as $type) {
    $url = $baseUrl . "calendar.event.get?type={$type}&ownerId={$userId}&from={$from}&to={$to}";
    echo "Пробуем тип: {$type}\n";
    
    $response = @file_get_contents($url);
    if ($response) {
        $data = json_decode($response, true);
        if (isset($data['result']) && is_array($data['result'])) {
            $allEvents = array_merge($allEvents, $data['result']);
            echo "  Найдено: " . count($data['result']) . " событий\n";
        }
    }
}

echo "\nВсего событий: " . count($allEvents) . "\n\n";
$data = ['result' => $allEvents];

if (isset($data['result'])) {
    $events = $data['result'];
    echo "Найдено событий: " . count($events) . "\n\n";
    
    foreach ($events as $event) {
        if (stripos($event['NAME'] ?? '', 'Каримова') !== false ||
            stripos($event['DESCRIPTION'] ?? '', 'Каримова') !== false) {
            echo "=== СОБЫТИЕ ПРО КАРИМОВУ ===\n";
            echo "ID: {$event['ID']}\n";
            echo "Название: {$event['NAME']}\n";
            echo "Дата: {$event['DATE_FROM']} - {$event['DATE_TO']}\n";
            echo "Статус (STATUS): " . ($event['STATUS'] ?? 'N/A') . "\n";
            echo "Завершено (COMPLETED): " . ($event['COMPLETED'] ?? 'N/A') . "\n";
            echo "CRM связь: " . json_encode($event['UF_CRM_CAL_EVENT'] ?? []) . "\n";
            echo "\nВСЕ ПОЛЯ:\n";
            print_r($event);
            echo "\n\n";
        }
    }
} else {
    echo "Ошибка: " . ($data['error_description'] ?? 'Unknown') . "\n";
}

echo "\n=== ВЫВОД ===\n";
echo "Ищите поле STATUS или COMPLETED в событии календаря\n";
echo "Если STATUS='Y' или COMPLETED='Y' = событие завершено\n";

