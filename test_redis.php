<?php
require __DIR__ . '/vendor/autoload.php';
$app = require_once __DIR__ . '/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

echo "Testing Redis connection...\n";
Cache::put('test_key', 'test_value_' . time(), 60);
$value = Cache::get('test_key');
echo "Stored and retrieved: " . $value . "\n";
echo "Redis test: " . ($value ? 'SUCCESS' : 'FAILED') . "\n";

