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
use Illuminate\Support\Facades\DB;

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
        $end = (clone $start)->endOfWeek()->endOfDay();
        
        // ИСПРАВЛЕНО: Получаем только те сделки, у которых БЫЛИ ПЕРЕХОДЫ в выбранную неделю
        // А не все сделки, которые существовали до конца недели
        $dealsWithActivityQuery = DB::table('deal_stage_snapshots')
            ->select('deal_id')
            ->whereBetween('changed_at', [$start, $end]);  // ✅ Только сделки с активностью в эту неделю
            
        // Применяем фильтр по вакансии
        if (!empty($this->vacancyFilter)) {
            $dealsWithActivityQuery->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }
        
        $dealIds = $dealsWithActivityQuery->distinct()->pluck('deal_id')->toArray();
        
        if (empty($dealIds)) {
            return $collection;
        }
        
        // Получаем детали этих сделок (последняя запись для каждой сделки)
        $latestDealsSub = DB::table('deal_stage_snapshots')
            ->selectRaw('DISTINCT ON (deal_id) deal_id, stage_id, deal_title, deal_phone, assigned_by_name, city, vacancy_title, customer_name, uf_crm_selected, changed_at')
            ->whereIn('deal_id', $dealIds)
            ->orderBy('deal_id')
            ->orderBy('changed_at', 'desc');
            
        $deals = DB::query()->fromSub($latestDealsSub, 'latest')
            ->get();

        foreach ($deals as $deal) {
            // Используем уже полученную последнюю стадию из основного запроса
            $stageId = $deal->stage_id;
            
            // Получаем все этапы для этой сделки за неделю (для галочек "Просмотрено" и "Отобрано")
            $stages = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->whereBetween('changed_at', [$start, $end])
                ->pluck('stage_id')
                ->toArray();
            
            $isColdSearch = empty($deal->deal_title) || str_starts_with($deal->deal_title, 'Сделка #');
            
            // Проверяем отказ по полю CRM и названию
            $isRefusal = false;
            if (!empty($deal->uf_crm_selected) && (
                stripos($deal->uf_crm_selected, 'Отказ') !== false || 
                $deal->uf_crm_selected === 'Y'
            )) {
                $isRefusal = true;
            }
            if (!empty($deal->deal_title) && stripos($deal->deal_title, 'Отказ') !== false) {
                $isRefusal = true;
            }
            
            // Если сделка помечена как отказ в CRM, не считаем её отобранной
            $isSelected = !$isRefusal && (in_array('C1:NEW', $stages) && !empty(array_diff($stages, ['C1:NEW', 'C1:LOSE', 'C1:9', 'C1:13', 'C1:15'])));
            
            $collection->push([
                'vacancy_title' => $deal->vacancy_title ?? '',
                'phone' => $deal->deal_phone ?? '',
                'responsible' => $deal->assigned_by_name ?? '',
                'city' => $deal->city ?? '',
                'customer_name' => $deal->customer_name ?? '',
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,
                'week_start' => $start->toDateString(),
                'viewed' => in_array('C1:NEW', $stages) ? '✓' : '',
                'not_reached' => ($stageId === 'C1:UC_C6GKX5') ? '✓' : '', // Не дозвонились
                'selected' => $isSelected ? '✓' : '',
                'interview_planned' => ($stageId === 'C1:3') ? '✓' : '',
                'interview_completed' => ($stageId === 'C1:EXECUTING') ? '✓' : '',
                'passed_to_client' => ($stageId === 'C1:1') ? '✓' : '', // Передано на рассмотрение
                'client_interview' => ($stageId === 'C1:5') ? '✓' : '',
                'offer_made' => ($stageId === 'C1:6') ? '✓' : '',
                'hired' => ($stageId === 'C1:WON') ? '✓' : '',
                'rejected_immediate' => ($stageId === 'C1:UC_549LAB') ? '✓' : '',
                'rejected_after_response' => ($stageId === 'C1:LOSE') ? '✓' : '',
                'rejected_after_interview' => ($stageId === 'C1:14') ? '✓' : '',
                'rejected_by_candidate' => ($stageId === 'C1:9') ? '✓' : '',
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
            'Ответственный',
            'Город',
            'Заказчик',
            'ФИО кандидата',
            'Неделя',
            'Просмотрено',
            'Не дозвонились',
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
            'Отказ кандидата',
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
            'C' => 20, // Ответственный
            'D' => 15, // Город
            'E' => 20, // Заказчик
            'F' => 25, // ФИО
            'G' => 12, // Неделя
            'H' => 12, // Просмотрено
            'I' => 16, // Не дозвонились
            'J' => 12, // Отобрано
            'K' => 20, // Интервью запланировано
            'L' => 20, // Интервью завершено
            'M' => 18, // Передано заказчику
            'N' => 25, // Собеседование у заказчика
            'O' => 20, // Предложение о работе
            'P' => 15, // Трудоустроен
            'Q' => 12, // Отказ сразу
            'R' => 18, // Отказ после отклика
            'S' => 18, // Отказ после интервью
            'T' => 15, // Отказ заказчика
            'U' => 15, // Холодный поиск
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                
                // Применяем автофильтр ко всем колонкам
                $sheet->setAutoFilter('A1:U1');
                
                // Автоматическая ширина столбцов
                foreach (range('A', 'U') as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                }
            },
        ];
    }

}
