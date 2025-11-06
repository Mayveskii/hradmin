<?php

require __DIR__.'/vendor/autoload.php';

$baseUrl = 'https://danila-master.bitrix24.ru/rest/6935/fwolas3pa4er0a6g/';

echo "=== ПРЯМАЯ ПРОВЕРКА КАЛЕНДАРЯ ===\n\n";

// Получаем события календаря за последние дни
echo "1. Получаем календарные события (calendar.event.get):\n";

// Пробуем получить все события
$url = $baseUrl . "calendar.event.get?from=" . date('Y-m-d', strtotime('-7 days')) . "&to=" . date('Y-m-d');
echo "URL: {$url}\n";
$response = @file_get_contents($url);

if ($response) {
    $events = json_decode($response, true);
    echo "Ответ: " . substr($response, 0, 500) . "\n\n";
    
    if (isset($events['result'])) {
        foreach ($events['result'] as $event) {
            if (stripos($event['NAME'] ?? '', 'Каримова') !== false || 
                stripos($event['DESCRIPTION'] ?? '', 'Каримова') !== false) {
                echo "НАЙДЕНО СОБЫТИЕ ПРО КАРИМОВУ:\n";
                print_r($event);
            }
        }
    }
} else {
    echo "Ошибка запроса\n";
}

// Альтернативный способ - через поиск активностей по кастомному полю
echo "\n2. Ищем через список активностей:\n";
$url = $baseUrl . "crm.activity.list";
$response = @file_get_contents($url);
if ($response) {
    $data = json_decode($response, true);
    echo "Получено активностей: " . (isset($data['result']) ? count($data['result']) : 0) . "\n";
}

echo "\n=== ВНИМАНИЕ ===\n";
echo "На скриншоте написано: 'Результат собеседования зафиксируйте в задаче'\n";
echo "Это значит что кнопка ВЫПОЛНЕНО НЕ заполняет поля автоматически!\n";
echo "Нужно ВРУЧНУЮ заполнить поле 'Результат собеседования' в сделке.\n\n";
echo "РЕШЕНИЕ: Проверять заполнение поля UF_CRM_1744097031 (Результат собеседования)\n";
echo "Если поле НЕ пустое = собеседование прошло, ставим галочку в отчете\n";

