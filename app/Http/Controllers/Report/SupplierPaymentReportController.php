<?php

namespace App\Http\Controllers\Report;

use App\Exports\SupplierPaymentReportExport;
use App\Http\Controllers\Controller;
use App\Models\Inventory\Supplier;
use App\Services\Report\MaintenancePaymentStatusService;
use App\Services\Report\SupplierPaymentReportService;
use Illuminate\Http\Request;
use Mpdf\Mpdf;
use Maatwebsite\Excel\Facades\Excel;

class SupplierPaymentReportController extends Controller
{
    protected $title = 'Laporan Pembayaran Supplier';

    protected $view = 'report.supplier-payment.';

    public function __construct(private readonly SupplierPaymentReportService $service) {}

    public function index(Request $request)
    {
        $filters = $this->filters($request);
        $suppliers = Supplier::query()->whereNull('deleted_at')->orderBy('name')->get(['code', 'name']);
        $grouped = $this->service->grouped($filters);

        return view($this->view.'index')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('suppliers', $suppliers)
            ->with('filters', $filters)
            ->with('grouped', $grouped)
            ->with('statusLabels', MaintenancePaymentStatusService::STATUS_LABELS)
            ->with('grandTotal', (float) $grouped->sum('total'));
    }

    public function excel(Request $request)
    {
        $filters = $this->filters($request);
        $grouped = $this->service->grouped($filters);

        $suffix = $filters['supplierCode'] ?: 'semua-supplier';
        $period = $filters['startDate'] || $filters['endDate'] ? ($filters['startDate'] ?: 'awal').'-'.($filters['endDate'] ?: 'akhir') : 'semua-periode';
        $fileName = 'laporan-pembayaran-supplier-'.$suffix.'-'.$period.'.xlsx';

        return Excel::download(new SupplierPaymentReportExport($grouped, $filters), $fileName);
    }


