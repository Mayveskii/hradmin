<?php

namespace App\Filament\Pages;

use App\Models\DailyMetric;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;

class DailyReport extends Page implements HasTable
{
    use InteractsWithTable;
    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';
    protected static ?string $navigationLabel = 'Ежедневный отчёт';
    protected static ?string $title = 'Ежедневный отчёт';
    protected static string $view = 'filament.pages.empty';

    public ?string $reportDate = null;

    public function mount(): void
    {
        $latest = DailyMetric::max('report_date');
        $this->reportDate = $latest ? \Illuminate\Support\Carbon::parse($latest)->toDateString() : now()->toDateString();
    }

    public function table(Table $table): Table
    {
        return $table
                ->query(fn () => DailyMetric::query()
                    ->selectRaw("report_date, unified_stage, stage_label, category_id, cnt, (report_date::text || '|' || coalesce(unified_stage,'') ) as row_key")
                ->when($this->reportDate, fn ($q) => $q->whereDate('report_date', $this->reportDate)))
            ->columns([
                    TextColumn::make('report_date')->date('Y-m-d')->label('Дата'),
                    TextColumn::make('stage_label')->label('Этап'),
                TextColumn::make('cnt')->numeric()->label('Кол-во'),
            ])
            ->filters([
                Tables\Filters\Filter::make('date')
                    ->form([
                        DatePicker::make('reportDate')->label('Дата')->default(fn () => $this->reportDate),
                    ])
                    ->query(function ($query, array $data) {
                        if (!empty($data['reportDate'])) {
                            $query->whereDate('report_date', $data['reportDate']);
                        }
                    }),
            ])
            ->defaultSort('report_date')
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
            $date = (string) ($record['report_date'] ?? '');
            $stage = (string) ($record['unified_stage'] ?? '');
            return $date . '|' . $stage;
        }
        // Model / object
        $rowKey = $record->row_key ?? null;
        if ($rowKey !== null) {
            return (string) $rowKey;
        }
        $date = (string) ($record->report_date ?? '');
        $stage = (string) ($record->unified_stage ?? '');
        return $date . '|' . $stage;
    }
}


