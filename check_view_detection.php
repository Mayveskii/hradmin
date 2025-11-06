<?php

require __DIR__.'/vendor/autoload.php';

$baseUrl = 'https://danila-master.bitrix24.ru/rest/6935/fwolas3pa4er0a6g/';

// Берем сделку Легошина для проверки
$dealId = 16035;

echo "=== ПРОВЕРКА СПОСОБОВ ОТСЛЕДИТЬ ПРОСМОТР ===\n\n";

// 1. Timeline события
echo "1. TIMELINE СОБЫТИЯ:\n";
$url = $baseUrl . "crm.timeline.list?FILTER[ASSOCIATED_ENTITY_TYPE_ID]=2&FILTER[ASSOCIATED_ENTITY_ID]={$dealId}&ORDER[CREATED]=DESC";
$response = @file_get_contents($url);
if ($response) {
    $data = json_decode($response, true);
    if (isset($data['result']) && count($data['result']) > 0) {
        echo "Найдено событий: " . count($data['result']) . "\n";
        foreach (array_slice($data['result'], 0, 5) as $event) {
            echo "  - Type: " . ($event['TYPE_ID'] ?? 'N/A') . ", Category: " . ($event['TYPE_CATEGORY_ID'] ?? 'N/A') . ", Created: " . ($event['CREATED'] ?? 'N/A') . "\n";
        }
    } else {
        echo "События не найдены или ошибка\n";
    }
} else {
    echo "Ошибка запроса timeline\n";
}

// 2. История изменений
echo "\n2. ИСТОРИЯ ИЗМЕНЕНИЙ (crm.deal.update):\n";
$url = $baseUrl . "crm.deal.get?ID={$dealId}";
$response = file_get_contents($url);
$deal = json_decode($response, true)['result'] ?? [];

if (isset($deal['DATE_MODIFY'])) {
    echo "Последнее изменение: {$deal['DATE_MODIFY']}\n";
    echo "Дата создания: {$deal['DATE_CREATE']}\n";
    echo "Если DATE_MODIFY > DATE_CREATE = кто-то открывал/менял\n";
}

// 3. Проверяем поле MOVED_TIME
if (isset($deal['MOVED_TIME'])) {
    echo "MOVED_TIME (последнее перемещение по стадиям): {$deal['MOVED_TIME']}\n";
}

// 4. Проверяем OPENED/CLOSEDATE
if (isset($deal['OPENED'])) {
    echo "OPENED (открыта ли): {$deal['OPENED']}\n";
}

// 5. Проверяем UF поля связанные с просмотром
echo "\n3. КАСТОМНЫЕ UF ПОЛЯ (может есть галочка просмотра):\n";
$url = $baseUrl . 'crm.deal.fields';
$response = file_get_contents($url);
$fields = json_decode($response, true);

foreach ($fields['result'] as $fieldId => $field) {
    $title = $field['title'] ?? '';
    $label = $field['formLabel'] ?? '';
    
    if (stripos($fieldId, 'view') !== false || 
        stripos($title, 'просмотр') !== false ||
        stripos($label, 'просмотр') !== false ||
        $fieldId === 'OPENED') {
        echo "  - {$fieldId}: {$label} (type: {$field['type']})\n";
    }
}

// 6. ПРАВИЛЬНОЕ РЕШЕНИЕ
echo "\n=== ВЫВОД ===\n";
echo "ЛУЧШИЙ СПОСОБ: Проверять DATE_MODIFY != DATE_CREATE\n";
echo "Если сделка была изменена хотя бы раз после создания = её точно открывали\n\n";

// Проверяем для Легошина
if ($deal['DATE_CREATE'] !== $deal['DATE_MODIFY']) {
    echo "✓ Легошин БЫЛ просмотрен (DATE_MODIFY отличается)\n";
} else {
    echo "✗ Легошин НЕ БЫЛ просмотрен (DATE_MODIFY = DATE_CREATE)\n";
}

echo "\n=== ПРОВЕРКА ПОЛЯ СОБЕСЕДОВАНИЯ ===\n";

// Смотрим реальные значения всех UF полей в сделке
echo "\nВСЕ UF_ поля сделки:\n";
foreach ($deal as $key => $value) {
    if (strpos($key, 'UF_CRM') === 0) {
        $val = is_array($value) ? json_encode($value) : $value;
        if (!empty($val)) {
            echo "{$key}: {$val}\n";
        }
    }
}

// Список всех UF полей из справочника
echo "\n\nВСЕ ДОСТУПНЫЕ UF ПОЛЯ (связанные с собеседованием):\n";
foreach ($fields['result'] as $fieldId => $field) {
    if (strpos($fieldId, 'UF_CRM') === 0) {
        $label = $field['formLabel'] ?? $field['title'] ?? '';
        if (stripos($label, 'собесед') !== false || stripos($label, 'interview') !== false) {
            echo "{$fieldId}: {$label} (type: {$field['type']})\n";
            if (isset($field['items'])) {
                echo "  Варианты: " . json_encode($field['items']) . "\n";
            }
        }
    }
}

