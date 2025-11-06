<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ПРОВЕРКА ПОЛЕЙ DATE_CREATE/DATE_MODIFY ===\n\n";

// Общая статистика
$total = DealStageSnapshot::whereDate('changed_at', '>=', '2025-11-05')->count();
$withCreate = DealStageSnapshot::whereDate('changed_at', '>=', '2025-11-05')
    ->whereNotNull('date_create')->count();
$withModify = DealStageSnapshot::whereDate('changed_at', '>=', '2025-11-05')
    ->whereNotNull('date_modify')->count();

echo "За 5 ноября и позже:\n";
echo "Всего записей: {$total}\n";
echo "С date_create: {$withCreate}\n";
echo "С date_modify: {$withModify}\n\n";

// Пример записи
$sample = DealStageSnapshot::whereDate('changed_at', '2025-11-05')
    ->whereNotNull('date_create')
    ->whereNotNull('date_modify')
    ->first();

if ($sample) {
    echo "Пример записи с заполненными датами:\n";
    echo "Deal ID: {$sample->deal_id}\n";
    echo "Title: {$sample->deal_title}\n";
    echo "Date Create: {$sample->date_create}\n";
    echo "Date Modify: {$sample->date_modify}\n";
    echo "Просмотрен: " . ($sample->date_modify > $sample->date_create ? "ДА" : "НЕТ") . "\n";
} else {
    echo "НЕТ записей с заполненными date_create и date_modify!\n";
    echo "Синхронизация еще не завершилась или не заполняет эти поля.\n";
}

