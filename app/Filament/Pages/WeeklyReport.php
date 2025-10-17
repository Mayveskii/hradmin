<?php

namespace App\Filament\Pages;

use App\Services\Bitrix24Client;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class WeeklyReport extends Page implements HasTable
{
    use InteractsWithTable;
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';
    protected static ?string $navigationLabel = 'Еженедельный отчёт';
    protected static ?string $title = 'Еженедельный отчёт';
    protected static string $view = 'filament.pages.empty';

    public ?string $weekStart = null;
    public ?string $responsibleId = null;
    public ?string $categoryId = null;

    public function mount(): void
    {
        $this->weekStart = now()->startOfWeek()->toDateString();
    }

    public function table(Table $table): Table
    {
        $client = new Bitrix24Client();
        $statuses = Cache::get('b24:statuses:v1', []);

        $items = $this->fetchWeekly($client, $statuses);

        return $table
            ->query(fn () => (new Collection($items)))
            ->columns([
                TextColumn::make('week_start')->label('Неделя'),
                TextColumn::make('stage_label')->label('Этап'),
                TextColumn::make('cnt')->numeric()->label('Кол-во'),
            ])
            ->filters([
                Tables\Filters\Filter::make('week')
                    ->form([
                        DatePicker::make('weekStart')->label('Неделя (дата начала)')->default(fn () => $this->weekStart),
                        Select::make('categoryId')->label('Воронка')->options($this->categoryOptions()),
                        Select::make('responsibleId')->label('Ответственный')->options([]),
                    ])
                    ->query(function ($query, array $data) {
                        // Фильтрация применяется при сборе данных; заглушка
                    }),
            ])
            ->defaultSort('week_start')
            ->paginated(false);
    }

    public function getTableRecordKey($record): string
    {
        if ($record === null) {
            return 'null|' . (string) microtime(true);
        }
        if (is_array($record)) {
            $rowKey = $record['row_key'] ?? null;
            if ($rowKey !== null) {
                return (string) $rowKey;
            }
            $date = (string) ($record['week_start'] ?? '');
            $stage = (string) ($record['unified_stage'] ?? '');
            return $date . '|' . $stage;
        }
        $rowKey = $record->row_key ?? null;
        if ($rowKey !== null) {
            return (string) $rowKey;
        }
        $date = (string) ($record->week_start ?? '');
        $stage = (string) ($record->unified_stage ?? '');
        return $date . '|' . $stage;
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

    protected function categoryOptions(): array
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
}


