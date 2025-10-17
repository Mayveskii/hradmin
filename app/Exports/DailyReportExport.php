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
        $total = array_sum(array_column($this->data, 'cnt'));
        
        return collect($this->data)->map(function ($row, $index) use ($total) {
            $percent = $total > 0 ? round(($row['cnt'] / $total) * 100, 1) : 0;
            
            // Конверсия к следующему этапу (упрощённая логика)
            $nextPercent = '-';
            if ($index < count($this->data) - 1) {
                $next = $this->data[$index + 1]['cnt'] ?? 0;
                if ($row['cnt'] > 0) {
                    $nextPercent = round(($next / $row['cnt']) * 100, 1) . '%';
                }
            }
            
            return [
                'date' => $row['report_date'],
                'stage' => $row['stage_label'],
                'count' => $row['cnt'],
                'percent' => $percent . '%',
                'conversion' => $nextPercent,
            ];
        });
    }

    public function headings(): array
    {
        return [
            'Дата',
            'Этап',
            'Кол-во',
            '% от общего',
            'Конверсия к след.',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            1 => ['font' => ['bold' => true, 'size' => 12]],
        ];
    }

    public function columnWidths(): array
    {
        return [
            'A' => 12,
            'B' => 40,
            'C' => 10,
            'D' => 15,
            'E' => 18,
        ];
    }
}

