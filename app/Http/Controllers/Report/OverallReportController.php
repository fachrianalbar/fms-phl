<?php

namespace App\Http\Controllers\Report;

use App\Exports\OverallReportExport;
use App\Http\Controllers\Controller;
use App\Models\Master\Customer;
use App\Models\Master\Fleet;
use App\Models\Master\FleetCompany;
use App\Models\Operational\Order;
use App\Services\Report\OverallReportService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\HTMLParserMode;
use Mpdf\Mpdf;
use Yajra\DataTables\DataTables;

class OverallReportController extends Controller
{
    protected string $title = 'Laporan Keseluruhan';

    protected string $view = 'report.overall.';

    public function __construct(private readonly OverallReportService $service) {}

    public function index()
    {
        $customers = Customer::query()->orderBy('name')->get(['code', 'name']);
        $fleetCompanies = FleetCompany::query()->orderBy('name')->get(['code', 'name', 'type']);
        $plateNumbers = Fleet::query()
            ->whereNotNull('plateNumber')
            ->where('plateNumber', '!=', '')
            ->orderBy('plateNumber')
            ->distinct()
            ->pluck('plateNumber');

        return view($this->view.'index')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('customers', $customers)
            ->with('fleetCompanies', $fleetCompanies)
            ->with('plateNumbers', $plateNumbers);
    }

    public function datatable(Request $request)
    {
        if (! $request->ajax()) {
            abort(404);
        }

        $query = $this->service->filteredQuery($this->extractFilters($request))
            ->orderBy('order.orderDate')
            ->orderBy('order.created_at');

        $search = trim((string) $request->input('search.value', ''));
        $this->service->applySearch($query, $search);

        $rupiah = fn (float $v): string => 'Rp '.number_format($v, 0, ',', '.');
        $statusBadge = function (string $status): string {
            if ($status === '-') {
                return '<span class="text-muted">-</span>';
            }
            $class = $status === 'Lunas' ? 'bg-success-subtle text-success' : 'bg-danger-subtle text-danger';

            return '<span class="badge '.$class.' px-2 py-1" style="border-radius: 6px; font-weight: 600; font-size: 11px;">'.e($status).'</span>';
        };

        $rowsCache = [];
        $invoiceWeightCache = [];
        $getRow = function (Order $order) use (&$rowsCache, &$invoiceWeightCache): array {
            return $rowsCache[$order->id] ??= $this->service->buildRow($order, $invoiceWeightCache);
        };

        return DataTables::of($query)
            ->filter(function () {
                // Global search sudah ditangani eksplisit di atas agar tidak memicu Unknown column pada kolom agregat.
            }, true)
            ->addIndexColumn()
            ->addColumn('order_date', fn (Order $o) => $getRow($o)['order_date'])
            ->addColumn('plate_number', fn (Order $o) => $getRow($o)['plate_number'])
            ->addColumn('customer_name', fn (Order $o) => $getRow($o)['customer_name'])
            ->addColumn('material_name', fn (Order $o) => $getRow($o)['material_name'])
            ->addColumn('origin', fn (Order $o) => $getRow($o)['origin'])
            ->addColumn('destination', fn (Order $o) => $getRow($o)['destination'])
            ->addColumn('fleet_owner', fn (Order $o) => $getRow($o)['fleet_owner'])
            ->addColumn('expedition_name', fn (Order $o) => $getRow($o)['expedition_name'])
            ->addColumn('factory_tonase', fn (Order $o) => rtrim(rtrim(number_format($getRow($o)['factory_tonase'], 2, ',', '.'), '0'), ','))
            ->addColumn('factory_oa', fn (Order $o) => $rupiah($getRow($o)['factory_oa']))
            ->addColumn('factory_on_charge', fn (Order $o) => $rupiah($getRow($o)['factory_on_charge']))
            ->addColumn('factory_amount', fn (Order $o) => $rupiah($getRow($o)['factory_amount']))
            ->addColumn('factory_tax', fn (Order $o) => $rupiah($getRow($o)['factory_tax']))
            ->addColumn('factory_claim', fn (Order $o) => $rupiah($getRow($o)['factory_claim']))
            ->addColumn('factory_total', fn (Order $o) => $rupiah($getRow($o)['factory_total']))
            ->addColumn('factory_invoice_no', fn (Order $o) => $getRow($o)['factory_invoice_no'])
            ->addColumn('factory_dp', fn (Order $o) => $rupiah($getRow($o)['factory_dp']))
            ->addColumn('factory_payment_date', fn (Order $o) => $getRow($o)['factory_payment_date'])
            ->addColumn('factory_status', fn (Order $o) => $statusBadge($getRow($o)['factory_status']))
            ->addColumn('commission_name', fn (Order $o) => $getRow($o)['commission_name'])
            ->addColumn('commission_amount', fn (Order $o) => $rupiah($getRow($o)['commission_amount']))
            ->addColumn('commission_payment_date', fn (Order $o) => $getRow($o)['commission_payment_date'])
            ->addColumn('commission_status', fn (Order $o) => $statusBadge($getRow($o)['commission_status']))
            ->addColumn('vendor_tonase', fn (Order $o) => rtrim(rtrim(number_format($getRow($o)['vendor_tonase'], 2, ',', '.'), '0'), ','))
            ->addColumn('vendor_oa', fn (Order $o) => $rupiah($getRow($o)['vendor_oa']))
            ->addColumn('vendor_on_charge', fn (Order $o) => $rupiah($getRow($o)['vendor_on_charge']))
            ->addColumn('vendor_amount', fn (Order $o) => $rupiah($getRow($o)['vendor_amount']))
            ->addColumn('vendor_tax', fn (Order $o) => $rupiah($getRow($o)['vendor_tax']))
            ->addColumn('vendor_total', fn (Order $o) => $rupiah($getRow($o)['vendor_total']))
            ->addColumn('vendor_return_date', fn (Order $o) => $getRow($o)['vendor_return_date'])
            ->addColumn('vendor_nota_no', fn (Order $o) => $getRow($o)['vendor_nota_no'])
            ->addColumn('vendor_dp', fn (Order $o) => $rupiah($getRow($o)['vendor_dp']))
            ->addColumn('vendor_payment_date', fn (Order $o) => $getRow($o)['vendor_payment_date'])
            ->addColumn('vendor_status', fn (Order $o) => $statusBadge($getRow($o)['vendor_status']))
            ->addColumn('profit', function (Order $o) use ($getRow) {
                $val = $getRow($o)['profit'];
                $class = $val < 0 ? 'text-danger fw-bold' : 'text-success fw-bold';

                return '<span class="'.$class.'">Rp '.number_format($val, 0, ',', '.').'</span>';
            })
            ->addColumn('notes', fn (Order $o) => $getRow($o)['notes'])
            ->rawColumns(['factory_status', 'commission_status', 'vendor_status', 'profit'])
            ->toJson();
    }

