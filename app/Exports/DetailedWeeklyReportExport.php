<?php

namespace App\Exports;

use App\Models\DealStageSnapshot;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;

class DetailedWeeklyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths
{
    protected string $weekStart;

    public function __construct(string $weekStart)
    {
        $this->weekStart = $weekStart;
    }

    public function collection()
    {
        $collection = collect();
        
        $start = \Illuminate\Support\Carbon::parse($this->weekStart)->startOfWeek();
        $end = (clone $start)->endOfWeek();
        
        // Получаем все сделки за неделю
        $deals = DealStageSnapshot::whereBetween('changed_at', [$start, $end])
            ->select('deal_id', 'deal_title', 'deal_phone', 'deal_email', 'assigned_by_name', 'source_id')
            ->distinct('deal_id')
            ->get();

        foreach ($deals as $deal) {
            // Получаем все этапы для этой сделки за неделю
            $stages = DealStageSnapshot::where('deal_id', $deal->deal_id)
                ->whereBetween('changed_at', [$start, $end])
                ->pluck('stage_id')
                ->toArray();
            
            $isColdSearch = empty($deal->deal_title) || str_starts_with($deal->deal_title, 'Сделка #');
            
            $collection->push([
                'title' => $isColdSearch ? "Холодный поиск #{$deal->deal_id}" : $deal->deal_title,
                'phone' => $deal->deal_phone ?? '',
                'email' => $deal->deal_email ?? '',
                'responsible' => $deal->assigned_by_name ?? '',
                'viewed' => in_array('C1:NEW', $stages) ? '✓' : '',
                'selected' => in_array('C1:1', $stages) ? '✓' : '',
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
                'source' => $this->getSourceName($deal->source_id),
                'week_start' => $start->toDateString(),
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
            'Неделя',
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
            'S' => 12, // Неделя
        ];
    }

    private function getSourceName(?string $sourceId): ?string
    {
        if (!$sourceId) {
            return null;
        }
        
        $sourcesCache = \Illuminate\Support\Facades\Cache::get('b24:sources:v1', []);
        
        if (empty($sourcesCache)) {
            // Получаем справочник источников из Bitrix24
            $client = new \App\Services\Bitrix24Client();
            $response = $client->get('crm.status.list', [
                'filter' => ['ENTITY_ID' => 'SOURCE']
            ]);
            
            if (isset($response['result'])) {
                $sources = [];
                foreach ($response['result'] as $source) {
                    $sources[$source['STATUS_ID']] = $source['NAME'];
                }
                \Illuminate\Support\Facades\Cache::put('b24:sources:v1', $sources, now()->addMinutes(15));
                $sourcesCache = $sources;
            }
        }
        
        return $sourcesCache[$sourceId] ?? null;
    }
}
