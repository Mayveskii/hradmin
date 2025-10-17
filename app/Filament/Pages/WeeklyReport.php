<?php

namespace App\Filament\Pages;

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;

class WeeklyReport extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';
    protected static ?string $navigationLabel = 'Еженедельный отчёт';
    protected static ?string $title = 'Еженедельный отчёт';
    protected static string $view = 'filament.pages.weekly';

    public ?string $weekStart = null;
    public ?string $responsibleId = null;
    public ?string $categoryId = null;
    public bool $showModal = false;
    public array $modalDeals = [];
    public ?string $modalStage = null;

    public function mount(): void
    {
        $this->weekStart = now()->startOfWeek()->toDateString();
    }

    public function getRows(): array
    {
        $weekStart = $this->weekStart ?? now()->startOfWeek()->toDateString();
        $cacheKey = "weekly_report:{$weekStart}:{$this->categoryId}:{$this->responsibleId}";
        
        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($weekStart) {
            $statusesCache = Cache::get('b24:statuses:v1', []);
            $hrFunnel = config('hr_funnel', []);
            
            return $this->fetchWeekly($weekStart, $statusesCache, $hrFunnel);
        });
    }

    public function categoryOptions(): array
    {
        return [
            '' => 'Все',
            '0' => 'Общая',
            '1' => 'Категория 1',
            '3' => 'Категория 3',
            '5' => 'Категория 5',
            '7' => 'Категория 7',
        ];
    }

    protected function fetchWeekly(string $weekStart, array $statusesCache, array $hrFunnel): array
    {
        $start = \Illuminate\Support\Carbon::parse($weekStart)->startOfWeek();
        $end = (clone $start)->endOfWeek();

        // Читаем из deal_stage_snapshots (локальная БД)
        $query = DealStageSnapshot::select('stage_id', DB::raw('COUNT(DISTINCT deal_id) as cnt'))
            ->whereBetween('changed_at', [$start, $end])
            ->groupBy('stage_id');

        $results = $query->get();

        if ($results->isEmpty()) {
            return [];
        }

        $rows = [];
        foreach ($results as $row) {
            $stageId = $row->stage_id;
            $label = $hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId);
            
            $rows[] = [
                'week_start' => $start->toDateString(),
                'unified_stage' => $stageId,
                'stage_label' => $label,
                'category_id' => null,
                'cnt' => $row->cnt,
                'row_key' => $start->toDateString() . '|' . $stageId,
            ];
        }

        usort($rows, function ($a, $b) {
            return strcmp($a['stage_label'], $b['stage_label']);
        });

        return $rows;
    }

    public function openStage(string $stageId): array
    {
        $start = \Illuminate\Support\Carbon::parse($this->weekStart ?? now())->startOfWeek();
        $end = (clone $start)->endOfWeek();
        $hrFunnel = config('hr_funnel', []);
        $statusesCache = Cache::get('b24:statuses:v1', []);
        
        // Читаем deal_id из snapshots
        $dealIds = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
            ->where('stage_id', $stageId)
            ->limit(200)
            ->pluck('deal_id')
            ->toArray();

        if (empty($dealIds)) {
            return [
                'deals' => [],
                'stage' => $hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId),
            ];
        }

        // Получаем детали из Bitrix
        $client = new Bitrix24Client();
        $deals = [];
        
        foreach (array_chunk($dealIds, 50) as $chunk) {
            $filter = ['ID' => $chunk];
            foreach ($client->listAllDeals($filter) as $page) {
                if (isset($page['error'])) break;
                $result = $page['result'] ?? [];
                if (is_array($result) && isset($result['items'])) {
                    $result = $result['items'];
                }
                foreach ($result as $deal) {
                    $deals[] = [
                        'id' => (string) ($deal['ID'] ?? ''),
                        'title' => (string) ($deal['TITLE'] ?? ''),
                        'assigned' => (string) ($deal['ASSIGNED_BY_ID'] ?? ''),
                        'created' => (string) ($deal['DATE_CREATE'] ?? ''),
                    ];
                }
            }
        }
        
        return [
            'deals' => $deals,
            'stage' => $hrFunnel[$stageId] ?? ($statusesCache[$stageId] ?? $stageId),
        ];
    }
}


