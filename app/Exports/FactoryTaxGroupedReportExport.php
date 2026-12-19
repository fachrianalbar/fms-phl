<?php

namespace App\Exports;

use App\Services\Report\FactoryTaxReportService;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class FactoryTaxGroupedReportExport extends DefaultValueBinder implements FromArray, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithEvents, WithHeadings, WithStyles
{
    use Exportable;

    /**
     * @var array<int, string> peta nomor baris Excel (mulai 2) => 'group' | 'detail' | 'empty' | 'total'
     */
    private array $rowTypes = [];

    private string $lastColumn = 'O';

    /**
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     */
    public function __construct(
        protected string $tab,
        protected array $filters
    ) {
        $this->lastColumn = $this->tab === 'faktur' ? 'O' : 'L';
    }

    public function headings(): array
    {
        if ($this->tab === 'faktur') {
            return [
                'No / Detail',
                'No Faktur Pajak',
                'No Invoice',
                'Tgl / Periode Invoice',
                'Nama Pabrik',
                'NPWP',
                'Tgl Pesanan',
                'Jenis Muatan',
                'Tonase',
                'OA',
                'DPP',
                'DPP Lain',
                'PPN',
                'Tgl Bayar',
                'Status Dokumen',
            ];
        }

        return [
            'No / Detail',
            'No Bukti Potong',
            'Tgl Bukti Potong',
            'No Invoice',
            'Tgl Invoice',
            'Nama Pabrik',
            'NPWP',
            'No Faktur Pajak',
            'Tonase',
            'DPP',
            'Nominal PPh',
            'Status Dokumen',
        ];
    }

    /**
     * @return array<int, array<int, int|float|string>>
     */
    public function array(): array
    {
        $service = app(FactoryTaxReportService::class);
        $groups = $this->tab === 'faktur'
            ? $service->fakturGroupsWithDetails($this->filters)
            : $service->bupotGroupsWithDetails($this->filters);
        $stats = $service->computeStats($groups, $this->tab);

        $rows = [];
        $excelRow = 2;

        if ($groups->isEmpty()) {
            $empty = array_fill(0, $this->tab === 'faktur' ? 15 : 12, '');
            $empty[0] = 'Tidak ada data pajak pabrik sesuai filter.';
            $rows[] = $empty;
            $this->rowTypes[$excelRow++] = 'empty';
        } elseif ($this->tab === 'faktur') {
            foreach ($groups as $gIndex => $group) {
                $statusLabel = $group->has_file ? 'Ada File ('.$group->file_count.')' : 'Belum Upload';
                if ($group->is_multi_party) {
                    $statusLabel .= ' | Multi Pabrik';
                }
                if ($group->out_of_filter_count > 0) {
                    $statusLabel .= ' | +'.$group->out_of_filter_count.' di luar filter';
                }

                $rows[] = [
                    $gIndex + 1,
                    $group->number,
                    $group->invoice_count.' Invoice',
                    $group->invoice_date_range,
                    $group->customer_names,
                    $group->npwps,
                    '',
                    '',
                    (float) $group->total_tonase,
                    '',
                    (float) $group->total_dpp,
                    (float) $group->total_dpp_lain,
                    (float) $group->total_ppn,
                    '',
                    $statusLabel,
                ];
                $this->rowTypes[$excelRow++] = 'group';

                foreach ($group->items as $dIndex => $item) {
                    $rows[] = [
                        '  ↳ '.($dIndex + 1),
                        '',
                        $item['invoice_number'],
                        $item['invoice_date'],
                        $item['customer_name'],
                        $item['npwp'],
                        $item['order_date_range'],
                        $item['materials'],
                        (float) $item['tonase'],
                        (float) $item['oa'],
                        (float) $item['dpp'],
                        (float) $item['dpp_lain'],
                        (float) $item['ppn'],
                        $item['last_payment_date'],
                        $item['file_url'] ? 'Ada File' : '-',
                    ];
                    $this->rowTypes[$excelRow++] = 'detail';
                }
            }
        } else {
            foreach ($groups as $gIndex => $group) {
                $statusLabel = $group->has_file ? 'Ada File ('.$group->file_count.')' : 'Belum Upload';
                if ($group->is_multi_party) {
                    $statusLabel .= ' | Multi Pabrik';
                }
                if ($group->has_legacy) {
                    $statusLabel .= ' | Legacy';
                }
                if ($group->out_of_filter_count > 0) {
                    $statusLabel .= ' | +'.$group->out_of_filter_count.' di luar filter';
                }

                $rows[] = [
                    $gIndex + 1,
                    $group->number,
                    $group->withholding_tax_date,
                    $group->invoice_count.' Invoice',
                    '',
                    $group->customer_names,
                    $group->npwps,
                    '',
                    (float) $group->total_tonase,
                    (float) $group->total_dpp,
                    (float) $group->total_pph,
                    $statusLabel,
                ];
                $this->rowTypes[$excelRow++] = 'group';

                foreach ($group->items as $dIndex => $item) {
                    $invoiceLabel = $item['invoice_number'].($item['source'] === 'legacy' ? ' (Legacy)' : '');
                    $pphValue = $item['pph_from_header'] ? 'Ikut total bupot' : (float) ($item['pph_amount'] ?? 0);

                    $rows[] = [
                        '  ↳ '.($dIndex + 1),
                        '',
                        $item['withholding_tax_date'],
                        $invoiceLabel,
                        $item['invoice_date'],
                        $item['customer_name'],
                        $item['npwp'],
                        $item['tax_invoice_number'],
                        (float) $item['tonase'],
                        (float) $item['dpp'],
                        $pphValue,
                        $item['file_url'] ? 'Ada File' : 'Belum Upload',
                    ];
                    $this->rowTypes[$excelRow++] = 'detail';
                }
            }
        }

        if ($this->tab === 'faktur') {
            $rows[] = [
                'GRAND TOTAL',
                $stats['group_count'].' Grup',
                $stats['item_count'].' Invoice',
                '',
                '',
                '',
                '',
                '',
                (float) $stats['total_tonase'],
                '',
                (float) $stats['total_dpp'],
                (float) $stats['total_dpp_lain'],
                (float) $stats['total_ppn'],
                '',
                $stats['without_file_count'].' Belum Upload',
            ];
        } else {
            $rows[] = [
                'GRAND TOTAL',
                $stats['group_count'].' Grup',
                '',
                $stats['item_count'].' Invoice',
                '',
                '',
                '',
                '',
                (float) $stats['total_tonase'],
                (float) $stats['total_dpp'],
                (float) $stats['total_pph'],
                $stats['without_file_count'].' Belum Upload',
            ];
        }
        $this->rowTypes[$excelRow] = 'total';

        return $rows;
    }

    public function bindValue(Cell $cell, $value): bool
    {
        $stringColumns = $this->tab === 'faktur'
            ? ['B', 'C', 'F']
            : ['B', 'D', 'G', 'H'];

        if (in_array($cell->getColumn(), $stringColumns, true) && $cell->getRow() > 1) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function columnFormats(): array
    {
        if ($this->tab === 'faktur') {
            return [
                'B' => NumberFormat::FORMAT_TEXT,
                'C' => NumberFormat::FORMAT_TEXT,
                'F' => NumberFormat::FORMAT_TEXT,
                'I' => '#,##0.00',
                'J' => '#,##0',
                'K' => '#,##0',
                'L' => '#,##0.00',
                'M' => '#,##0.00',
            ];
        }

        return [
            'B' => NumberFormat::FORMAT_TEXT,
            'D' => NumberFormat::FORMAT_TEXT,
            'G' => NumberFormat::FORMAT_TEXT,
            'H' => NumberFormat::FORMAT_TEXT,
            'I' => '#,##0.00',
            'J' => '#,##0',
            'K' => '#,##0',
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['argb' => 'FF4F46E5'],
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event): void {
                $sheet = $event->sheet->getDelegate();
                $lastRow = max(1, count($this->rowTypes) + 1);

                $sheet->getStyle("A1:{$this->lastColumn}{$lastRow}")->applyFromArray([
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['argb' => 'FFCBD5E1'],
                        ],
                    ],
                ]);

                foreach ($this->rowTypes as $rowNum => $type) {
                    $range = "A{$rowNum}:{$this->lastColumn}{$rowNum}";

                    if ($type === 'group') {
                        $sheet->getStyle($range)->applyFromArray([
                            'font' => ['bold' => true, 'color' => ['argb' => 'FF1E293B']],
                            'fill' => [
                                'fillType' => Fill::FILL_SOLID,
                                'startColor' => ['argb' => 'FFEEF2FF'],
                            ],
                        ]);
                    } elseif ($type === 'detail') {
                        $sheet->getStyle($range)->applyFromArray([
                            'font' => ['color' => ['argb' => 'FF475569']],
                        ]);
                    } elseif ($type === 'empty') {
                        $sheet->mergeCells($range);
                        $sheet->getStyle($range)->applyFromArray([
                            'font' => ['italic' => true, 'color' => ['argb' => 'FF64748B']],
                        ]);
                    } elseif ($type === 'total') {
                        $sheet->getStyle($range)->applyFromArray([
                            'font' => ['bold' => true, 'color' => ['argb' => 'FF0F172A']],
                            'fill' => [
                                'fillType' => Fill::FILL_SOLID,
                                'startColor' => ['argb' => 'FFE2E8F0'],
                            ],
                        ]);
                    }
                }
            },
        ];
    }
}
