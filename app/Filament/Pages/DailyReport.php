<?php

namespace App\Filament\Pages;

use App\Services\Bitrix24Client;
use App\Models\DealStageSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;

class DailyReport extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';
    protected static ?string $navigationLabel = 'Ежедневный отчёт';
    protected static ?string $title = 'Ежедневный отчёт';
    protected static string $view = 'filament.pages.daily';

    public ?string $reportDate = null;
    public ?string $responsibleId = null;
    public ?string $categoryId = null;
    public bool $showModal = false;
    public array $modalDeals = [];
    public ?string $modalStage = null;

    public function mount(): void
    {
        $this->reportDate = now()->toDateString();
    }

    public function getRows(): array
    {
        $date = $this->reportDate ?? now()->toDateString();
        $cacheKey = "daily_report:{$date}:{$this->categoryId}:{$this->responsibleId}";
        
        return Cache::remember($cacheKey, now()->addMinutes(2), function () use ($date) {
            $statusesCache = Cache::get('b24:statuses:v1', []);
            $hrFunnel = config('hr_funnel', []);
            
            return $this->fetchDaily($date, $statusesCache, $hrFunnel);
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

    protected function fetchDaily(string $date, array $statusesCache, array $hrFunnel): array
    {
        // Читаем из deal_stage_snapshots (локальная БД)
        $query = DealStageSnapshot::select('stage_id', DB::raw('COUNT(DISTINCT deal_id) as cnt'))
            ->whereDate('changed_at', $date)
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
                'report_date' => $date,
                'unified_stage' => $stageId,
                'stage_label' => $label,
                'category_id' => null,
                'cnt' => $row->cnt,
                'row_key' => $date . '|' . $stageId,
            ];
        }

        usort($rows, function ($a, $b) {
            return strcmp($a['stage_label'], $b['stage_label']);
        });

        return $rows;
    }

    public function openStage(string $stageId): array
    {
        $date = $this->reportDate ?? now()->toDateString();
        $hrFunnel = config('hr_funnel', []);
        $statusesCache = Cache::get('b24:statuses:v1', []);
        
        // Читаем deal_id из snapshots
        $dealIds = DealStageSnapshot::whereDate('changed_at', $date)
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


