<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;

class WeeklyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths
{
    protected array $data;
    protected string $weekStart;

    public function __construct(array $data, string $weekStart)
    {
        $this->data = $data;
        $this->weekStart = $weekStart;
    }

    public function collection()
    {
        $collection = collect();
        
        // Фильтруем только строки данных, исключая служебные ключи
        $dataRows = array_filter($this->data, function($row) {
            return is_array($row) && isset($row['cnt']) && isset($row['stage_label']);
        });
        
        if (empty($dataRows)) {
            return $collection;
        }
        
        $totalCount = array_sum(array_column($dataRows, 'cnt'));
        
        // Обрабатываем только реальные строки данных
        foreach ($dataRows as $row) {
            $percentage = $totalCount > 0 ? round(($row['cnt'] / $totalCount) * 100, 1) : 0;
            $collection->push([
                'date' => $row['week_start'],
                'stage' => $row['stage_label'],
                'count' => $row['cnt'],
                'percentage' => $percentage . '%',
            ]);
        }
        
        return $collection;
    }

    public function headings(): array
    {
        return [
            'Дата',
            'Этап воронки',
            'Количество',
            'Процент от общего',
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
            'A' => 15,
            'B' => 30,
            'C' => 15,
            'D' => 20,
        ];
    }
    
}
