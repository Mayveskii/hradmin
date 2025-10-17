<?php

namespace App\Filament\Widgets;

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class DealsTrendChart extends ChartWidget
{
    protected static ?string $heading = 'Динамика сделок (7 дней)';
    protected static ?int $contentHeight = 300;

    protected function getData(): array
    {
        $data = Cache::remember('dash:trend:7d', now()->addMinutes(5), function () {
            $labels = [];
            $values = [];
            for ($i = 6; $i >= 0; $i--) {
                $date = now()->subDays($i);
                $labels[] = $date->format('m-d');
                
                $cnt = DealStageSnapshot::whereDate('changed_at', $date->toDateString())
                    ->distinct('deal_id')
                    ->count('deal_id');
                
                $values[] = $cnt;
            }
            return compact('labels','values');
        });

        return [
            'labels' => $data['labels'],
            'datasets' => [[
                'label' => 'Создано сделок',
                'data' => $data['values'],
                'borderColor' => '#10b981',
                'backgroundColor' => 'rgba(16, 185, 129, 0.2)',
                'fill' => true,
                'tension' => 0.35,
            ]],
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


