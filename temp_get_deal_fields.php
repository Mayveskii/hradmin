<?php
// Временный скрипт для получения всех полей сделки

require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

$bitrixUrl = rtrim(env('B24_BASE_URL'), '/');
$dealId = 17379;

echo "Получаем все поля сделки #{$dealId}...\n\n";

$response = \Illuminate\Support\Facades\Http::get("{$bitrixUrl}/crm.deal.get", [
    'id' => $dealId,
]);

if ($response->successful()) {
    $deal = $response->json()['result'] ?? [];
    
    echo "═══════════════════════════════════════════════════════════════\n";
    echo "ВСЕ UF_CRM_* ПОЛЯ:\n";
    echo "═══════════════════════════════════════════════════════════════\n\n";
    
    foreach ($deal as $field => $value) {
        if (strpos($field, 'UF_CRM_') === 0) {
            $valueStr = is_array($value) ? json_encode($value, 256) : $value; // 256 = JSON_UNESCAPING_UNICODE
            echo "{$field} = {$valueStr}\n";
        }
    }
    
    echo "\n═══════════════════════════════════════════════════════════════\n";
    echo "АНАЛИЗ ПОЛЕЙ ИНТЕРВЬЮ И СОБЕСЕДОВАНИЙ:\n";
    echo "═══════════════════════════════════════════════════════════════\n\n";
    
    // Получаем ВСЕ пользовательские поля сделки с их настоящими названиями
    $fieldsResponse = \Illuminate\Support\Facades\Http::get("{$bitrixUrl}/crm.deal.userfield.list");
    
    if ($fieldsResponse->successful()) {
        $fields = $fieldsResponse->json()['result'] ?? [];
        
        echo "🔍 ПОИСК ПОЛЕЙ С КЛЮЧЕВЫМИ СЛОВАМИ:\n\n";
        
        // Ищем поля по ключевым словам
        $keywords = [
            'интервью' => '🎤 ИНТЕРВЬЮ',
            'собеседование' => '💼 СОБЕСЕДОВАНИЕ', 
            'interview' => '🎤 INTERVIEW',
            'дата' => '📅 ДАТА',
            'время' => '⏰ ВРЕМЯ',
        ];
        
        $foundFields = [];
        
        foreach ($fields as $field) {
            $fieldName = $field['FIELD_NAME'] ?? '';
            $editFormLabel = $field['EDIT_FORM_LABEL']['ru'] ?? '';
            $listColumnLabel = $field['LIST_COLUMN_LABEL']['ru'] ?? '';
            $listFilterLabel = $field['LIST_FILTER_LABEL']['ru'] ?? '';
            
            $allLabels = mb_strtolower($editFormLabel . ' ' . $listColumnLabel . ' ' . $listFilterLabel);
            
            foreach ($keywords as $keyword => $emoji) {
                if (mb_stripos($allLabels, $keyword) !== false) {
                    if (!isset($foundFields[$fieldName])) {
                        $foundFields[$fieldName] = [
                            'code' => $fieldName,
                            'label' => $editFormLabel ?: $listColumnLabel ?: $listFilterLabel,
                            'type' => $field['USER_TYPE_ID'] ?? 'unknown',
                            'value' => $deal[$fieldName] ?? null,
                            'keywords' => [],
                        ];
                    }
                    $foundFields[$fieldName]['keywords'][] = $emoji;
                }
            }
        }
        
        // Сортируем по коду для удобства
        ksort($foundFields);
        
        echo "═══════════════════════════════════════════════════════════════\n";
        echo "НАЙДЕННЫЕ ПОЛЯ (отсортированы по коду):\n";
        echo "═══════════════════════════════════════════════════════════════\n\n";
        
        foreach ($foundFields as $fieldInfo) {
            $keywords = implode(' ', array_unique($fieldInfo['keywords']));
            $value = $fieldInfo['value'];
            
            if ($value === null || $value === '' || $value === []) {
                $valueStr = '❌ НЕ ЗАПОЛНЕНО';
            } else {
                $valueStr = is_array($value) ? json_encode($value, 256) : $value;
                $valueStr = "✅ {$valueStr}";
            }
            
            echo "┌─────────────────────────────────────────────────────────────┐\n";
            echo "│ КОД:       {$fieldInfo['code']}\n";
            echo "│ НАЗВАНИЕ:  {$fieldInfo['label']}\n";
            echo "│ ТИП:       {$fieldInfo['type']}\n";
            echo "│ КЛЮЧЕВЫЕ:  {$keywords}\n";
            echo "│ ЗНАЧЕНИЕ:  {$valueStr}\n";
            echo "└─────────────────────────────────────────────────────────────┘\n\n";
        }
        
        echo "═══════════════════════════════════════════════════════════════\n";
        echo "🎯 ВАЖНЫЕ ПОЛЯ ДЛЯ ОТЧЕТА:\n";
        echo "═══════════════════════════════════════════════════════════════\n\n";
        
        // Теперь покажем конкретные найденные поля
        $importantFields = [
            'UF_CRM_1731322785' => 'Дата и время интервью (ТИ с HR)',
            'UF_CRM_1760529061059' => 'Интервью проведено (галочка)',
            'UF_CRM_1731319555151' => 'Возможно дата собеседования с заказчиком?',
            'UF_CRM_1731319577053' => 'Возможно время собеседования с заказчиком?',
        ];
        
        foreach ($importantFields as $code => $description) {
            $value = $deal[$code] ?? null;
            if ($value === null || $value === '' || $value === []) {
                $valueStr = '❌ НЕ ЗАПОЛНЕНО';
            } else {
                $valueStr = is_array($value) ? json_encode($value, 256) : $value;
                $valueStr = "✅ {$valueStr}";
            }
            
            $label = '';
            foreach ($fields as $field) {
                if ($field['FIELD_NAME'] === $code) {
                    $label = $field['EDIT_FORM_LABEL']['ru'] ?? $field['LIST_COLUMN_LABEL']['ru'] ?? '';
                    break;
                }
            }
            
            echo "• {$code}\n";
            echo "  Описание: {$description}\n";
            echo "  Название в Bitrix: {$label}\n";
            echo "  Значение: {$valueStr}\n\n";
        }
    }
    
} else {
    echo "Ошибка: " . $response->body() . "\n";
}

