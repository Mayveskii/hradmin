<?php

namespace App\Exports;

use App\Models\DealStageSnapshot;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;

class DetailedWeeklyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths, WithEvents
{
    protected string $weekStart;
    protected ?string $vacancyFilter;

    public function __construct(string $weekStart, ?string $vacancyFilter = null)
    {
        $this->weekStart = $weekStart;
        $this->vacancyFilter = $vacancyFilter;
    }

    public function collection()
    {
        $collection = collect();
        
        $start = \Illuminate\Support\Carbon::parse($this->weekStart)->startOfWeek();
        $end = (clone $start)->endOfWeek();
        
        // Получаем все сделки за неделю с фильтрами
        $query = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
            ->select('deal_id', 'deal_title', 'deal_phone', 'deal_email', 'assigned_by_name', 'source_id', 'source_description', 'city', 'vacancy_title', 'customer_name');
            
        // Применяем фильтр по вакансии
        if (!empty($this->vacancyFilter)) {
            $query->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }
        
        $deals = $query->distinct('deal_id')->get();

        foreach ($deals as $deal) {
            // Получаем все этапы для этой сделки за неделю
            $stages = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->whereBetween('changed_at', [$start, $end])
                ->pluck('stage_id')
                ->toArray();
            
            $isColdSearch = empty($deal->deal_title) || str_starts_with($deal->deal_title, 'Сделка #');
            
            $collection->push([
                'vacancy_title' => $deal->vacancy_title ?? '',
                'phone' => $deal->deal_phone ?? '',
                'email' => $deal->deal_email ?? '',
                'responsible' => $deal->assigned_by_name ?? '',
                'source' => $deal->source_description ?? 'Не указан',
                'city' => $deal->city ?? '',
                'customer_name' => $deal->customer_name ?? '',
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,
                'week_start' => $start->toDateString(),
                'viewed' => in_array('C1:NEW', $stages) ? '✓' : '',
                'selected' => (in_array('C1:NEW', $stages) && !empty(array_diff($stages, ['C1:NEW', 'C1:LOSE', 'C1:9', 'C1:13', 'C1:15']))) ? '✓' : '',
                'interview_planned' => in_array('C1:3', $stages) ? '✓' : '',
                'interview_completed' => in_array('C1:EXECUTING', $stages) ? '✓' : '',
                'passed_to_client' => in_array('C1:2', $stages) ? '✓' : '',
                'client_interview' => in_array('C1:5', $stages) ? '✓' : '',
                'offer_made' => in_array('C1:6', $stages) ? '✓' : '',
                'hired' => in_array('C1:WON', $stages) ? '✓' : '',
                'rejected_immediate' => in_array('C1:UC_549LAB', $stages) ? '✓' : '',
                'rejected_after_response' => in_array('C1:LOSE', $stages) ? '✓' : '',
                'rejected_after_interview' => in_array('C1:14', $stages) ? '✓' : '',
                'rejected_by_client' => in_array('C1:9', $stages) ? '✓' : '',
                'cold_search' => $isColdSearch ? '✓' : '',
            ]);
        }
        
        return $collection;
    }

    public function headings(): array
    {
        return [
            'Вакансия',
            'Телефон',
            'Email',
            'Ответственный',
            'Источник',
            'Город',
            'Заказчик',
            'ФИО кандидата',
            'Неделя',
            'Просмотрено',
            'Отобрано',
            'Интервью запланировано',
            'Интервью завершено',
            'Передано заказчику',
            'Собеседование у заказчика',
            'Предложение о работе',
            'Трудоустроен',
            'Отказ сразу',
            'Отказ после отклика',
            'Отказ после интервью',
            'Отказ заказчика',
            'Холодный поиск',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true]],
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 30, // Вакансия
            'B' => 15, // Телефон
            'C' => 25, // Email
            'D' => 20, // Ответственный
            'E' => 20, // Источник
            'F' => 15, // Город
            'G' => 20, // Заказчик
            'H' => 25, // ФИО
            'I' => 12, // Неделя
            'J' => 12, // Просмотрено
            'K' => 12, // Отобрано
            'L' => 20, // Интервью запланировано
            'M' => 20, // Интервью завершено
            'N' => 18, // Передано заказчику
            'O' => 25, // Собеседование у заказчика
            'P' => 20, // Предложение о работе
            'Q' => 15, // Трудоустроен
            'R' => 12, // Отказ сразу
            'S' => 18, // Отказ после отклика
            'T' => 18, // Отказ после интервью
            'U' => 15, // Отказ заказчика
            'V' => 15, // Холодный поиск
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                // Применяем автофильтр ко всем колонкам
                $event->sheet->getDelegate()->setAutoFilter('A1:V1');
            },
        ];
    }

}
