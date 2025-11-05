<?php

namespace App\Filament\Widgets;

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DealsTrendChart extends ChartWidget
{
    protected static ?string $heading = 'Динамика сделок (месяц)';
    protected static ?int $contentHeight = 300;

    protected function getData(): array
    {
        $data = Cache::remember('dash:trend:30d', now()->addMinutes(5), function () {
            $labels = [];
            $currentMonthData = [];
            $lastMonthData = [];
            
            // Текущий месяц (последние 30 дней)
            for ($i = 29; $i >= 0; $i--) {
                $date = now()->subDays($i);
                $labels[] = $date->format('d.m');
                
                // Сделки за текущий день
                $currentCount = DealStageSnapshot::whereDate('changed_at', $date->toDateString())
                    ->distinct('deal_id')
                    ->count('deal_id');
                $currentMonthData[] = $currentCount;
                
                // Сделки за тот же день прошлого месяца (для сравнения)
                $lastMonthDate = $date->copy()->subMonth();
                $lastMonthCount = DealStageSnapshot::whereDate('changed_at', $lastMonthDate->toDateString())
                    ->distinct('deal_id')
                    ->count('deal_id');
                $lastMonthData[] = $lastMonthCount;
            }
            
            return compact('labels', 'currentMonthData', 'lastMonthData');
        });

        return [
            'labels' => $data['labels'],
            'datasets' => [
                [
                    'label' => 'Текущий месяц',
                    'data' => $data['currentMonthData'],
                    'borderColor' => '#10b981',
                    'backgroundColor' => 'rgba(16, 185, 129, 0.2)',
                    'fill' => true,
                    'tension' => 0.35,
                ],
                [
                    'label' => 'Прошлый месяц',
                    'data' => $data['lastMonthData'],
                    'borderColor' => '#6b7280',
                    'backgroundColor' => 'rgba(107, 114, 128, 0.1)',
                    'fill' => false,
                    'tension' => 0.35,
                    'borderDash' => [5, 5],
                ],
            ],
        ];
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getOptions(): array
    {
        return [
            'maintainAspectRatio' => false,
            'scales' => [
                'x' => [
                    'ticks' => [
                        'color' => '#9ca3af',
                    ],
                    'grid' => [
                        'color' => 'rgba(255, 255, 255, 0.1)',
                    ],
                ],
                'y' => [
                    'ticks' => [
                        'color' => '#9ca3af',
                    ],
                    'grid' => [
                        'color' => 'rgba(255, 255, 255, 0.1)',
                    ],
                ],
            ],
            'plugins' => [
                'legend' => [
                    'labels' => [
                        'color' => '#9ca3af',
                    ],
                ],
            ],
        ];
    }
}


