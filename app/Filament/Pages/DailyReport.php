<?php

namespace App\Filament\Pages;

use App\Services\Bitrix24Client;
use Illuminate\Support\Facades\Cache;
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
        $client = new Bitrix24Client();
        $statuses = Cache::get('b24:statuses:v1', []);
        return $this->fetchDaily($client, $statuses);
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

    protected function fetchDaily(Bitrix24Client $client, array $statusMap): array
    {
        // Простейшая агрегация за выбранную дату по текущему STAGE_ID
        $date = $this->reportDate ?? now()->toDateString();
        // Фильтры Bitrix по дате создания как пример; при необходимости заменить на историю стадий
        $filter = [
            '>=DATE_CREATE' => $date . ' 00:00:00',
            '<=DATE_CREATE' => $date . ' 23:59:59',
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

        // Если по выбранной дате пусто — повторим без даты (текущие сделки), чтобы не показывать пустой экран
        if (empty($counts)) {
            $fallbackFilter = [];
            if ($this->categoryId !== null && $this->categoryId !== '') {
                $fallbackFilter['CATEGORY_ID'] = (int) $this->categoryId;
            }
            if ($this->responsibleId !== null && $this->responsibleId !== '') {
                $fallbackFilter['ASSIGNED_BY_ID'] = (int) $this->responsibleId;
            }
            foreach ($client->listAllDeals($fallbackFilter) as $page) {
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
        }

        $rows = [];
        foreach ($counts as $stage => $cnt) {
            $rows[] = [
                'report_date' => $date,
                'unified_stage' => $stage,
                'stage_label' => (string) ($statusMap[$stage] ?? $stage),
                'category_id' => $this->categoryId,
                'cnt' => $cnt,
                'row_key' => $date . '|' . $stage,
            ];
        }
        // Стабильная сортировка по названию этапа
        usort($rows, function ($a, $b) {
            return strcmp($a['stage_label'], $b['stage_label']);
        });
        return $rows;
    }

    public function openStage(string $stageId): void
    {
        $this->modalStage = $stageId;
        $client = new Bitrix24Client();
        $date = $this->reportDate ?? now()->toDateString();
        $filter = [
            'STAGE_ID' => $stageId,
            '>=DATE_CREATE' => $date . ' 00:00:00',
            '<=DATE_CREATE' => $date . ' 23:59:59',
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


