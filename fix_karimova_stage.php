<?php

require __DIR__.'/vendor/autoload.php';

$app = require_once __DIR__.'/bootstrap/app.php';
$app->make('Illuminate\Contracts\Console\Kernel')->bootstrap();

use App\Models\DealStageSnapshot;

echo "=== ИСПРАВЛЕНИЕ ЗАПИСИ КАРИМОВОЙ ===\n\n";

$record = DealStageSnapshot::find(49294);

if ($record) {
    echo "Найдена запись ID: {$record->id}\n";
    echo "Deal ID: {$record->deal_id}\n";
    echo "Дата: {$record->changed_at}\n";
    echo "Стадия (было): {$record->stage_id}\n\n";
    
    $record->stage_id = null;
    $record->save();
    
    echo "✅ stage_id установлен в NULL\n";
    echo "Теперь не будет галочки 'Собеседование запланировано'\n";
} else {
    echo "Запись не найдена\n";
}

echo "\n✅ Исправление завершено\n";

