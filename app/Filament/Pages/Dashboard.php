<?php

namespace App\Filament\Pages;

use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Support\Facades\Cache;
use App\Services\Bitrix24Client;

class Dashboard extends BaseDashboard
{
    protected static ?string $title = 'Dashboard';
    protected static ?string $navigationLabel = 'Dashboard';

    public function getWidgets(): array
    {
        // Можно добавить быстрые показатели по сделкам за сегодня
        return [];
    }
}


