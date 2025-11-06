<?php

require __DIR__.'/vendor/autoload.php';

$baseUrl = 'https://danila-master.bitrix24.ru/rest/6935/fwolas3pa4er0a6g/';

echo "=== ФИНАЛЬНАЯ ПРОВЕРКА ВСЕХ СПОСОБОВ ===\n\n";

$dealId = 13873; // Каримова

// 1. Проверяем задачи связанные со сделкой
echo "1. ЗАДАЧИ (tasks.task.list):\n";
$url = $baseUrl . "tasks.task.list?filter[UF_CRM_TASK][]=D_{$dealId}";
echo "URL: {$url}\n";
$response = @file_get_contents($url);
if ($response) {
    $tasks = json_decode($response, true);
    if (isset($tasks['result']['tasks']) && count($tasks['result']['tasks']) > 0) {
        echo "Найдено задач: " . count($tasks['result']['tasks']) . "\n";
        foreach ($tasks['result']['tasks'] as $task) {
            echo "  - ID: {$task['id']}, Title: {$task['title']}, Status: {$task['status']}\n";
        }
    } else {
        echo "Задачи не найдены\n";
    }
} else {
    echo "Ошибка запроса задач\n";
}

// 2. Проверяем все поля сделки еще раз, ищем что-то связанное с событием/собеседованием
echo "\n2. ВСЕ ПОЛЯ СДЕЛКИ КАРИМОВОЙ:\n";
$url = $baseUrl . "crm.deal.get?ID={$dealId}";
$response = file_get_contents($url);
$deal = json_decode($response, true)['result'];

echo "Дата создания: {$deal['DATE_CREATE']}\n";
echo "Дата изменения: {$deal['DATE_MODIFY']}\n";

// Ищем поле с датой собеседования
if (isset($deal['UF_CRM_1732008777099']) && !empty($deal['UF_CRM_1732008777099'])) {
    echo "\n✓ НАЙДЕНО: Дата собеседования = {$deal['UF_CRM_1732008777099']}\n";
}

// Ищем поле результат собеседования
if (isset($deal['UF_CRM_1744097031']) && !empty($deal['UF_CRM_1744097031'])) {
    echo "✓ НАЙДЕНО: Результат собеседования = {$deal['UF_CRM_1744097031']}\n";
}

// Ищем поле следующее действие
if (isset($deal['UF_CRM_1744097409594']) && !empty($deal['UF_CRM_1744097409594'])) {
    echo "✓ НАЙДЕНО: Следующее действие = {$deal['UF_CRM_1744097409594']}\n";
}

echo "\n=== ИТОГОВОЕ РЕШЕНИЕ ===\n\n";

echo "ДЛЯ ПРОСМОТРА:\n";
echo "✓ Синхронизировать поле DATE_MODIFY\n";
echo "✓ Если DATE_MODIFY > DATE_CREATE = сделка просмотрена\n\n";

echo "ДЛЯ СОБЕСЕДОВАНИЯ С ЗАКАЗЧИКОМ:\n";
echo "Вариант 1: Проверять заполнение UF_CRM_1732008777099 (дата собеседования)\n";
echo "Вариант 2: Проверять заполнение UF_CRM_1744097031 (результат собеседования)\n";
echo "Вариант 3: Проверять UF_CRM_1744097409594 (следующее действие после собеседования)\n\n";

echo "ВОПРОС: Какое из этих 3х полей заполняется когда нажимается кнопка ВЫПОЛНЕНО?\n";
echo "Проверьте в B24 какое поле меняется после нажатия ВЫПОЛНЕНО на событии календаря\n";

