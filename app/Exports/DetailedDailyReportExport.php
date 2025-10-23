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

class DetailedDailyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths, WithEvents
{
    protected string $date;
    protected ?string $responsibleId;
    protected ?string $categoryId;
    protected ?string $vacancyFilter;

    public function __construct(string $date, ?string $responsibleId = null, ?string $categoryId = null, ?string $vacancyFilter = null)
    {
        $this->date = $date;
        $this->responsibleId = $responsibleId;
        $this->categoryId = $categoryId;
        $this->vacancyFilter = $vacancyFilter;
    }

    public function collection()
    {
        $collection = collect();
        
        // Получаем все сделки за день с фильтрами
        $query = DealStageSnapshot::whereDate('changed_at', $this->date)
            ->select('deal_id', 'deal_title', 'deal_phone', 'deal_email', 'assigned_by_name', 'source_id', 'source_description', 'city', 'vacancy_title', 'customer_name', 'assigned_by_id', 'category_id');
            
        // Применяем фильтры
        if (!empty($this->responsibleId)) {
            $query->where('assigned_by_id', $this->responsibleId);
        }
        
        if (!empty($this->categoryId)) {
            if ($this->categoryId === 'new') {
                $query->whereNull('category_id');
            } else {
                $query->where('category_id', $this->categoryId);
            }
        }
        
        if (!empty($this->vacancyFilter)) {
            $query->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }
        
        $deals = $query->distinct('deal_id')->get();

        foreach ($deals as $deal) {
            // Получаем все этапы для этой сделки за день
            $stages = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->whereDate('changed_at', $this->date)
                ->pluck('stage_id')
                ->toArray();
            
            $isColdSearch = empty($deal->deal_title) || str_starts_with($deal->deal_title, 'Сделка #');
            
            $collection->push([
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,
                'phone' => $deal->deal_phone ?? '',
                'email' => $deal->deal_email ?? '',
                'responsible' => $deal->assigned_by_name ?? '',
                'viewed' => in_array('C1:NEW', $stages) ? '✓' : '',
                'selected' => !empty(array_diff($stages, ['C1:LOSE', 'C1:9', 'C1:13', 'C1:14', 'C1:15'])) ? '✓' : '',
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
                'source' => $deal->source_description ?? 'Не указан',
                'city' => $deal->city ?? '',
                'vacancy_title' => $deal->vacancy_title ?? '',
                'customer_name' => $deal->customer_name ?? '',
                'date' => $this->date,
            ]);
        }
        
        return $collection;
    }

    public function headings(): array
    {
        return [
            'ФИО кандидата',
            'Телефон',
            'Email',
            'Ответственный',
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
            'Источник',
            'Город',
            'Вакансия',
            'Заказчик',
            'Дата',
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
            'A' => 25, // ФИО
            'B' => 15, // Телефон
            'C' => 25, // Email
            'D' => 20, // Ответственный
            'E' => 12, // Просмотрено
            'F' => 12, // Отобрано
            'G' => 20, // Интервью запланировано
            'H' => 20, // Интервью завершено
            'I' => 18, // Передано заказчику
            'J' => 25, // Собеседование у заказчика
            'K' => 20, // Предложение о работе
            'L' => 15, // Трудоустроен
            'M' => 12, // Отказ сразу
            'N' => 18, // Отказ после отклика
            'O' => 18, // Отказ после интервью
            'P' => 15, // Отказ заказчика
            'Q' => 15, // Холодный поиск
            'R' => 20, // Источник
            'S' => 15, // Город
            'T' => 30, // Вакансия
            'U' => 20, // Заказчик
            'V' => 12, // Дата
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
