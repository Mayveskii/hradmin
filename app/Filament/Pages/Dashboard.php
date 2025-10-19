<?php

namespace App\Filament\Pages;

use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Support\Facades\Cache;
use App\Services\Bitrix24Client;
use App\Filament\Widgets\DealsByStageChart;
use App\Filament\Widgets\DealsTrendChart;

class Dashboard extends BaseDashboard
{
    protected static ?string $title = 'Dashboard';
    protected static ?string $navigationLabel = 'Dashboard';

    public function getWidgets(): array
    {
        return [
            \App\Filament\Widgets\SyncStatusWidget::class,
            \App\Filament\Widgets\HrKpiStatsWidget::class,
            \App\Filament\Widgets\HrFunnelChart::class,
            DealsByStageChart::class,
            DealsTrendChart::class,
        ];
    }
}


