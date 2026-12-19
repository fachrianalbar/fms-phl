<?php

namespace App\Http\Controllers\Report;

use App\Exports\FactoryTaxGroupedReportExport;
use App\Http\Controllers\Controller;
use App\Models\Master\Customer;
use App\Services\Report\FactoryTaxReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;
use Yajra\DataTables\DataTables;

class FactoryTaxReportController extends Controller
{
    protected string $title = 'Laporan Pajak Pabrik';

    protected string $view = 'report.factory-tax-report.';

    public function __construct(private readonly FactoryTaxReportService $service) {}

    public function index()
    {
        $customers = Customer::query()
            ->orderBy('name')
            ->get(['code', 'name']);

        return view($this->view.'index')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('customers', $customers);
    }

    public function datatableFaktur(Request $request): JsonResponse
    {
        if (! $request->ajax()) {
            abort(404);
        }

        $filters = $this->extractFilters($request);
        $search = trim((string) $request->input('search.value', ''));
        $groups = $this->service->fakturGroups($filters, $search);
        $stats = $this->service->computeStats($groups, 'faktur');

        return DataTables::of($groups)
            ->filter(fn () => null, false)
            ->addIndexColumn()
            ->addColumn('expand', fn ($row): string => $this->renderExpandButton($row->number, 'faktur'))
            ->editColumn('tax_invoice_number', fn ($row): string => $this->renderGroupNumberCell($row, false))
            ->editColumn('customer_names', fn ($row): string => e($row->customer_names ?: '-'))
            ->editColumn('npwps', fn ($row): string => e($row->npwps ?: '-'))
            ->editColumn('invoice_date_range', fn ($row): string => e($row->invoice_date_range ?: '-'))
            ->editColumn('invoice_count', fn ($row): string => '<span class="badge bg-primary-subtle text-primary px-2 py-1">'.(int) $row->invoice_count.' Invoice</span>')
            ->editColumn('total_tonase', fn ($row): string => number_format((float) $row->total_tonase, 2, ',', '.'))
            ->editColumn('total_dpp', fn ($row): string => 'Rp '.number_format((float) $row->total_dpp, 0, ',', '.'))
            ->editColumn('total_dpp_lain', fn ($row): string => 'Rp '.number_format((float) $row->total_dpp_lain, 0, ',', '.'))
            ->editColumn('total_ppn', fn ($row): string => 'Rp '.number_format((float) $row->total_ppn, 0, ',', '.'))
            ->addColumn('file_column', fn ($row): string => $this->renderFileColumn($row))
            ->with(['stats' => $stats])
            ->rawColumns(['expand', 'tax_invoice_number', 'invoice_count', 'file_column'])
            ->toJson();
    }

    public function datatableBupot(Request $request): JsonResponse
    {
        if (! $request->ajax()) {
            abort(404);
        }

        $filters = $this->extractFilters($request);
        $search = trim((string) $request->input('search.value', ''));
        $groups = $this->service->bupotGroups($filters, $search);
        $stats = $this->service->computeStats($groups, 'bupot');

        return DataTables::of($groups)
            ->filter(fn () => null, false)
            ->addIndexColumn()
            ->addColumn('expand', fn ($row): string => $this->renderExpandButton($row->number, 'bupot'))
            ->editColumn('withholding_tax_number', fn ($row): string => $this->renderGroupNumberCell($row, true))
            ->editColumn('withholding_tax_date', fn ($row): string => e($row->withholding_tax_date ?: '-'))
            ->editColumn('customer_names', fn ($row): string => e($row->customer_names ?: '-'))
            ->editColumn('npwps', fn ($row): string => e($row->npwps ?: '-'))
            ->editColumn('invoice_count', fn ($row): string => '<span class="badge bg-primary-subtle text-primary px-2 py-1">'.(int) $row->invoice_count.' Invoice</span>')
            ->editColumn('total_dpp', fn ($row): string => 'Rp '.number_format((float) $row->total_dpp, 0, ',', '.'))
            ->editColumn('total_pph', fn ($row): string => 'Rp '.number_format((float) $row->total_pph, 0, ',', '.'))
            ->addColumn('file_column', fn ($row): string => $this->renderFileColumn($row))
            ->with(['stats' => $stats])
            ->rawColumns(['expand', 'withholding_tax_number', 'invoice_count', 'file_column'])
            ->toJson();
    }

