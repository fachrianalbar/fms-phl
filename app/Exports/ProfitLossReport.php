<?php

namespace App\Exports;

use App\Models\Data\TonaseBonus;
use App\Models\Master\Fleet;
use App\Services\Report\ProfitLossService;
use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;

class ProfitLossReport implements FromView, ShouldAutoSize, WithEvents, WithTitle
{
    use Exportable;

    protected $request;

    protected ProfitLossService $service;

    protected int $rowCount = 0;

    public function __construct($request, ?ProfitLossService $service = null)
    {
        $this->request = $request;
        $this->service = $service ?? app(ProfitLossService::class);
    }

    public function title(): string
    {
        return 'Laporan Laba Rugi Per Mobil';
    }

    public function view(): View
    {
        $request = $this->request;
        $startDate = $request->startDate ?? null;
        $endDate = $request->endDate ?? null;
        $plateNumber = $request->plateNumber ?? null;
        $fleetCompanyCode = $request->fleetCompanyCode ?? null;

        $exportData = $this->service->buildFleetExportData($plateNumber, $fleetCompanyCode, $startDate, $endDate);

        $this->rowCount = $exportData['rows']->count();

        return view('report.profit-loss.report.profit-loss-excel')
            ->with('data', $exportData['fleets'])
            ->with('rows', $exportData['rows'])
            ->with('grandTotals', $exportData['grandTotals'])
            ->with('startDate', $startDate)
            ->with('endDate', $endDate);
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $firstDataRow = 3;
                $totalRow = $firstDataRow + max($this->rowCount, 1);

                // Nilai ditulis numerik mentah; format ribuan diterapkan di sini
                // agar SUM Excel benar (teks format Indonesia terparse sebagai desimal).
                foreach (['D', 'E', 'F', 'G', 'H', 'I', 'J'] as $col) {
                    $sheet->getStyle("{$col}{$firstDataRow}:{$col}{$totalRow}")
                        ->getNumberFormat()->setFormatCode('#,##0');
                }
            },
        ];
    }
}
