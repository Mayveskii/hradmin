<?php

namespace App\Filament\Pages;

use App\Models\WeeklyMetric;
use Filament\Forms\Components\DatePicker;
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

    public function mount(): void
    {
        $latest = WeeklyMetric::max('week_start');
        $this->weekStart = $latest ? \Illuminate\Support\Carbon::parse($latest)->startOfWeek()->toDateString() : now()->startOfWeek()->toDateString();
    }

    public function table(Table $table): Table
    {
        return $table
                ->query(fn () => WeeklyMetric::query()
                    ->selectRaw("week_start, unified_stage, stage_label, category_id, cnt, (week_start::text || '|' || coalesce(unified_stage,'') ) as row_key")
                ->when($this->weekStart, fn ($q) => $q->whereDate('week_start', $this->weekStart)))
            ->columns([
                    TextColumn::make('week_start')->date('Y-m-d')->label('Неделя'),
                    TextColumn::make('stage_label')->label('Этап'),
                TextColumn::make('cnt')->numeric()->label('Кол-во'),
            ])
            ->filters([
                Tables\Filters\Filter::make('week')
                    ->form([
                        DatePicker::make('weekStart')->label('Неделя (дата начала)')->default(fn () => $this->weekStart),
                    ])
                    ->query(function ($query, array $data) {
                        if (!empty($data['weekStart'])) {
                            $query->whereDate('week_start', $data['weekStart']);
                        }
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
}


