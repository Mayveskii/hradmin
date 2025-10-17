<?php

namespace App\Filament\Widgets;

use App\Services\Bitrix24Client;
use Filament\Widgets\ChartWidget;
use Illuminate\Support\Facades\Cache;

class DealsTrendChart extends ChartWidget
{
    protected static ?string $heading = 'Динамика сделок (7 дней)';
    protected static ?int $contentHeight = 300;

    protected function getData(): array
    {
        $data = Cache::remember('dash:trend:7d', now()->addMinutes(5), function () {
            $client = new Bitrix24Client();
            $labels = [];
            $values = [];
            for ($i = 6; $i >= 0; $i--) {
                $date = now()->subDays($i)->toDateString();
                $labels[] = $date;
                $filter = [
                    '>=DATE_CREATE' => $date . ' 00:00:00',
                    '<=DATE_CREATE' => $date . ' 23:59:59',
                ];
                $cnt = 0;
                foreach ($client->listAllDeals($filter) as $page) {
                    if (isset($page['error'])) break;
                    $result = $page['result'] ?? [];
                    if (is_array($result) && isset($result['items'])) $result = $result['items'];
                    $cnt += count($result);
                }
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