    /**
     * Grand total semua kolom angka untuk seluruh data terfilter
     * (dipakai baris total di kaki tabel web).
     */
    public function totals(Request $request)
    {
        $query = $this->service->filteredQuery($this->extractFilters($request));
        $this->service->applySearch($query, trim((string) $request->input('search', '')));

        $invoiceWeightCache = [];
        $rows = $query->get()->map(fn (Order $o) => $this->service->buildRow($o, $invoiceWeightCache));

        return response()->json($this->service->sumRows($rows));
    }

    public function exportExcel(Request $request)
    {
        $search = trim((string) $request->input('search', ''));

        return Excel::download(
            new OverallReportExport($this->extractFilters($request), $search),
            'Laporan-Keseluruhan-'.date('Ymd').'.xlsx'
        );
    }

    public function exportPdf(Request $request)
    {
        $filters = $this->extractFilters($request);
        $search = trim((string) $request->input('search', ''));

        $query = $this->service->filteredQuery($filters);
        $this->service->applySearch($query, $search);

        $invoiceWeightCache = [];
        $rows = $query
            ->orderBy('order.orderDate')
            ->orderBy('order.created_at')
            ->get()
            ->map(fn (Order $o) => $this->service->buildRow($o, $invoiceWeightCache));

        $customerName = $filters['customerCode']
            ? Customer::query()->where('code', $filters['customerCode'])->value('name')
            : null;
        $fleetCompanyName = $filters['fleetCompanyCode']
            ? FleetCompany::query()->where('code', $filters['fleetCompanyCode'])->value('name')
            : null;

        // HTML laporan tanpa filter bisa sangat besar; naikkan batas PCRE agar mPDF tidak 500
        ini_set('pcre.backtrack_limit', '20000000');

        $mpdf = new Mpdf([
            'orientation' => 'L',
            'format' => 'A3',
            'tempDir' => storage_path('app/mpdf-temp'),
        ]);

        $viewData = [
            'totals' => $this->service->sumRows($rows),
            'customerName' => $customerName,
            'fleetCompanyName' => $fleetCompanyName,
            'plateNumber' => $filters['plateNumber'],
            'startDate' => $filters['startDate'],
            'endDate' => $filters['endDate'],
            'factoryStatus' => $filters['factoryStatus'],
            'vendorStatus' => $filters['vendorStatus'],
            'search' => $search,
            'totalRows' => $rows->count(),
        ];

        $mpdf->WriteHTML(
            view($this->view.'report.overall-pdf')->with($viewData)->with('part', 'css')->render(),
            HTMLParserMode::HEADER_CSS
        );

        // Chunk per 200 baris (dengan lebar kolom persentase tetap total 100%)
        // agar penggunaan memori mPDF tetap stabil saat ratusan/ribuan order dan garis kolom tetap sejajar.
        $chunks = $rows->isEmpty() ? collect([collect()]) : $rows->chunk(200);
        $lastChunkIndex = $chunks->count() - 1;

        foreach ($chunks as $i => $chunk) {
            if ($i > 0) {
                $mpdf->AddPage();
            }
            $mpdf->WriteHTML(
                view($this->view.'report.overall-pdf')
                    ->with($viewData)
                    ->with('part', 'chunk')
                    ->with('rows', $chunk)
                    ->with('rowOffset', $i * 200)
                    ->with('showTitle', $i === 0)
                    ->with('withTotals', $i === $lastChunkIndex)
                    ->render(),
                HTMLParserMode::HTML_BODY
            );
        }

        $filename = 'Laporan-Keseluruhan-'.date('Ymd').'.pdf';

        return response($mpdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array{startDate: ?string, endDate: ?string, plateNumber: ?string, customerCode: ?string, fleetCompanyCode: ?string, factoryStatus: ?string, vendorStatus: ?string}
     */
    private function extractFilters(Request $request): array
    {
        return [
            'startDate' => $request->input('startDate') ?: null,
            'endDate' => $request->input('endDate') ?: null,
            'plateNumber' => trim((string) $request->input('plateNumber', '')) ?: null,
            'customerCode' => $request->input('customerCode') ?: null,
            'fleetCompanyCode' => $request->input('fleetCompanyCode') ?: null,
            'factoryStatus' => $request->input('factoryStatus') ?: null,
            'vendorStatus' => $request->input('vendorStatus') ?: null,
        ];
    }
}
