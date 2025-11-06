<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;
use App\Services\Bitrix24Client;

echo "=== ТЕСТ ОТСЛЕЖИВАНИЯ ЗАДАЧ ===\n\n";

// Берем недавнюю сделку из базы
$recentDeal = DealStageSnapshot::whereNotNull('deal_id')
    ->whereDate('changed_at', '>=', '2025-11-01')
    ->orderBy('changed_at', 'desc')
    ->first();

if (!$recentDeal) {
    echo "Не найдено недавних сделок\n";
    exit(1);
}

echo "Тестируем на сделке ID: {$recentDeal->deal_id}\n";
echo "Название: {$recentDeal->deal_title}\n\n";

$client = new Bitrix24Client();

// Проверяем доступ к сделке
echo "1. Проверяем crm.deal.list:\n";
try {
    $deals = $client->get('crm.deal.list', [
        'filter' => ['ID' => $recentDeal->deal_id],
        'select' => ['ID', 'TITLE', 'UF_CRM_1744097031', 'UF_CRM_1744097409594']
    ]);
    
    if (!empty($deals)) {
        $deal = $deals[0];
        echo "  Сделка найдена: {$deal['TITLE']}\n";
        echo "  UF_CRM_1744097031 (Результат собеседования): " . ($deal['UF_CRM_1744097031'] ?? 'пусто') . "\n";
        echo "  UF_CRM_1744097409594 (Следующее действие): " . ($deal['UF_CRM_1744097409594'] ?? 'пусто') . "\n\n";
    } else {
        echo "  Сделка не найдена\n\n";
    }
} catch (\Exception $e) {
    echo "  Ошибка: " . $e->getMessage() . "\n\n";
}

echo "\n=== ВЫВОД ===\n";
echo "API задач B24 недоступен через webhook.\n";
echo "РЕШЕНИЕ: использовать поле UF_CRM_1744097031 (Результат собеседования).\n";
echo "Когда HR заполняет это поле в сделке после задачи - ставим галку в отчете.\n";

echo "\n✅ Тест завершен\n";

