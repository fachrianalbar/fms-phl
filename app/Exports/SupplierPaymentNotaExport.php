<?php

namespace App\Exports;

use Illuminate\Contracts\View\View;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

class SupplierPaymentNotaExport implements FromView, WithColumnWidths, WithEvents
{
    public function __construct(
        private readonly \App\Models\Purchasing\SupplierPaymentNota $nota,
        private readonly array $blocks,
        private readonly int $grandTotal,
        private readonly int $externalTotal = 0,
        private readonly int $externalVendorCount = 0,
    ) {}

    public function view(): View
    {
        return view('purchasing.supplier-payment-nota.excel', [
            'nota' => $this->nota,
            'blocks' => $this->blocks,
            'grandTotal' => $this->grandTotal,
            'externalTotal' => $this->externalTotal,
            'externalVendorCount' => $this->externalVendorCount,
        ]);
    }

    public function columnWidths(): array
    {
        return [
            'A' => 22,
            'B' => 26,
            'C' => 14,
            'D' => 14,
            'E' => 15,
            'F' => 17,
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $maxRow = $sheet->getHighestRow();

                $thinBorder = [
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => 'BFBFBF'],
                        ],
                    ],
                ];
                $sectionFill = [
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => 'D9E2F3'],
                    ],
                    'font' => ['bold' => true],
                ];
                $headerFill = [
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => '2F5597'],
                    ],
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
                ];
                $totalFill = [
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => 'EDEDED'],
                    ],
                    'font' => ['bold' => true],
                ];
                $grandTotalFill = [
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => 'FFF2CC'],
                    ],
                    'font' => ['bold' => true, 'size' => 11],
                ];

                $labels = ['No Nota', 'Tanggal Buat', 'Supplier', 'Bank Tujuan', 'No Rekening Tujuan', 'Atas Nama', 'Status', 'Keterangan'];
                $inTable = false;

                for ($row = 1; $row <= $maxRow; $row++) {
                    $a = trim((string) $sheet->getCell('A'.$row)->getValue());

                    if ($row === 1) {
                        $sheet->getStyle('A1:F1')->applyFromArray([
                            'font' => ['bold' => true, 'size' => 14],
                            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'vertical' => Alignment::VERTICAL_CENTER],
                        ]);
                        $sheet->getRowDimension(1)->setRowHeight(24);
                        continue;
                    }

                    if (in_array($a, ['Tujuan Bayar (Supplier)', 'Pembayaran per Perusahaan'], true)) {
                        $sheet->getStyle('A'.$row.':F'.$row)->applyFromArray($sectionFill + $thinBorder);
                        $sheet->getStyle('A'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                        continue;
                    }

                    if (in_array($a, $labels, true)) {
                        $sheet->getStyle('A'.$row)->applyFromArray([
                            'font' => ['bold' => true],
                            'alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT],
                        ]);
                        $sheet->getStyle('B'.$row.':F'.$row)->applyFromArray($thinBorder);
                        $sheet->getStyle('A'.$row)->applyFromArray($thinBorder);
                        $sheet->getStyle('B'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);

                        if ($a === 'No Rekening Tujuan') {
                            // Nomor rekening selalu teks rata kiri sejajar nilai lain:
                            // 0 di depan tidak hilang, tidak jadi notasi ilmiah.
                            $account = $this->nota->supplier?->bank_account_number;
                            if ($account) {
                                $sheet->setCellValueExplicit('B'.$row, (string) $account, DataType::TYPE_STRING);
                            }
                            $sheet->getStyle('B'.$row)->getNumberFormat()->setFormatCode('@');
                            $sheet->getStyle('B'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                            $sheet->getStyle('B'.$row)->getFont()->setBold(true);
                        }
                        continue;
                    }

                    if ($a === 'Perusahaan') {
                        $inTable = true;
                        $sheet->getStyle('A'.$row.':F'.$row)->applyFromArray($headerFill + $thinBorder);
                        $sheet->getRowDimension($row)->setRowHeight(20);
                        continue;
                    }

                    if ($inTable && ($a !== '' || trim((string) $sheet->getCell('B'.$row)->getValue()) !== '' || is_numeric($sheet->getCell('F'.$row)->getValue()))) {
                        $isGrandTotal = $a === 'Grand Total';
                        $isTotal = str_starts_with($a, 'Total ');
                        $sheet->getStyle('A'.$row.':F'.$row)->applyFromArray($thinBorder);
                        $sheet->getStyle('A'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                        $sheet->getStyle('B'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                        $sheet->getStyle('C'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                        $sheet->getStyle('D'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                        $sheet->getStyle('E'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                        $sheet->getStyle('E'.$row)->getAlignment()->setWrapText(true);
                        // Nominal: angka asli (bukan teks), format ribuan, rata kanan.
                        $nominal = $sheet->getCell('F'.$row)->getValue();
                        if (is_numeric($nominal)) {
                            $sheet->setCellValueExplicit('F'.$row, (float) $nominal, DataType::TYPE_NUMERIC);
                        }
                        $sheet->getStyle('F'.$row)->getNumberFormat()->setFormatCode('#,##0');
                        $sheet->getStyle('F'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);

                        if ($isGrandTotal) {
                            $sheet->getStyle('A'.$row.':F'.$row)->applyFromArray($grandTotalFill);
                            $sheet->getRowDimension($row)->setRowHeight(20);
                        } elseif ($isTotal) {
                            $sheet->getStyle('A'.$row.':F'.$row)->applyFromArray($totalFill);
                        }
                    }
                }

                $sheet->getStyle('A1:F'.$maxRow)->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
                $sheet->getPageSetup()->setFitToPage(true);
                $sheet->getPageSetup()->setFitToWidth(1);
                $sheet->getPageSetup()->setFitToHeight(0);
                $sheet->getPageSetup()->setOrientation(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::ORIENTATION_PORTRAIT);
                $sheet->getPageSetup()->setPaperSize(\PhpOffice\PhpSpreadsheet\Worksheet\PageSetup::PAPERSIZE_A4);
                $sheet->getPageSetup()->setPrintArea('A1:F'.$maxRow);
            },
        ];
    }
}
