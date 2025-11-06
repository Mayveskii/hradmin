<?php

require __DIR__.'/vendor/autoload.php';

$baseUrl = 'https://danila-master.bitrix24.ru/rest/6935/fwolas3pa4er0a6g/';

echo "=== ПРОВЕРКА КАЛЕНДАРНЫХ СОБЫТИЙ ===\n\n";

// Ищем сделку Каримовой
echo "1. Ищем сделку Каримовой Алины...\n";
$url = $baseUrl . 'crm.deal.list?filter[%TITLE]=Каримова';
$response = file_get_contents($url);
$deals = json_decode($response, true);

if (!isset($deals['result'][0])) {
    die("Сделка не найдена\n");
}

$dealId = $deals['result'][0]['ID'];
echo "Найдена сделка ID: {$dealId}\n\n";

// Получаем активности по сделке (включая календарные события)
echo "2. Получаем активности/события по сделке...\n";
$url = $baseUrl . "crm.activity.list?filter[OWNER_TYPE_ID]=2&filter[OWNER_ID]={$dealId}";
echo "URL: {$url}\n";
$response = file_get_contents($url);
$activities = json_decode($response, true);

// Если не получилось, пробуем через deal.get с полями активностей
if (!isset($activities['result']) || empty($activities['result'])) {
    echo "Пробуем через crm.deal.get...\n";
    $url = $baseUrl . "crm.deal.get?ID={$dealId}";
    $response = file_get_contents($url);
    $dealData = json_decode($response, true);
    
    echo "Данные сделки получены, проверяем UF поля...\n";
    foreach ($dealData['result'] as $key => $val) {
        if (strpos($key, 'UF_CRM') === 0 && !empty($val)) {
            echo "  {$key}: " . (is_array($val) ? json_encode($val) : $val) . "\n";
        }
    }
}

echo "\n";


if (isset($activities['result']) && count($activities['result']) > 0) {
    echo "Найдено активностей: " . count($activities['result']) . "\n\n";
    
    foreach ($activities['result'] as $activity) {
        echo "Активность ID: {$activity['ID']}\n";
        echo "  Тип: {$activity['TYPE_ID']} (1=звонок, 2=встреча, 3=todo)\n";
        echo "  Тема: {$activity['SUBJECT']}\n";
        echo "  Описание: " . mb_substr($activity['DESCRIPTION'] ?? '', 0, 100) . "\n";
        echo "  Завершено: {$activity['COMPLETED']} (Y/N)\n";
        echo "  Дата начала: {$activity['START_TIME']}\n";
        echo "  Дата завершения: {$activity['END_TIME']}\n";
        
        // Проверяем связь с календарем
        if (isset($activity['CALENDAR_EVENT_ID'])) {
            echo "  CALENDAR_EVENT_ID: {$activity['CALENDAR_EVENT_ID']}\n";
        }
        
        echo "\n";
    }
    
    echo "\n=== ВЫВОД ===\n";
    echo "✓ Календарные события доступны через crm.activity.list\n";
    echo "✓ Поле COMPLETED показывает статус (Y = выполнено)\n";
    echo "✓ TYPE_ID=2 = встреча/собеседование\n\n";
    
    // Ищем завершенное собеседование
    $completedInterview = false;
    foreach ($activities['result'] as $activity) {
        if ($activity['TYPE_ID'] == 2 && $activity['COMPLETED'] === 'Y') {
            echo "✓ НАЙДЕНО ЗАВЕРШЕННОЕ СОБЕСЕДОВАНИЕ: {$activity['SUBJECT']}\n";
            $completedInterview = true;
            break;
        }
    }
    
    if (!$completedInterview) {
        echo "✗ Завершенных собеседований не найдено\n";
        echo "Проверьте: возможно событие еще не отмечено как ВЫПОЛНЕНО\n";
    }
    
} else {
    echo "Активности не найдены\n";
    echo "Ошибка: " . ($activities['error_description'] ?? 'Unknown') . "\n";
}

echo "\n=== РЕШЕНИЕ ===\n";
echo "Нужно синхронизировать:\n";
echo "1. Получать crm.activity.list для каждой сделки\n";
echo "2. Искать активности с TYPE_ID=2 (встречи/собеседования)\n";
echo "3. Проверять COMPLETED='Y'\n";
echo "4. Если есть хотя бы одно завершенное = галочка 'Собеседование с заказчиком'\n";

