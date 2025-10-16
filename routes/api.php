<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\WebhookController;

Route::post('/webhooks/bitrix24', [WebhookController::class, 'handle'])
    ->name('webhooks.bitrix24.handle');


