<?php

namespace App\Exports;

use App\Models\Master\Customer;
use App\Models\Master\FleetCompany;
use App\Models\Operational\Order;
use App\Services\Report\OverallReportService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class OverallReportExport implements FromView, WithColumnWidths, WithEvents, WithTitle
{
    use Exportable;

    /** @var Collection<int, array<string, mixed>> */
    protected Collection $rows;

    /** @var array<string, float|int> */
    protected array $totals = [];

    /**
     * @param  array{startDate: ?string, endDate: ?string, plateNumber?: ?string, customerCode: ?string, fleetCompanyCode: ?string, factoryStatus: ?string, vendorStatus: ?string}  $filters
     */
    public function __construct(protected array $filters, protected string $search = '')
    {
        $this->rows = collect();
    }

    public function title(): string
    {
        return 'Laporan Keseluruhan';
    }

    public function columnWidths(): array
    {
        return [
            'A' => 6,   // No
            'B' => 13,  // Tanggal Muat
            'C' => 16,  // No. Kendaraan
            'D' => 30,  // Pabrik
            'E' => 28,  // Jenis Barang
            'F' => 19,  // Dari
            'G' => 19,  // Tujuan
            'H' => 28,  // Pemilik Kendaraan
            'I' => 30,  // Nama Ekspedisi di Pabrik

            'J' => 13,  // Tonase
            'K' => 18,  // Ongkos
            'L' => 20,  // Biaya Ditagihkan
            'M' => 20,  // Jumlah
            'N' => 17,  // Pajak
            'O' => 15,  // Klaim
            'P' => 20,  // Total Jumlah
            'Q' => 24,  // No. Invoice
            'R' => 16,  // DP
            'S' => 13,  // Tgl Bayar
            'T' => 15,  // Lunas/Belum

            'U' => 26,  // Nama Komisi
            'V' => 17,  // Komisi
            'W' => 13,  // Tgl Bayar Komisi
            'X' => 15,  // Lunas/Belum Komisi

            'Y' => 13,  // Tonase Barang
            'Z' => 18,  // Ongkos Barang
            'AA' => 20, // Biaya Ditagihkan
            'AB' => 20, // Jumlah Harga
            'AC' => 17, // Pajak Vendor
            'AD' => 20, // Total Jumlah Vendor
            'AE' => 13, // Tgl Terima SJ
            'AF' => 22, // No. Nota Pembayaran
            'AG' => 16, // DP Vendor
            'AH' => 13, // Tgl Bayar Vendor
            'AI' => 15, // Lunas/Belum Vendor

            'AJ' => 20, // Untung
            'AK' => 30, // Keterangan
        ];
    }

    public function view(): View
    {
        $service = app(OverallReportService::class);
        $query = $service->filteredQuery($this->filters);
        $service->applySearch($query, $this->search);

        $invoiceWeightCache = [];
        $this->rows = $query
            ->orderBy('order.orderDate')
            ->orderBy('order.created_at')
            ->get()
            ->map(fn (Order $o) => $service->buildRow($o, $invoiceWeightCache))
            ->values();

        $this->totals = $service->sumRows($this->rows);

        $customerName = $this->filters['customerCode']
            ? Customer::query()->where('code', $this->filters['customerCode'])->value('name')
            : null;
        $fleetCompanyName = $this->filters['fleetCompanyCode']
            ? FleetCompany::query()->where('code', $this->filters['fleetCompanyCode'])->value('name')
            : null;

        return view('report.overall.report.overall-excel')
            ->with('rows', $this->rows)
            ->with('totals', $this->totals)
            ->with('customerName', $customerName)
            ->with('fleetCompanyName', $fleetCompanyName)
            ->with('plateNumber', $this->filters['plateNumber'] ?? null)
            ->with('startDate', $this->filters['startDate'])
            ->with('endDate', $this->filters['endDate'])
            ->with('factoryStatus', $this->filters['factoryStatus'])
            ->with('vendorStatus', $this->filters['vendorStatus'])
            ->with('search', $this->search)
            ->with('totalRows', $this->rows->count());
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $this->applyWorkbookDesign($event->sheet->getDelegate());
            },
        ];
    }

    protected function applyWorkbookDesign(Worksheet $sheet): void
    {
        $hasData = $this->rows->isNotEmpty();
        $firstDataRow = 5;
        $lastDataRow = $hasData ? 4 + $this->rows->count() : 5;
        $totalRow = $lastDataRow + 1;

        // Font global & tampilan kanvas bersih tanpa gridline luar tabel
        $sheet->getParent()->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $sheet->setShowGridlines(false);

        // Tinggi baris header & footer
        $sheet->getRowDimension(1)->setRowHeight(34);
        $sheet->getRowDimension(2)->setRowHeight(22);
        $sheet->getRowDimension(3)->setRowHeight(24);
        $sheet->getRowDimension(4)->setRowHeight(30);
        $sheet->getRowDimension($totalRow)->setRowHeight(26);

        // 1. Banner Judul Utama (Baris 1) — rata kiri dengan indent agar langsung terbaca saat file dibuka
        $sheet->getStyle('A1:AI1')->applyFromArray([
            'font' => [
                'name' => 'Arial',
                'bold' => true,
                'size' => 14,
                'color' => ['argb' => 'FFFFFFFF'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FF0F172A'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_LEFT,
                'vertical' => Alignment::VERTICAL_CENTER,
                'indent' => 1,
            ],
            'borders' => [
                'bottom' => [
                    'borderStyle' => Border::BORDER_MEDIUM,
                    'color' => ['argb' => 'FF4F46E5'],
                ],
            ],
        ]);

        // 2. Strip Metadata Filter & Tanggal Cetak (Baris 2)
        $sheet->getStyle('A2:AI2')->applyFromArray([
            'font' => [
                'name' => 'Arial',
                'bold' => false,
                'size' => 9,
                'color' => ['argb' => 'FF334155'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFF1F5F9'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_LEFT,
                'vertical' => Alignment::VERTICAL_CENTER,
                'indent' => 1,
            ],
            'borders' => [
                'bottom' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => 'FFCBD5E1'],
                ],
            ],
        ]);

        // 3. Header Grup Berwarna (Baris 3)
        $groupStyles = [
            'A3:A4' => 'FF1E293B',
            'B3:I3' => 'FF3730A3',   // Info Order — Indigo
            'J3:S3' => 'FF065F46',   // Pabrik (Piutang) — Emerald
            'T3:W3' => 'FF92400E',   // Komisi — Amber
            'X3:AG3' => 'FF9A3412',  // Customer / Nota Pembayaran Vendor — Terracotta
            'AH3:AI3' => 'FF0F172A', // Ringkasan — Deep Slate
        ];
        foreach ($groupStyles as $range => $bgArgb) {
            $sheet->getStyle($range)->applyFromArray([
                'font' => [
                    'name' => 'Arial',
                    'bold' => true,
                    'size' => 10,
                    'color' => ['argb' => 'FFFFFFFF'],
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['argb' => $bgArgb],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                    'wrapText' => true,
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['argb' => 'FF334155'],
                    ],
                ],
            ]);
        }

        // 4. Sub-Header Kolom Pastel (Baris 4)
        $subHeaderStyles = [
            'B4:I4' => ['bg' => 'FFE0E7FF', 'fg' => 'FF1E1B4B'],
            'J4:S4' => ['bg' => 'FFD1FAE5', 'fg' => 'FF064E3B'],
            'T4:W4' => ['bg' => 'FFFEF3C7', 'fg' => 'FF78350F'],
            'X4:AG4' => ['bg' => 'FFFFEDD5', 'fg' => 'FF7C2D12'],
            'AH4:AI4' => ['bg' => 'FFE2E8F0', 'fg' => 'FF0F172A'],
        ];
        foreach ($subHeaderStyles as $range => $palette) {
            $sheet->getStyle($range)->applyFromArray([
                'font' => [
                    'name' => 'Arial',
                    'bold' => true,
                    'size' => 9,
                    'color' => ['argb' => $palette['fg']],
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['argb' => $palette['bg']],
                ],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                    'wrapText' => true,
                ],
                'borders' => [
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['argb' => 'FFCBD5E1'],
                    ],
                    'bottom' => [
                        'borderStyle' => Border::BORDER_MEDIUM,
                        'color' => ['argb' => 'FF1E293B'],
                    ],
                ],
            ]);
        }
        $sheet->getStyle('A4')->getBorders()->getBottom()
            ->setBorderStyle(Border::BORDER_MEDIUM)
            ->getColor()->setARGB('FF1E293B');

        // 5. Area Data (Baris 5 .. $lastDataRow)
        $sheet->getStyle("A{$firstDataRow}:AI{$lastDataRow}")->applyFromArray([
            'font' => [
                'name' => 'Arial',
                'size' => 9,
                'color' => ['argb' => 'FF1E293B'],
            ],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => 'FFE2E8F0'],
                ],
            ],
        ]);

        if ($hasData) {
            // Alignment per kelompok kolom
            foreach (['A', 'B', 'C', 'P', 'R', 'S', 'V', 'W', 'AC', 'AD', 'AF', 'AG'] as $col) {
                $sheet->getStyle("{$col}{$firstDataRow}:{$col}{$lastDataRow}")
                    ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
            foreach (['D', 'E', 'F', 'G', 'H', 'I', 'T', 'AI'] as $col) {
                $sheet->getStyle("{$col}{$firstDataRow}:{$col}{$lastDataRow}")
                    ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT)->setWrapText(true);
            }
            foreach (['J', 'K', 'L', 'M', 'N', 'O', 'Q', 'U', 'X', 'Y', 'Z', 'AA', 'AB', 'AE', 'AH'] as $col) {
                $sheet->getStyle("{$col}{$firstDataRow}:{$col}{$lastDataRow}")
                    ->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
            }

            // Highlight kolom kunci: No. Kendaraan, Total Pabrik, Total Vendor
            $sheet->getStyle("C{$firstDataRow}:C{$lastDataRow}")->getFont()
                ->setBold(true)->getColor()->setARGB('FF0F172A');
            $sheet->getStyle("O{$firstDataRow}:O{$lastDataRow}")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['argb' => 'FF065F46']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFF0FDF4']],
            ]);
            $sheet->getStyle("AB{$firstDataRow}:AB{$lastDataRow}")->applyFromArray([
                'font' => ['bold' => true, 'color' => ['argb' => 'FF9A3412']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFFFF7ED']],
            ]);

            // Zebra striping ringan + badge status + warna Untung per baris
            $zebraFill = [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFF8FAFC'],
            ];
            $paidStyle = [
                'font' => ['bold' => true, 'color' => ['argb' => 'FF166534']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFDCFCE7']],
            ];
            $unpaidStyle = [
                'font' => ['bold' => true, 'color' => ['argb' => 'FF991B1B']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFFEE2E2']],
            ];
            $mutedStyle = [
                'font' => ['color' => ['argb' => 'FF94A3B8']],
            ];
            $profitPosStyle = [
                'font' => ['bold' => true, 'color' => ['argb' => 'FF047857']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFECFDF5']],
            ];
            $profitNegStyle = [
                'font' => ['bold' => true, 'color' => ['argb' => 'FFB91C1C']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => 'FFFEF2F2']],
            ];
            $profitZeroStyle = [
                'font' => ['bold' => true, 'color' => ['argb' => 'FF475569']],
            ];

            // Kolom teks panjang & kapasitas karakter per baris untuk estimasi tinggi baris otomatis
            $wrapCapacities = [
                'customer_name' => 26,
                'material_name' => 24,
                'origin' => 16,
                'destination' => 16,
                'fleet_owner' => 24,
                'expedition_name' => 26,
                'commission_name' => 22,
                'notes' => 26,
            ];

            foreach ($this->rows as $idx => $row) {
                $r = $firstDataRow + $idx;
                $maxLines = 1;
                foreach ($wrapCapacities as $field => $charsPerLine) {
                    $len = mb_strlen((string) ($row[$field] ?? ''));
                    if ($len > $charsPerLine) {
                        $maxLines = max($maxLines, (int) ceil($len / $charsPerLine));
                    }
                }
                $sheet->getRowDimension($r)->setRowHeight(max(22, min(68, $maxLines * 14 + 8)));

                if ($idx % 2 === 1) {
                    // Zebra pada segmen non-highlight agar tint Total Pabrik & Total Vendor tetap bersih
                    $sheet->getStyle("A{$r}:N{$r}")->getFill()->applyFromArray($zebraFill);
                    $sheet->getStyle("P{$r}:AA{$r}")->getFill()->applyFromArray($zebraFill);
                    $sheet->getStyle("AC{$r}:AG{$r}")->getFill()->applyFromArray($zebraFill);
                    $sheet->getStyle("AI{$r}")->getFill()->applyFromArray($zebraFill);
                }

                // Badge Status Pabrik (S), Komisi (W), Vendor (AG)
                foreach (['S' => 'factory_status', 'W' => 'commission_status', 'AG' => 'vendor_status'] as $col => $key) {
                    $status = (string) ($row[$key] ?? '-');
                    if ($status === 'Lunas') {
                        $sheet->getStyle("{$col}{$r}")->applyFromArray($paidStyle);
                    } elseif ($status === 'Belum Lunas') {
                        $sheet->getStyle("{$col}{$r}")->applyFromArray($unpaidStyle);
                    } else {
                        $sheet->getStyle("{$col}{$r}")->applyFromArray($mutedStyle);
                    }
                }

                // Warna Untung (AH)
                $profit = (float) ($row['profit'] ?? 0);
                if ($profit > 0) {
                    $sheet->getStyle("AH{$r}")->applyFromArray($profitPosStyle);
                } elseif ($profit < 0) {
                    $sheet->getStyle("AH{$r}")->applyFromArray($profitNegStyle);
                } else {
                    $sheet->getStyle("AH{$r}")->applyFromArray($profitZeroStyle);
                }
            }
        } else {
            $sheet->getRowDimension($firstDataRow)->setRowHeight(26);
            $sheet->getStyle("A{$firstDataRow}:AI{$firstDataRow}")->applyFromArray([
                'font' => ['italic' => true, 'color' => ['argb' => 'FF64748B']],
                'alignment' => [
                    'horizontal' => Alignment::HORIZONTAL_CENTER,
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ]);
        }

        // 6. Format Angka Numerik (tetap bertipe angka asli untuk rumus/SUM Excel)
        $rupiahFull = '"Rp "#,##0;-"Rp "#,##0;"Rp 0"';
        $rupiahDashZero = '"Rp "#,##0;-"Rp "#,##0;"-"';

        foreach (['J', 'X'] as $col) {
            $sheet->getStyle("{$col}{$firstDataRow}:{$col}{$totalRow}")
                ->getNumberFormat()->setFormatCode('#,##0');
        }
        // Re-apply 2 desimal pada baris yang punya pecahan tonase (ditimpa loop di bawah untuk GRAND TOTAL juga)
        if ($hasData) {
            foreach ($this->rows as $idx => $row) {
                $r = $firstDataRow + $idx;
                if (fmod((float) ($row['factory_tonase'] ?? 0), 1.0) !== 0.0) {
                    $sheet->getStyle("J{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
                }
                if (fmod((float) ($row['vendor_tonase'] ?? 0), 1.0) !== 0.0) {
                    $sheet->getStyle("X{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
                }
            }
        }
        if (fmod((float) ($this->totals['factory_tonase'] ?? 0), 1.0) !== 0.0) {
            $sheet->getStyle("J{$totalRow}")->getNumberFormat()->setFormatCode('#,##0.00');
        }
        if (fmod((float) ($this->totals['vendor_tonase'] ?? 0), 1.0) !== 0.0) {
            $sheet->getStyle("X{$totalRow}")->getNumberFormat()->setFormatCode('#,##0.00');
        }

        foreach (['K', 'L', 'M', 'O', 'Y', 'Z', 'AA', 'AB', 'AH'] as $col) {
            $sheet->getStyle("{$col}{$firstDataRow}:{$col}{$totalRow}")
                ->getNumberFormat()->setFormatCode($rupiahFull);
        }
        foreach (['N', 'Q', 'U', 'AE'] as $col) {
            $sheet->getStyle("{$col}{$firstDataRow}:{$col}{$totalRow}")
                ->getNumberFormat()->setFormatCode($rupiahDashZero);
        }

        // 7. Baris GRAND TOTAL (Baris terakhir) — Deep Slate Navy bar
        $sheet->getStyle("A{$totalRow}:AI{$totalRow}")->applyFromArray([
            'font' => [
                'name' => 'Arial',
                'bold' => true,
                'size' => 10,
                'color' => ['argb' => 'FFFFFFFF'],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FF1E293B'],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_RIGHT,
                'vertical' => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['argb' => 'FF334155'],
                ],
                'top' => [
                    'borderStyle' => Border::BORDER_MEDIUM,
                    'color' => ['argb' => 'FF0F172A'],
                ],
                'bottom' => [
                    'borderStyle' => Border::BORDER_MEDIUM,
                    'color' => ['argb' => 'FF0F172A'],
                ],
            ],
        ]);
        $sheet->getStyle("A{$totalRow}:I{$totalRow}")->getAlignment()->setIndent(1);

        $totalProfit = (float) ($this->totals['profit'] ?? 0);
        $sheet->getStyle("AH{$totalRow}")->getFont()
            ->setSize(10)
            ->getColor()->setARGB($totalProfit < 0 ? 'FFFCA5A5' : 'FF6EE7B7');

        // 8. Pemisah Vertikal antar-Grup Kolom & Border Luar Tabel
        foreach (['A', 'I', 'S', 'W', 'AG'] as $dividerCol) {
            $sheet->getStyle("{$dividerCol}3:{$dividerCol}{$lastDataRow}")
                ->getBorders()->getRight()
                ->setBorderStyle(Border::BORDER_MEDIUM)
                ->getColor()->setARGB('FF94A3B8');
            $sheet->getStyle("{$dividerCol}{$totalRow}")
                ->getBorders()->getRight()
                ->setBorderStyle(Border::BORDER_MEDIUM)
                ->getColor()->setARGB('FF475569');
        }
        $sheet->getStyle("A1:AI{$totalRow}")->getBorders()->getOutline()
            ->setBorderStyle(Border::BORDER_MEDIUM)
            ->getColor()->setARGB('FF0F172A');

        // 9. Freeze Panes (Header + No, Tgl Muat, No. Kendaraan, Pabrik tetap terlihat saat scroll)
        $sheet->freezePane('E5');

        // 10. AutoFilter di baris sub-header kolom
        if ($hasData) {
            $sheet->setAutoFilter("A4:AI{$lastDataRow}");
        }

        // 11. Page Setup untuk cetak rapi dari Excel (A3 Landscape, fit 1 halaman lebar, header berulang)
        $pageSetup = $sheet->getPageSetup();
        $pageSetup->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
        $pageSetup->setPaperSize(PageSetup::PAPERSIZE_A3);
        $pageSetup->setFitToWidth(1);
        $pageSetup->setFitToHeight(0);
        $pageSetup->setRowsToRepeatAtTopByStartAndEnd(1, 4);
        $sheet->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.3)->setRight(0.3);
    }
}