    public function detail(Request $request, string $tab): JsonResponse
    {
        $number = trim((string) $request->query('number', ''));
        if ($number === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Parameter number wajib diisi.',
            ], 422);
        }

        $filters = $this->extractFilters($request);
        $detail = $tab === 'faktur'
            ? $this->service->fakturDetail($number, $filters)
            : $this->service->bupotDetail($number, $filters);

        if ($detail === null) {
            return response()->json([
                'status' => 'error',
                'message' => 'Data grup pajak tidak ditemukan.',
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $detail,
        ]);
    }

    public function exportExcel(Request $request, string $tab)
    {
        $filters = $this->extractFilters($request);
        $label = $tab === 'faktur' ? 'Faktur' : 'Bukti-Potong';

        return Excel::download(
            new FactoryTaxGroupedReportExport($tab, $filters),
            'Laporan-Pajak-Pabrik-'.$label.'-'.date('Ymd').'.xlsx'
        );
    }

    public function exportPdf(Request $request, string $tab)
    {
        $filters = $this->extractFilters($request);
        /** @var Collection<int, object> $groups */
        $groups = $tab === 'faktur'
            ? $this->service->fakturGroupsWithDetails($filters)
            : $this->service->bupotGroupsWithDetails($filters);
        $stats = $this->service->computeStats($groups, $tab);

        $customerName = $filters['customerCode']
            ? Customer::query()->where('code', $filters['customerCode'])->value('name')
            : null;

        $mpdf = new Mpdf([
            'orientation' => 'L',
            'format' => [215, 330],
            'tempDir' => storage_path('app/mpdf-temp'),
        ]);

        $mpdf->WriteHTML(
            view($this->view.'pdf.'.$tab)
                ->with('groups', $groups)
                ->with('stats', $stats)
                ->with('customerName', $customerName)
                ->with('fileStatus', $filters['fileStatus'])
                ->with('startDate', $filters['startDate'])
                ->with('endDate', $filters['endDate'])
                ->render()
        );

        $label = $tab === 'faktur' ? 'Faktur' : 'Bukti-Potong';
        $filename = 'Laporan-Pajak-Pabrik-'.$label.'-'.date('Ymd').'.pdf';

        return response($mpdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}
     */
    private function extractFilters(Request $request): array
    {
        return [
            'customerCode' => $request->input('customerCode') ?: null,
            'fileStatus' => $request->input('fileStatus') ?: null,
            'startDate' => $request->input('startDate') ?: null,
            'endDate' => $request->input('endDate') ?: null,
        ];
    }

    private function renderExpandButton(string $number, string $tab): string
    {
        return '<button type="button" class="btn-expand-group" data-number="'.e($number).'" data-tab="'.e($tab).'" aria-label="Tampilkan detail" title="Lihat rincian invoice">'
            .'<i class="mdi mdi-plus"></i>'
            .'</button>';
    }

    private function renderGroupNumberCell(object $row, bool $isBupot): string
    {
        $badges = [];
        if ($row->is_multi_party) {
            $badges[] = '<span class="badge bg-warning-subtle text-warning px-2 py-0">Multi Pabrik</span>';
        }
        if ($row->is_multi_file) {
            $badges[] = '<span class="badge bg-info-subtle text-info px-2 py-0">Multi File</span>';
        }
        if ($isBupot && ! empty($row->has_legacy)) {
            $badges[] = '<span class="badge bg-secondary-subtle text-secondary px-2 py-0">Legacy</span>';
        }
        if ((int) $row->out_of_filter_count > 0) {
            $badges[] = '<span class="badge bg-light text-muted border px-2 py-0" title="Ada invoice lain bernomor sama di luar filter aktif">+'.(int) $row->out_of_filter_count.' di luar filter</span>';
        }

        $html = '<div class="font-monospace fw-semibold">'.e($row->number).'</div>';
        if ($badges !== []) {
            $html .= '<div class="d-flex flex-wrap gap-1 mt-1">'.implode('', $badges).'</div>';
        }

        return $html;
    }

    private function renderFileColumn(object $row): string
    {
        if (! $row->has_file) {
            return '<span class="badge bg-danger-subtle text-danger px-2 py-1">Belum Upload</span>';
        }

        $links = [];
        foreach ($row->files as $index => $file) {
            $label = count($row->files) > 1 ? 'File '.($index + 1) : 'Lihat PDF';
            $links[] = '<a href="'.e($file['url']).'" target="_blank" rel="noopener" class="btn btn-sm bg-danger-subtle text-danger py-0 px-2 d-inline-flex align-items-center gap-1" title="'.e($file['file_name']).'">'
                .'<i class="mdi mdi-file-pdf-box"></i><span>'.e($label).'</span></a>';
        }

        return '<div class="d-flex flex-column align-items-center gap-1">'
            .'<span class="badge bg-success-subtle text-success px-2 py-1">Ada File ('.(int) $row->file_count.')</span>'
            .'<div class="d-flex flex-wrap justify-content-center gap-1">'.implode('', $links).'</div>'
            .'</div>';
    }
}
