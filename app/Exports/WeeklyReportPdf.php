<?php

namespace App\Exports;

use Illuminate\Support\Collection;
use Barryvdh\DomPDF\PDF;

class WeeklyReportPdf
{
    protected array $data;
    protected string $weekStart;

    public function __construct(array $data, string $weekStart)
    {
        $this->data = $data;
        $this->weekStart = $weekStart;
    }

    public function generate(): \Barryvdh\DomPDF\PDF
    {
        $html = $this->generateHtml();
        
        return app('dompdf.wrapper')->loadHtml($html)
            ->setPaper('A4', 'landscape')
            ->setOptions([
                'defaultFont' => 'DejaVu Sans',
                'isRemoteEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'defaultMediaType' => 'print',
                'isPhpEnabled' => true,
            ]);
    }

    private function generateHtml(): string
    {
        $totalDeals = array_sum(array_column($this->data, 'cnt'));
        $weekEnd = \Carbon\Carbon::parse($this->weekStart)->endOfWeek()->format('Y-m-d');
        
        return '
        <!DOCTYPE html>
        <html>
        <head>
            <meta charset="utf-8">
            <title>HR Weekly Report - ' . $this->weekStart . '</title>
            <style>
                body { font-family: DejaVu Sans, sans-serif; margin: 20px; }
                .header { text-align: center; margin-bottom: 30px; }
                .header h1 { color: #2563eb; margin: 0; }
                .header .period { color: #6b7280; font-size: 14px; }
                .summary { background: #f8fafc; padding: 15px; border-radius: 8px; margin-bottom: 20px; }
                .summary h3 { margin: 0 0 10px 0; color: #1f2937; }
                .summary .total { font-size: 18px; font-weight: bold; color: #059669; }
                table { width: 100%; border-collapse: collapse; margin-top: 20px; }
                th { background: #3b82f6; color: white; padding: 12px; text-align: left; }
                td { padding: 10px; border-bottom: 1px solid #e5e7eb; }
                tr:nth-child(even) { background: #f9fafb; }
                .stage-name { font-weight: bold; color: #1f2937; }
                .count { text-align: center; font-weight: bold; color: #059669; }
                .percentage { text-align: center; color: #6b7280; }
                .footer { margin-top: 30px; text-align: center; color: #6b7280; font-size: 12px; }
            </style>
        </head>
        <body>
            <div class="header">
                <h1>📊 HR Weekly Report</h1>
                <div class="period">' . $this->weekStart . ' - ' . $weekEnd . '</div>
            </div>
            
            <div class="summary">
                <h3>📈 Summary</h3>
                <div class="total">Total deals processed: ' . $totalDeals . '</div>
            </div>
            
            <table>
                <thead>
                    <tr>
                        <th>Stage</th>
                        <th>Count</th>
                        <th>Percentage</th>
                    </tr>
                </thead>
                <tbody>
                    ' . $this->generateTableRows() . '
                </tbody>
            </table>
            
            <div class="footer">
                Generated on ' . now()->format('Y-m-d H:i:s') . ' | HR Admin System
            </div>
        </body>
        </html>';
    }

    private function generateTableRows(): string
    {
        $totalDeals = array_sum(array_column($this->data, 'cnt'));
        $rows = '';
        
        foreach ($this->data as $row) {
            $percentage = $totalDeals > 0 ? round(($row['cnt'] / $totalDeals) * 100, 1) : 0;
            
            $rows .= '
            <tr>
                <td class="stage-name">' . htmlspecialchars($row['stage_label']) . '</td>
                <td class="count">' . $row['cnt'] . '</td>
                <td class="percentage">' . $percentage . '%</td>
            </tr>';
        }
        
        return $rows;
    }
}
