<?php

namespace App\Filament\Pages;

use App\Services\Bitrix24Client;
use Illuminate\Support\Facades\Cache;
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
        $client = new Bitrix24Client();
        $statuses = Cache::get('b24:statuses:v1', []);
        return $this->fetchWeekly($client, $statuses);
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

    protected function fetchWeekly(Bitrix24Client $client, array $statusMap): array
    {
        $start = \Illuminate\Support\Carbon::parse($this->weekStart ?? now())->startOfWeek();
        $end = (clone $start)->endOfWeek();
        $filter = [
            '>=DATE_CREATE' => $start->toDateString() . ' 00:00:00',
            '<=DATE_CREATE' => $end->toDateString() . ' 23:59:59',
        ];
        if ($this->categoryId !== null && $this->categoryId !== '') {
            $filter['CATEGORY_ID'] = (int) $this->categoryId;
        }
        if ($this->responsibleId !== null && $this->responsibleId !== '') {
            $filter['ASSIGNED_BY_ID'] = (int) $this->responsibleId;
        }

        $counts = [];
        foreach ($client->listAllDeals($filter) as $page) {
            if (isset($page['error'])) {
                break;
            }
            $result = $page['result'] ?? [];
            if (is_array($result) && isset($result['items'])) {
                $result = $result['items'];
            }
            foreach ($result as $deal) {
                $stage = (string) ($deal['STAGE_ID'] ?? '');
                if ($stage === '') continue;
                $counts[$stage] = ($counts[$stage] ?? 0) + 1;
            }
        }

        $rows = [];
        foreach ($counts as $stage => $cnt) {
            $rows[] = [
                'week_start' => $start->toDateString(),
                'unified_stage' => $stage,
                'stage_label' => (string) ($statusMap[$stage] ?? $stage),
                'category_id' => $this->categoryId,
                'cnt' => $cnt,
                'row_key' => $start->toDateString() . '|' . $stage,
            ];
        }
        usort($rows, function ($a, $b) {
            return strcmp($a['stage_label'], $b['stage_label']);
        });
        return $rows;
    }

    public function openStage(string $stageId): void
    {
        $this->modalStage = $stageId;
        $client = new Bitrix24Client();
        $start = \Illuminate\Support\Carbon::parse($this->weekStart ?? now())->startOfWeek();
        $end = (clone $start)->endOfWeek();
        $filter = [
            'STAGE_ID' => $stageId,
            '>=DATE_CREATE' => $start->toDateString() . ' 00:00:00',
            '<=DATE_CREATE' => $end->toDateString() . ' 23:59:59',
        ];
        if ($this->categoryId !== null && $this->categoryId !== '') {
            $filter['CATEGORY_ID'] = (int) $this->categoryId;
        }
        if ($this->responsibleId !== null && $this->responsibleId !== '') {
            $filter['ASSIGNED_BY_ID'] = (int) $this->responsibleId;
        }

        $deals = [];
        foreach ($client->listAllDeals($filter) as $page) {
            if (isset($page['error'])) {
                break;
            }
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
                if (count($deals) >= 200) break 2;
            }
        }
        $this->modalDeals = $deals;
        $this->showModal = true;
    }

    public function closeModal(): void
    {
        $this->showModal = false;
    }
}


