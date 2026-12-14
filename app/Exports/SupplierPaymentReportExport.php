<?php

namespace App\Exports;

use Carbon\Carbon;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\Exportable;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/**
 * Export Excel Laporan Pembayaran Supplier: satu sheet per supplier,
 * blok perusahaan armada berdampingan seperti rekap manual staf
 * (Mobil PT Wijaya | Mobil Pribadi | Mobil PT PHL), kolom
 * PO - Tanggal - Plat Mobil - Harga, total per blok di bawahnya.
 */
class SupplierPaymentReportExport implements WithMultipleSheets
{
    use Exportable;

    public function __construct(
        private readonly Collection $grouped,
        private readonly array $filters,
    ) {}

    public function sheets(): array
    {
        if ($this->grouped->isEmpty()) {
            return [new SupplierPaymentSheet(null, $this->filters)];
        }

        return $this->grouped
            ->map(fn (array $supplier) => new SupplierPaymentSheet($supplier, $this->filters))
            ->all();
    }
}

class SupplierPaymentSheet implements FromArray, ShouldAutoSize, WithEvents, WithTitle
{
    /** Kolom awal tiap blok (A, F, K, P) — blok selebar 4 kolom + 1 kolom jarak. */
    private const BLOCK_STARTS = [1, 6, 11, 16];

    public function __construct(
        private readonly ?array $supplier,
        private readonly array $filters,
    ) {}

    public function title(): string
    {
        $name = $this->supplier['supplierName'] ?? 'Pembayaran Supplier';
        $title = preg_replace('/[\\\\\/\?\*\[\]:]/', '-', $name);

        return mb_substr(trim($title), 0, 31) ?: 'Supplier';
    }

    public function array(): array
    {
        $supplierName = $this->supplier['supplierName'] ?? '-';
        $blocks = $this->supplier['blocks'] ?? collect();
        $maxRows = max(1, (int) $blocks->max(fn (array $b) => $b['rows']->count()));

        $sheet = [];
        $bankLine = null;
        if (! empty($this->supplier['supplierBankAccountNumber'])) {
            $bankLine = 'Bayar ke: '.trim(($this->supplier['supplierBankName'] ?? '').' '.$this->supplier['supplierBankAccountNumber']
                .(! empty($this->supplier['supplierBankAccountName']) ? ' a.n. '.$this->supplier['supplierBankAccountName'] : ''));
        }

        // Baris 1-4: judul per blok
        foreach ([0, 1, 2, 3] as $headerRow) {
            $row = array_fill(0, 20, null);
            foreach ($blocks->values() as $i => $block) {
                $col = self::BLOCK_STARTS[$i] - 1;
                $row[$col] = match ($headerRow) {
                    0 => 'Tagihan',
                    1 => $supplierName,
                    2 => $block['label'],
                    3 => $i === 0 ? $bankLine : null,
                    default => null,
                };
            }
            $sheet[] = $row;
        }
        // Baris 5: header kolom
        $row = array_fill(0, 20, null);
        foreach ($blocks->values() as $i => $block) {
            $col = self::BLOCK_STARTS[$i] - 1;
            $row[$col] = 'PO';
            $row[$col + 1] = 'Tanggal';
            $row[$col + 2] = 'Plat mobil';
            $row[$col + 3] = 'Harga';
        }
        $sheet[] = $row;

        // Baris data
        for ($r = 0; $r < $maxRows; $r++) {
            $row = array_fill(0, 20, null);
            foreach ($blocks->values() as $i => $block) {
                $item = $block['rows']->get($r);
                if (! $item) {
                    continue;
                }
                $col = self::BLOCK_STARTS[$i] - 1;
                $row[$col] = $item->poCodes ?: '-';
                $row[$col + 1] = Carbon::parse($item->date)->format('d/m/Y');
                $row[$col + 2] = $item->plateNumber;
                $row[$col + 3] = (float) $item->amount;
            }
            $sheet[] = $row;
        }

        // Baris TOTAL + status
        $totalRow = array_fill(0, 20, null);
        $statusRow = array_fill(0, 20, null);
        foreach ($blocks->values() as $i => $block) {
            $col = self::BLOCK_STARTS[$i] - 1;
            $totalRow[$col] = 'TOTAL';
            $totalRow[$col + 3] = (float) $block['total'];
            $statusRow[$col] = $block['rows']->isEmpty()
                ? '-'
                : ($block['allPaid'] ? 'LUNAS' : 'Belum lunas');
        }
        $sheet[] = $totalRow;
        $sheet[] = $statusRow;

        return $sheet;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $blocks = $this->supplier['blocks'] ?? collect();
                $maxRows = max(1, (int) $blocks->max(fn (array $b) => $b['rows']->count()));
                $lastRow = 5 + $maxRows + 2;

                foreach ($blocks->values() as $i => $block) {
                    $start = self::BLOCK_STARTS[$i];
                    $startLetter = chr(64 + $start);
                    $endLetter = chr(64 + $start + 3);

                    foreach ([1, 2, 3] as $headerRow) {
                        $sheet->mergeCells("{$startLetter}{$headerRow}:{$endLetter}{$headerRow}");
                        $sheet->getStyle("{$startLetter}{$headerRow}")->getFont()->setBold(true);
                        $sheet->getStyle("{$startLetter}{$headerRow}")->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    }
                    $sheet->getStyle("{$startLetter}5:{$endLetter}5")->getFont()->setBold(true);
                    $sheet->getStyle("{$startLetter}5:{$endLetter}5")->getFill()
                        ->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E2E8F0');

                    $totalRow = 5 + $maxRows + 1;
                    $sheet->mergeCells("{$startLetter}{$totalRow}:".chr(64 + $start + 2)."{$totalRow}");
                    $sheet->getStyle("{$startLetter}{$totalRow}:{$endLetter}{$totalRow}")->getFont()->setBold(true);
                    $sheet->getStyle("{$startLetter}".($totalRow + 1))->getFont()->setBold(true);

                    $sheet->getStyle("{$startLetter}1:{$endLetter}{$lastRow}")->getBorders()
                        ->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
                    $sheet->getStyle("{$endLetter}6:{$endLetter}{$totalRow}")
                        ->getNumberFormat()->setFormatCode('#,##0');
                }
            },
        ];
    }
}
