<?php

require __DIR__.'/vendor/autoload.php';

$baseUrl = 'https://danila-master.bitrix24.ru/rest/6935/fwolas3pa4er0a6g/';

echo "=== ПРОВЕРКА ПОЛЯ UF_CRM_1760529061059 ===\n\n";

// Получаем информацию о поле
$url = $baseUrl . 'crm.deal.fields';
$response = file_get_contents($url);
$fields = json_decode($response, true);

if (isset($fields['result']['UF_CRM_1760529061059'])) {
    echo "ПОЛЕ НАЙДЕНО:\n";
    print_r($fields['result']['UF_CRM_1760529061059']);
    echo "\n";
}

// Проверяем значение у Каримовой
$dealId = 13873;
$url = $baseUrl . "crm.deal.get?ID={$dealId}";
$response = file_get_contents($url);
$deal = json_decode($response, true)['result'];

echo "\nЗНАЧЕНИЕ У КАРИМОВОЙ:\n";
echo "UF_CRM_1760529061059 = " . ($deal['UF_CRM_1760529061059'] ?? 'НЕ ЗАПОЛНЕНО') . "\n";

echo "\nПОСЛЕ НАЖАТИЯ КНОПКИ ВЫПОЛНЕНО:\n";
echo "Проверьте в B24 - изменилось ли значение этого поля на '1'?\n";
echo "Если ДА - то решение готово, просто нужно пересинхронизировать\n";
echo "Если НЕТ - нужен другой способ\n";

