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
        
        // ИСПРАВЛЕНО: Получаем только те сделки, у которых БЫЛИ ПЕРЕХОДЫ в выбранную дату
        // А не все сделки, которые существовали до конца дня
        $dealsWithActivityQuery = DB::table('deal_stage_snapshots')
            ->select('deal_id')
            ->whereDate('changed_at', $this->date);  // ✅ Только сделки с активностью в этот день
            
        // Применяем фильтры
        if (!empty($this->responsibleId)) {
            $dealsWithActivityQuery->where('assigned_by_id', $this->responsibleId);
        }
        
        if (!empty($this->categoryId)) {
            if ($this->categoryId === 'new') {
                $dealsWithActivityQuery->whereNull('category_id');
            } else {
                $dealsWithActivityQuery->where('category_id', $this->categoryId);
            }
        }
        
        if (!empty($this->vacancyFilter)) {
            $dealsWithActivityQuery->where('vacancy_title', 'LIKE', '%' . $this->vacancyFilter . '%');
        }
        
        $dealIds = $dealsWithActivityQuery->distinct()->pluck('deal_id')->toArray();
        
        if (empty($dealIds)) {
            return $collection;
        }
        
        // Получаем детали этих сделок (последняя запись ЗА ЭТОТ ДЕНЬ)
        $latestDealsSub = DB::table('deal_stage_snapshots')
            ->selectRaw('DISTINCT ON (deal_id) deal_id, stage_id, deal_title, deal_phone, assigned_by_name, city, vacancy_title, customer_name, assigned_by_id, category_id, uf_crm_selected, interview_completed, changed_at')
            ->whereIn('deal_id', $dealIds)
            ->whereDate('changed_at', $this->date)
            ->orderBy('deal_id')
            ->orderBy('changed_at', 'desc');
        
        $deals = DB::query()->fromSub($latestDealsSub, 'latest')
            ->get();
            
        foreach ($deals as $deal) {
            // Используем уже полученную последнюю стадию из основного запроса
            $stageId = $deal->stage_id;
            
            // Получаем все этапы для этой сделки за день (для галочек)
            $stages = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->whereDate('changed_at', $this->date)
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
                'city' => $deal->city ?? '',
                'customer_name' => $deal->customer_name ?? '',
                'responsible' => $deal->assigned_by_name ?? '',
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,
                'viewed' => in_array('C1:NEW', $stages) ? '✓' : '',
                'not_reached' => in_array('C1:UC_C6GKX5', $stages) ? '✓' : '',
                'selected' => $isSelected ? '✓' : '',
                'interview_completed' => $deal->interview_completed ? '✓' : '',
                'passed_to_client' => in_array('C1:1', $stages) ? '✓' : '',
                'interview_scheduled' => in_array('C1:3', $stages) ? '✓' : '',
                'client_interview' => in_array('C1:5', $stages) ? '✓' : '',
                'offer_made' => in_array('C1:6', $stages) ? '✓' : '',
                'hired' => in_array('C1:WON', $stages) ? '✓' : '',
                'rejected_after_response' => in_array('C1:LOSE', $stages) ? '✓' : '',
                'rejected_after_interview' => in_array('C1:14', $stages) ? '✓' : '',
                'rejected_no_contact' => in_array('C1:13', $stages) ? '✓' : '',
                'rejected_by_candidate' => in_array('C1:9', $stages) ? '✓' : '',
                'cold_search' => $isColdSearch ? '✓' : '',
            ]);
        }
        
        return $collection;
    }

    public function headings(): array
    {
        return [
            'Название вакансии',
            'Город',
            'Заказчик',
            'Ответственный',
            'ФИО',
            'Просмотрено',
            'Не дозвонились',
            'Отобрано',
            'Интервью проведено',
            'Передано на рассмотрение',
            'Собеседование запланировано',
            'Собеседование с заказчиком',
            'Предложение о работе',
            'Трудоустройство',
            'Отказ после отклика',
            'Отказ после интервью',
            'Отказ/Не выходит на связь',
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
            'A' => 30, // Название вакансии
            'B' => 15, // Город
            'C' => 20, // Заказчик
            'D' => 20, // Ответственный
            'E' => 25, // ФИО
            'F' => 12, // Просмотрено
            'G' => 15, // Не дозвонились
            'H' => 12, // Отобрано
            'I' => 20, // Интервью проведено
            'J' => 22, // Передано на рассмотрение
            'K' => 22, // Собеседование запланировано
            'L' => 25, // Собеседование с заказчиком
            'M' => 20, // Предложение о работе
            'N' => 15, // Трудоустройство
            'O' => 18, // Отказ после отклика
            'P' => 18, // Отказ после интервью
            'Q' => 22, // Отказ/Не выходит на связь
            'R' => 15, // Отказ кандидата
            'S' => 15, // Холодный поиск
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function(AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                
                // Применяем автофильтр ко всем колонкам
                $sheet->setAutoFilter('A1:S1');
                
                // Автоматическая ширина столбцов
                foreach (range('A', 'S') as $col) {
                    $sheet->getColumnDimension($col)->setAutoSize(true);
                }
            },
        ];
    }

}
