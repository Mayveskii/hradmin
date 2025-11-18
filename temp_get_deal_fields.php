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
            $valueStr = is_array($value) ? json_encode($value, JSON_UNESCAPING_UNICODE) : $value;
            echo "{$field} = {$valueStr}\n";
        }
    }
    
    echo "\n═══════════════════════════════════════════════════════════════\n";
    echo "ПОЛЯ СО СЛОВОМ 'интервью' или 'interview':\n";
    echo "═══════════════════════════════════════════════════════════════\n\n";
    
    // Теперь получим описания полей
    $fieldsResponse = \Illuminate\Support\Facades\Http::get("{$bitrixUrl}/crm.deal.fields");
    
    if ($fieldsResponse->successful()) {
        $fields = $fieldsResponse->json()['result'] ?? [];
        
        foreach ($fields as $fieldCode => $fieldInfo) {
            $title = $fieldInfo['title'] ?? '';
            $listLabel = $fieldInfo['listLabel'] ?? '';
            $formLabel = $fieldInfo['formLabel'] ?? '';
            
            $allLabels = strtolower($title . ' ' . $listLabel . ' ' . $formLabel);
            
            if (strpos($allLabels, 'интервью') !== false || strpos($allLabels, 'interview') !== false) {
                echo "Код: {$fieldCode}\n";
                echo "  Название: {$title}\n";
                echo "  Тип: {$fieldInfo['type']}\n";
                if (isset($deal[$fieldCode])) {
                    $val = is_array($deal[$fieldCode]) ? json_encode($deal[$fieldCode], JSON_UNESCAPING_UNICODE) : $deal[$fieldCode];
                    echo "  Значение: {$val}\n";
                }
                echo "\n";
            }
        }
    }
    
} else {
    echo "Ошибка: " . $response->body() . "\n";
}

