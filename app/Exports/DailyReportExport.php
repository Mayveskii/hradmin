<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Illuminate\Support\Collection;

class DailyReportExport implements FromCollection, WithHeadings, WithStyles, WithColumnWidths
{
    protected array $data;
    protected string $date;

    public function __construct(array $data, string $date)
    {
        $this->data = $data;
        $this->date = $date;
    }

    public function collection()
    {
        $collection = collect();
        $totalCount = array_sum(array_column($this->data, 'cnt'));
        
        // Обрабатываем реальную структуру данных из getRows()
        foreach ($this->data as $row) {
            $percentage = $totalCount > 0 ? round(($row['cnt'] / $totalCount) * 100, 1) : 0;
            $collection->push([
                'date' => $this->date,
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