    public function pdf(Request $request)
    {
        $filters = $this->filters($request);
        $grouped = $this->service->grouped($filters);

        $mpdf = new Mpdf([
            'orientation' => 'L',
            'format' => 'A4',
            'tempDir' => storage_path('app/mpdf-temp'),
            'margin_left' => 8,
            'margin_right' => 8,
            'margin_top' => 10,
            'margin_bottom' => 10,
        ]);
        $mpdf->SetFooter('Laporan Pembayaran Supplier — halaman {PAGENO} dari {nbpg}');

        $period = $filters['startDate'] || $filters['endDate']
            ? 'Periode: '.($filters['startDate'] ? date('d/m/Y', strtotime($filters['startDate'])) : 'awal')
                .' s.d. '.($filters['endDate'] ? date('d/m/Y', strtotime($filters['endDate'])) : 'akhir')
            : 'Semua periode';

        $mpdf->WriteHTML($this->pdfHead($period, $grouped));

        foreach ($grouped as $index => $supplier) {
            if ($index > 0) {
                $mpdf->AddPage();
            }
            $mpdf->WriteHTML($this->pdfSupplierHead($supplier));

            // Baris disejajarkan antar blok seperti Excel, ditulis per potongan
            // agar mPDF tidak kehabisan memori pada supplier besar.
            $blocks = collect($supplier["blocks"])->values()->all();
            $maxRows = max(array_map(fn ($b) => $b['rows']->count(), $blocks));
            foreach (array_chunk(range(0, max($maxRows - 1, 0)), 120) as $chunk) {
                $mpdf->WriteHTML($this->pdfChunk($blocks, $chunk));
            }
            $mpdf->WriteHTML($this->pdfSupplierTotal($blocks));
        }

        if ($grouped->isEmpty()) {
            $mpdf->WriteHTML('<p style="text-align:center;color:#666">Tidak ada tagihan supplier pada filter ini.</p>');
        }

        $suffix = $filters['supplierCode'] ?: 'semua-supplier';
        $filename = 'laporan-pembayaran-supplier-'.$suffix.'.pdf';

        return response($mpdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    private function pdfHead(string $period, $grouped): string
    {
        $rows = '';
        foreach ($grouped as $supplier) {
            $rows .= '<tr><td>'.e($supplier['supplierName']).'</td>'
                .'<td class="r">'.number_format($supplier['rowCount'], 0, ',', '.').'</td>'
                .'<td class="r">'.number_format($supplier['statusTotals']['lunas']['amount'] ?? 0, 0, ',', '.').'</td>'
                .'<td class="r">'.number_format($supplier['statusTotals']['belum']['amount'] ?? 0, 0, ',', '.').'</td>'
                .'<td class="r">'.number_format($supplier['statusTotals']['none']['amount'] ?? 0, 0, ',', '.').'</td>'
                .'<td class="r b">'.number_format($supplier['total'], 0, ',', '.').'</td></tr>';
        }
        $grand = number_format($grouped->sum('total'), 0, ',', '.');
        $totalRows = number_format($grouped->sum('rowCount'), 0, ',', '.');

        return '<style>
            body { font-family: sans-serif; font-size: 9px; color: #222; }
            h1 { font-size: 16px; margin: 0 0 2px; }
            h2 { font-size: 13px; margin: 0 0 2px; }
            .muted { color: #666; }
            table { border-collapse: collapse; width: 100%; }
            th, td { border: 0.5px solid #ccc; padding: 2.5px 4px; }
            th { background: #eef2f7; }
            .r { text-align: right; } .c { text-align: center; } .b { font-weight: bold; }
            .block-head { background: #eef2f7; font-weight: bold; text-align: center; font-size: 10px; }
            .dot-lunas { color: #198754; } .dot-belum { color: #f59e0b; } .dot-none { color: #adb5bd; }
        </style>
        <h1>Laporan Pembayaran Supplier</h1>
        <div class="muted">'.e($period).' &middot; Dicetak '.date('d/m/Y H:i').'</div>
        <p><span class="dot-lunas">&#9679;</span> Lunas &nbsp;
           <span class="dot-belum">&#9679;</span> Belum lunas &nbsp;
           <span class="dot-none">&#9679;</span> Tanpa PO</p>
        <table>
            <tr><th>Supplier</th><th class="r">Baris</th><th class="r">Lunas</th>
                <th class="r">Belum</th><th class="r">Tanpa PO</th><th class="r">Total Tagihan</th></tr>'
            .$rows
            .'<tr class="b"><td>Grand Total</td><td class="r">'.$totalRows.'</td><td colspan="3"></td>'
            .'<td class="r">Rp'.$grand.'</td></tr>
        </table>';
    }

    private function pdfSupplierHead(array $supplier): string
    {
        $badges = '';
        foreach (MaintenancePaymentStatusService::STATUS_LABELS as $value => $label) {
            if (isset($supplier['statusTotals'][$value])) {
                $badges .= e($label).': Rp'.number_format($supplier['statusTotals'][$value]['amount'], 0, ',', '.').' &nbsp; ';
            }
        }

        $bankLine = '';
        if (! empty($supplier['supplierBankAccountNumber'])) {
            $bankLine = '<div class="bank">Bayar ke: '.e(trim(($supplier['supplierBankName'] ?? '').' '.$supplier['supplierBankAccountNumber']
                .(! empty($supplier['supplierBankAccountName']) ? ' a.n. '.$supplier['supplierBankAccountName'] : ''))).'</div>';
        }

        return '<h2>Tagihan '.e($supplier['supplierName']).' ('.$supplier['rowCount'].' baris)</h2>'.$bankLine
            .'<div class="muted">'.$badges.'<b>Total: Rp'.number_format($supplier['total'], 0, ',', '.').'</b></div><br>';
    }

    private function pdfChunk(array $blocks, array $indexes): string
    {
        $head = '<tr>';
        foreach ($blocks as $block) {
            $head .= '<td colspan="4" class="block-head">'.e($block['label']).' ('.$block['rows']->count().' baris)</td>';
        }
        $head .= '</tr><tr>';
        foreach ($blocks as $block) {
            $head .= '<th>PO</th><th>Tanggal</th><th>Plat mobil</th><th class="r">Harga</th>';
        }
        $head .= '</tr>';

        $body = '';
        foreach ($indexes as $i) {
            $body .= '<tr>';
            foreach ($blocks as $block) {
                $row = $block['rows'][$i] ?? null;
                if ($row === null) {
                    $body .= '<td colspan="4"></td>';
                    continue;
                }
                $body .= '<td><span class="dot-'.$row->paymentStatus.'">&#9679;</span> '.e($row->poCodes ?: '-').'</td>'
                    .'<td>'.date('d/m/Y', strtotime($row->date)).'</td>'
                    .'<td><b>'.e($row->plateNumber).'</b></td>'
                    .'<td class="r">'.number_format($row->amount, 0, ',', '.').'</td>';
            }
            $body .= '</tr>';
        }

        return '<table>'.$head.$body.'</table>';
    }

    private function pdfSupplierTotal(array $blocks): string
    {
        $cells = '';
        foreach ($blocks as $block) {
            $lunas = $block['allPaid'] ? ' <span class="dot-lunas">LUNAS</span>' : '';
            $cells .= '<td colspan="3" class="c b">TOTAL'.$lunas.'</td>'
                .'<td class="r b">'.number_format($block['total'], 0, ',', '.').'</td>';
        }

        return '<table><tr>'.$cells.'</tr></table>';
    }

    private function filters(Request $request): array
    {
        // Default tanpa filter tanggal: semua data tampil.
        $start = $request->input('startDate') ?: null;
        $end = $request->input('endDate') ?: null;
        $status = $request->input('status');
        if (! in_array($status, array_keys(MaintenancePaymentStatusService::STATUS_LABELS), true)) {
            $status = null;
        }

        return [
            'supplierCode' => $request->input('supplierCode') ?: null,
            'startDate' => $start,
            'endDate' => $end,
            'status' => $status,
        ];
    }
}
