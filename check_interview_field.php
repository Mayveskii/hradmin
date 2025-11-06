<?php

require __DIR__.'/vendor/autoload.php';

$baseUrl = 'https://danila-master.bitrix24.ru/rest/6935/fwolas3pa4er0a6g/';

// Получаем поля сделки
$url = $baseUrl . 'crm.deal.fields';
$response = file_get_contents($url);
$fields = json_decode($response, true);

echo "=== ВСЕ ПОЛЯ СДЕЛКИ (ищем поле для галочки собеседования) ===\n\n";

foreach ($fields['result'] as $fieldId => $field) {
    if (stripos($fieldId, 'interview') !== false || 
        stripos($fieldId, 'собесед') !== false ||
        stripos($field['formLabel'] ?? '', 'собесед') !== false ||
        stripos($field['title'] ?? '', 'собесед') !== false) {
        echo "ID: {$fieldId}\n";
        echo "Title: " . ($field['title'] ?? 'N/A') . "\n";
        echo "Type: " . ($field['type'] ?? 'N/A') . "\n";
        echo "FormLabel: " . ($field['formLabel'] ?? 'N/A') . "\n";
        echo "---\n";
    }
}

// Проверяем сделку Каримовой
echo "\n=== ДАННЫЕ СДЕЛКИ КАРИМОВОЙ АЛИНЫ ===\n";
$url = $baseUrl . 'crm.deal.list?filter[TITLE]=Каримова Алина';
$response = file_get_contents($url);
$deals = json_decode($response, true);

if (isset($deals['result'][0])) {
    $deal = $deals['result'][0];
    echo "Deal ID: {$deal['ID']}\n";
    echo "Stage: {$deal['STAGE_ID']}\n";
    
    echo "\nВСЕ UF_ поля:\n";
    foreach ($deal as $key => $value) {
        if (strpos($key, 'UF_') === 0) {
            echo "{$key}: " . json_encode($value) . "\n";
        }
    }
}

