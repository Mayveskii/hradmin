<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== КАКУЮ ДАТУ ОТЧЕТА СМОТРИТЕ? ===\n\n";
echo "5 ноября или 6 ноября?\n\n";

// Проверяем за 5 ноября
$deals5 = DealStageSnapshot::whereDate('changed_at', '2025-11-05')
    ->distinct('deal_id')
    ->count();

echo "За 5 ноября изменений стадий: {$deals5}\n";

// Проверяем за 6 ноября
$deals6 = DealStageSnapshot::whereDate('changed_at', '2025-11-06')
    ->distinct('deal_id')
    ->count();

echo "За 6 ноября изменений стадий: {$deals6}\n\n";

echo "Каримова последний раз меняла стадию: 31 октября 13:17 (C1:3)\n";
echo "Результат в задаче поставлен: 6 ноября 08:29\n\n";

echo "✅ Нужно создать запись для Каримовой за дату фиксации результата\n";

