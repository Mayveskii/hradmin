<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Services\Bitrix24Client;

echo "=== ПРОВЕРКА ПОЛЕЙ СДЕЛКИ НА НАЛИЧИЕ ЗАДАЧ ===\n\n";

$client = new Bitrix24Client();

// Тестовая сделка
$testDealId = 305199; // Каримова Алина

echo "Получаем все поля сделки {$testDealId}...\n\n";

try {
    $response = $client->get('crm.deal.get', ['id' => $testDealId]);
    
    echo "RAW RESPONSE:\n";
    print_r($response);
    echo "\n\nВСЕ ПОЛЯ СДЕЛКИ:\n";
    
    // Ищем поля связанные с задачами
    $taskRelatedFields = [];
    foreach ($response as $key => $value) {
        $keyLower = strtolower($key);
        if (
            strpos($keyLower, 'task') !== false || 
            strpos($keyLower, 'zadach') !== false ||
            strpos($keyLower, 'activity') !== false ||
            strpos($keyLower, 'uf_crm_1732008777099') !== false || // Дата и время собеседования
            strpos($keyLower, 'uf_crm_1744097031') !== false || // Результат собеседования
            strpos($keyLower, 'uf_crm_1744097409594') !== false // Следующее действие
        ) {
            $taskRelatedFields[$key] = $value;
        }
    }
    
    if (!empty($taskRelatedFields)) {
        echo "\nПоля связанные с задачами/активностями:\n";
        print_r($taskRelatedFields);
    } else {
        echo "\nНЕТ полей явно связанных с задачами\n";
    }
    
    // Показываем все UF поля
    echo "\n\nВСЕ UF_ поля:\n";
    foreach ($response as $key => $value) {
        if (strpos($key, 'UF_') === 0 && $value) {
            echo "  {$key} = ";
            if (is_array($value)) {
                echo json_encode($value, JSON_UNESCAPED_UNICODE);
            } else {
                echo $value;
            }
            echo "\n";
        }
    }
    
} catch (\Exception $e) {
    echo "Ошибка: " . $e->getMessage() . "\n";
}

echo "\n✅ Проверка завершена\n";

