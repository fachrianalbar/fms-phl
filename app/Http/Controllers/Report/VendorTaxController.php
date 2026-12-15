<?php

namespace App\Http\Controllers\Report;

use App\Exports\VendorTaxReportExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Report\SaveVendorTaxDeductionRequest;
use App\Http\Requests\Report\UpdateVendorTaxRequest;
use App\Models\Finance\VendorTaxDeduction;
use App\Models\Finance\VendorTaxDeductionDetail;
use App\Services\Finance\VendorTaxDeductionService;
use App\Models\Finance\VendorPayment;
use App\Models\Master\FleetCompany;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;
use Yajra\DataTables\DataTables;

class VendorTaxController extends Controller
{
    public const NOTA_DATE_EXPR = 'COALESCE(vendor_payment.date, DATE(vendor_payment.created_at))';

    public const NOTA_NUMBER_EXPR = "COALESCE(NULLIF(vendor_payment.nota_number, ''), vendor_payment.code)";

    public const OA_EXPR = 'CASE WHEN COALESCE(order.vendorPriceSingle, 0) > 0 THEN order.vendorPriceSingle ELSE COALESCE(order.personalVendorPriceSingle, 0) END';

    protected string $title = 'Potongan Pajak Vendor';

    protected string $view = 'report.vendor-tax.';

    public function index()
    {
        $vendors = FleetCompany::query()->orderBy('name')->get(['code', 'name', 'type']);

        return view($this->view.'index')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('vendors', $vendors);
    }

    public function datatable(Request $request)
    {
        if (! $request->ajax()) {
            abort(404);
        }

        $query = $this->filteredQuery($this->extractFilters($request));

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('action', function ($row) {
                $hasFaktur = filled($row->tax_invoice_number);
                $hasBupot = filled($row->withholding_tax_number);
                $fakturClass = $hasFaktur ? 'bg-success-subtle text-success' : 'bg-primary-subtle text-primary';
                $bupotClass = $hasBupot ? 'bg-success-subtle text-success' : 'bg-warning-subtle text-warning';
                $fakturTitle = $hasFaktur ? 'Edit Faktur Pajak' : 'Input Faktur Pajak';
                $bupotTitle = $hasBupot ? 'Edit Bukti Potong' : 'Input Bukti Potong';
                $amountFormatted = $row->withholding_tax_amount !== null
                    ? number_format((float) $row->withholding_tax_amount, 0, ',', '.')
                    : '';
                $taxDate = $row->withholding_tax_date
                    ? Carbon::parse($row->withholding_tax_date)->format('Y-m-d')
                    : '';

                $pdfButton = '';
                if (! empty($row->tax_deduction_id) && ! empty($row->tax_file_name)) {
                    $pdfButton = '<a href="'.e(route('report.vendor-tax-deduction.file', $row->tax_deduction_id)).'" target="_blank" class="btn btn-icon btn-sm bg-danger-subtle text-danger ms-1" data-bs-toggle="tooltip" title="Lihat PDF Bukti Potong"><i class="mdi mdi-file-pdf-box fs-14"></i></a>';
                }

                $fakturButton = '<button type="button" class="btn btn-icon btn-sm '.$fakturClass.' btn-input-faktur"'
                    .' data-id="'.e($row->id).'"'
                    .' data-nota="'.e($row->notaNumber).'"'
                    .' data-vendor="'.e($row->vendorName ?: '-').'"'
                    .' data-tax-invoice="'.e($row->tax_invoice_number ?? '').'"'
                    .' data-tax-file="'.e($row->tax_invoice_file_name ?? '').'"'
                    .' data-tax-file-url="'.e($row->tax_invoice_file_name ? route('report.vendor-tax.faktur-file', $row->id) : '').'"'
                    .' data-bs-toggle="tooltip" title="'.$fakturTitle.'">'
                    .'<i class="mdi mdi-file-document-outline fs-14"></i>'
                    .'</button>';

                return $fakturButton.'<button type="button" class="btn btn-icon btn-sm '.$bupotClass.' btn-input-tax ms-1"'
                    .' data-id="'.e($row->id).'"'
                    .' data-nota="'.e($row->notaNumber).'"'
                    .' data-vendor="'.e($row->vendorName ?: '-').'"'
                    .' data-dpp="'.e('Rp '.number_format((float) $row->dpp, 0, ',', '.')).'"'
                    .' data-withholding-number="'.e($row->withholding_tax_number ?? '').'"'
                    .' data-withholding-amount="'.e($amountFormatted).'"'
                    .' data-withholding-date="'.e($taxDate).'"'
                    .' data-bs-toggle="tooltip" title="'.$bupotTitle.'">'
                    .'<i class="mdi mdi-receipt-text-outline fs-14"></i>'
                    .'</button>'.$pdfButton;
            })
            ->editColumn('notaDate', fn ($row) => $row->notaDate ? Carbon::parse($row->notaDate)->format('d-m-Y') : '-')
            ->editColumn('npwp', fn ($row) => $row->npwp ?: '-')
            ->editColumn('vendorName', fn ($row) => $row->vendorName ?: '-')
            ->editColumn('orderDate', fn ($row) => $row->orderDate ? Carbon::parse($row->orderDate)->format('d-m-Y') : '-')
            ->editColumn('materialName', fn ($row) => $row->materialName ?: '-')
            ->editColumn('vendorAddress', fn ($row) => $row->vendorAddress ?: '-')
            ->editColumn('notaNumber', fn ($row) => $row->notaNumber ?: '-')
            ->editColumn('tonase', fn ($row) => number_format((float) $row->tonase, 2, ',', '.'))
            ->editColumn('oa', fn ($row) => 'Rp '.number_format((float) $row->oa, 0, ',', '.'))
            ->editColumn('dpp', fn ($row) => 'Rp '.number_format((float) $row->dpp, 0, ',', '.'))
            ->editColumn('tax_invoice_number', function ($row) {
                if (! $row->tax_invoice_number) {
                    return '-';
                }
                if (! empty($row->tax_invoice_file_name)) {
                    return '<a href="'.e(route('report.vendor-tax.faktur-file', $row->id)).'" target="_blank" title="Lihat PDF Faktur Pajak">'.e($row->tax_invoice_number).' <i class="mdi mdi-file-pdf-box text-danger"></i></a>';
                }

                return e($row->tax_invoice_number);
            })
            ->editColumn('lastPaymentDate', fn ($row) => $row->lastPaymentDate ? Carbon::parse($row->lastPaymentDate)->format('d-m-Y') : '-')
            ->editColumn('withholding_tax_number', fn ($row) => $row->withholding_tax_number ?: '-')
            ->editColumn('withholding_tax_amount', fn ($row) => $row->withholding_tax_amount !== null ? 'Rp '.number_format((float) $row->withholding_tax_amount, 0, ',', '.') : '-')
            ->editColumn('withholding_tax_date', fn ($row) => $row->withholding_tax_date ? Carbon::parse($row->withholding_tax_date)->format('d-m-Y') : '-')
            ->filterColumn('notaDate', fn (Builder $q, $k) => $this->filterDate($q, self::NOTA_DATE_EXPR, $k))
            ->filterColumn('npwp', fn (Builder $q, $k) => $q->where('fleet_company.npwp', 'like', "%{$k}%"))
            ->filterColumn('vendorName', fn (Builder $q, $k) => $q->where('fleet_company.name', 'like', "%{$k}%"))
            ->filterColumn('orderDate', fn (Builder $q, $k) => $this->filterDate($q, 'order.orderDate', $k))
            ->filterColumn('materialName', fn (Builder $q, $k) => $q->where('material.name', 'like', "%{$k}%"))
            ->filterColumn('vendorAddress', fn (Builder $q, $k) => $q->where('fleet_company.address', 'like', "%{$k}%"))
            ->filterColumn('notaNumber', fn (Builder $q, $k) => $q->whereRaw(self::NOTA_NUMBER_EXPR.' LIKE ?', ["%{$k}%"]))
            ->filterColumn('tonase', fn (Builder $q, $k) => $this->filterNumeric($q, 'COALESCE(order.qty, 0)', $k))
            ->filterColumn('oa', fn (Builder $q, $k) => $this->filterNumeric($q, self::OA_EXPR, $k))
            ->filterColumn('dpp', fn (Builder $q, $k) => $this->filterNumeric($q, 'COALESCE(vendor_payment.amount, 0)', $k))
            ->filterColumn('tax_invoice_number', fn (Builder $q, $k) => $q->where('vendor_payment.tax_invoice_number', 'like', "%{$k}%"))
            ->filterColumn('lastPaymentDate', fn (Builder $q, $k) => $this->filterDate($q, 'vph.lastPaymentDate', $k))
            ->filterColumn('withholding_tax_number', fn (Builder $q, $k) => $q->whereRaw('COALESCE(vp_tax.withholding_tax_number, vendor_payment.withholding_tax_number) LIKE ?', ["%{$k}%"]))
            ->filterColumn('withholding_tax_amount', fn (Builder $q, $k) => $this->filterNumeric($q, 'COALESCE(vp_tax.withholding_tax_amount, vendor_payment.withholding_tax_amount, 0)', $k))
            ->filterColumn('withholding_tax_date', fn (Builder $q, $k) => $this->filterDate($q, 'COALESCE(vp_tax.withholding_tax_date, vendor_payment.withholding_tax_date)', $k))
            ->orderColumn('notaDate', 'notaDate $1')
            ->orderColumn('npwp', 'fleet_company.npwp $1')
            ->orderColumn('vendorName', 'fleet_company.name $1')
            ->orderColumn('orderDate', 'order.orderDate $1')
            ->orderColumn('materialName', 'material.name $1')
            ->orderColumn('vendorAddress', 'fleet_company.address $1')
            ->orderColumn('notaNumber', 'notaNumber $1')
            ->orderColumn('tonase', 'order.qty $1')
            ->orderColumn('oa', 'oa $1')
            ->orderColumn('dpp', 'vendor_payment.amount $1')
            ->orderColumn('tax_invoice_number', 'vendor_payment.tax_invoice_number $1')
            ->orderColumn('lastPaymentDate', 'vph.lastPaymentDate $1')
            ->orderColumn('withholding_tax_number', 'withholding_tax_number $1')
            ->orderColumn('withholding_tax_amount', 'withholding_tax_amount $1')
            ->orderColumn('withholding_tax_date', 'withholding_tax_date $1')
            ->rawColumns(['action', 'tax_invoice_number'])
            ->toJson();
    }

    public function updateTaxInfo(UpdateVendorTaxRequest $request, string $id): JsonResponse
    {
        $vendorPayment = VendorPayment::query()
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->firstOrFail();

        $data = $request->validated();
        unset($data['file']);

        if ($request->hasFile('file')) {
            if ($vendorPayment->tax_invoice_file_name) {
                Storage::disk('public')->delete('vendor-tax-invoice/'.$vendorPayment->tax_invoice_file_name);
            }
            $file = $request->file('file');
            $fileName = $vendorPayment->id.'-'.now()->format('YmdHis').'.'.$file->getClientOriginalExtension();
            $file->storeAs('vendor-tax-invoice', $fileName, 'public');
            $data['tax_invoice_file_name'] = $fileName;
        }

        $vendorPayment->update($data);

        return response()->json([
            'status' => 'success',
            'message' => 'Data pajak vendor berhasil disimpan.',
            'data' => [
                'id' => $vendorPayment->id,
                'tax_invoice_number' => $vendorPayment->tax_invoice_number,
                'tax_invoice_file_name' => $vendorPayment->tax_invoice_file_name,
                'withholding_tax_number' => $vendorPayment->withholding_tax_number,
                'withholding_tax_amount' => $vendorPayment->withholding_tax_amount,
                'withholding_tax_date' => $vendorPayment->withholding_tax_date?->format('Y-m-d'),
            ],
        ]);
    }

    /**
     * Kode perusahaan armada (vendor) dari satu pembayaran vendor.
     */
    private function fleetCompanyCodeFor(VendorPayment $payment): ?string
    {
        return DB::table('vendor_payment')
            ->join('order', function (JoinClause $join) {
                $join->on('order.code', '=', 'vendor_payment.orderCode')
                    ->whereNull('order.deleted_at');
            })
            ->join('fleet', function (JoinClause $join) {
                $join->on('fleet.code', '=', 'order.fleetCode')
                    ->whereNull('fleet.deleted_at');
            })
            ->where('vendor_payment.id', $payment->id)
            ->value('fleet.fleetCompanyCode');
    }

    public function fakturFile(string $id)
    {
        $vendorPayment = VendorPayment::query()
            ->where('id', $id)
            ->whereNull('deleted_at')
            ->firstOrFail();

        abort_unless($vendorPayment->tax_invoice_file_name && Storage::disk('public')->exists('vendor-tax-invoice/'.$vendorPayment->tax_invoice_file_name), 404);

        return Storage::disk('public')->response('vendor-tax-invoice/'.$vendorPayment->tax_invoice_file_name);
    }

    /**
     * Data untuk modal bukti potong vendor: pembayaran terklik, bukti potong terkait
     * (bila ada), dan daftar pembayaran vendor yang sama untuk dipilih beberapa sekaligus.
     */
    public function taxDeductionData(string $id): JsonResponse
    {
        $payment = VendorPayment::query()->where('id', $id)->whereNull('deleted_at')->firstOrFail();
        $fleetCompanyCode = $this->fleetCompanyCodeFor($payment);

        $detail = VendorTaxDeductionDetail::query()
            ->where('vendorPaymentId', $payment->id)
            ->whereNull('deleted_at')
            ->first();
        $deduction = $detail ? VendorTaxDeduction::query()->where('code', $detail->vendorTaxDeductionCode)->first() : null;

        $selectedAmounts = $deduction
            ? $deduction->details()->pluck('pph_amount', 'vendorPaymentId')
            : collect();

        $linkedOther = VendorTaxDeductionDetail::query()
            ->when($deduction, fn ($q) => $q->where('vendorTaxDeductionCode', '!=', $deduction->code))
            ->pluck('vendorPaymentId')
            ->flip();

        $payments = VendorPayment::query()
            ->join('order', function (JoinClause $join) {
                $join->on('order.code', '=', 'vendor_payment.orderCode')
                    ->whereNull('order.deleted_at');
            })
            ->join('fleet', function (JoinClause $join) {
                $join->on('fleet.code', '=', 'order.fleetCode')
                    ->whereNull('fleet.deleted_at');
            })
            ->where('fleet.fleetCompanyCode', $fleetCompanyCode)
            ->whereNull('vendor_payment.deleted_at')
            ->select([
                'vendor_payment.id',
                DB::raw(self::NOTA_NUMBER_EXPR.' as notaNumber'),
                DB::raw(self::NOTA_DATE_EXPR.' as notaDate'),
                DB::raw('COALESCE(vendor_payment.amount, 0) as dpp'),
                'vendor_payment.pph_amount',
            ])
            ->orderByDesc('notaDate')
            ->get()
            ->map(fn ($vp) => [
                'id' => $vp->id,
                'notaNumber' => $vp->notaNumber ?: $vp->id,
                'notaDate' => $vp->notaDate ? Carbon::parse($vp->notaDate)->format('d-m-Y') : '-',
                'dpp' => (float) $vp->dpp,
                'pphAmount' => (float) ($vp->pph_amount ?? 0),
                'selected' => $selectedAmounts->has($vp->id) || $vp->id === $payment->id,
                'selectedAmount' => $selectedAmounts->has($vp->id) ? (float) $selectedAmounts->get($vp->id) : null,
                'linkedOther' => $linkedOther->has($vp->id),
            ])
            ->values();

        return response()->json([
            'data' => [
                'payment' => [
                    'id' => $payment->id,
                    'notaNumber' => $payment->nota_number ?: $payment->code,
                    'tax_invoice_number' => $payment->tax_invoice_number,
                    'withholding_tax_number' => $deduction?->withholding_tax_number ?? $payment->withholding_tax_number,
                    'withholding_tax_date' => $deduction?->withholding_tax_date
                        ? Carbon::parse($deduction->withholding_tax_date)->format('Y-m-d')
                        : ($payment->withholding_tax_date ? Carbon::parse($payment->withholding_tax_date)->format('Y-m-d') : null),
                ],
                'deduction' => $deduction ? [
                    'code' => $deduction->code,
                    'file_name' => $deduction->file_name,
                    'file_url' => $deduction->file_name ? route('report.vendor-tax-deduction.file', $deduction->id) : null,
                ] : null,
                'payments' => $payments,
            ],
        ]);
    }

    /**
     * Simpan bukti potong PPh vendor (satu bukti potong bisa mencakup beberapa
     * pembayaran) beserta upload PDF-nya, lalu sinkronkan kolom bukti potong
     * di tiap pembayaran.
     */
    public function saveTaxDeduction(SaveVendorTaxDeductionRequest $request, string $id, VendorTaxDeductionService $service): JsonResponse
    {
        $payment = VendorPayment::query()->where('id', $id)->whereNull('deleted_at')->firstOrFail();
        $data = $request->validated();
        $fleetCompanyCode = $this->fleetCompanyCodeFor($payment);

        if (! $fleetCompanyCode) {
            return response()->json(['message' => 'Vendor pembayaran ini tidak ditemukan.'], 422);
        }

        $paymentIds = array_values(array_unique($data['paymentIds']));
        $validIds = VendorPayment::query()
            ->join('order', function (JoinClause $join) {
                $join->on('order.code', '=', 'vendor_payment.orderCode')
                    ->whereNull('order.deleted_at');
            })
            ->join('fleet', function (JoinClause $join) {
                $join->on('fleet.code', '=', 'order.fleetCode')
                    ->whereNull('fleet.deleted_at');
            })
            ->where('fleet.fleetCompanyCode', $fleetCompanyCode)
            ->whereIn('vendor_payment.id', $paymentIds)
            ->pluck('vendor_payment.id')
            ->all();
        if (count($validIds) !== count($paymentIds)) {
            return response()->json(['message' => 'Ada pembayaran yang bukan milik vendor ini.'], 422);
        }

        $amounts = [];
        $total = 0;
        foreach ($paymentIds as $paymentId) {
            $raw = $data['pph_amounts'][$paymentId] ?? null;
            $digits = $raw === null ? '' : preg_replace('/\D/', '', (string) $raw);
            $amount = $digits === '' ? 0 : (int) $digits;
            $amounts[$paymentId] = $amount;
            $total += $amount;
        }

        $detail = VendorTaxDeductionDetail::query()
            ->where('vendorPaymentId', $payment->id)
            ->whereNull('deleted_at')
            ->first();
        $deduction = $detail ? VendorTaxDeduction::query()->where('code', $detail->vendorTaxDeductionCode)->first() : null;
        $previousIds = $deduction ? $deduction->details()->pluck('vendorPaymentId')->all() : [];
        $previousNumber = $deduction?->withholding_tax_number;

        $payload = [
            'fleetCompanyCode' => $fleetCompanyCode,
            'withholding_tax_number' => $data['withholding_tax_number'],
            'withholding_tax_amount' => $total,
            'withholding_tax_date' => $data['withholding_tax_date'],
            'description' => null,
            'notaCodes' => $paymentIds,
            'pph_amounts' => $amounts,
        ];

        $deduction = $deduction
            ? $service->update($deduction, $payload, $request->file('file'))
            : $service->store($payload, $request->file('file'));

        foreach ($paymentIds as $paymentId) {
            VendorPayment::query()->where('id', $paymentId)->update([
                'withholding_tax_number' => $data['withholding_tax_number'],
                'withholding_tax_amount' => $amounts[$paymentId],
                'withholding_tax_date' => $data['withholding_tax_date'],
            ]);
        }

        foreach (array_diff($previousIds, $paymentIds) as $removedId) {
            VendorPayment::query()
                ->where('id', $removedId)
                ->when($previousNumber, fn ($q) => $q->where('withholding_tax_number', $previousNumber))
                ->update([
                    'withholding_tax_number' => null,
                    'withholding_tax_amount' => null,
                    'withholding_tax_date' => null,
                ]);
        }

        if (array_key_exists('tax_invoice_number', $data)) {
            $payment->update(['tax_invoice_number' => $data['tax_invoice_number'] ?: null]);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Bukti potong PPh vendor berhasil disimpan untuk '.count($paymentIds).' pembayaran.',
            'data' => ['code' => $deduction->code, 'file_name' => $deduction->file_name],
        ]);
    }

    public function exportExcel(Request $request)
    {
        return Excel::download(
            new VendorTaxReportExport($this->extractFilters($request)),
            'Laporan-Pajak-Vendor-'.date('Ymd').'.xlsx'
        );
    }

    public function exportPdf(Request $request)
    {
        $filters = $this->extractFilters($request);
        $rows = $this->filteredQuery($filters)
            ->orderByDesc('notaDate')
            ->orderBy('notaNumber')
            ->toBase()
            ->get();

        $vendorName = $filters['fleetCompanyCode']
            ? FleetCompany::query()->where('code', $filters['fleetCompanyCode'])->value('name')
            : null;

        $mpdf = new Mpdf([
            'orientation' => 'L',
            'format' => [215, 330],
            'tempDir' => storage_path('app/mpdf-temp'),
        ]);

        $mpdf->WriteHTML(
            view($this->view.'report.vendor-tax-pdf')
                ->with('rows', $rows)
                ->with('vendorName', $vendorName)
                ->with('taxStatus', $filters['taxStatus'])
                ->with('startDate', $filters['startDate'])
                ->with('endDate', $filters['endDate'])
        );

        $filename = 'Laporan-Pajak-Vendor-'.date('Ymd').'.pdf';

        return response($mpdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    /**
     * @param  array{fleetCompanyCode: ?string, taxStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     */
    public function filteredQuery(array $filters): Builder
    {
        $latestPaymentSub = DB::table('vendor_payment_history')
            ->select([
                'vendor_payment_id',
                DB::raw('MAX(payment_date) as lastPaymentDate'),
            ])
            ->whereNull('deleted_at')
            ->groupBy('vendor_payment_id');

        // Bukti potong dari data Potongan Pajak Vendor (header + detail nota).
        $taxAggSub = DB::table('vendor_tax_deduction_detail as vtdd')
            ->join('vendor_tax_deduction as vtd', function (JoinClause $join) {
                $join->on('vtd.code', '=', 'vtdd.vendorTaxDeductionCode')
                    ->whereNull('vtd.deleted_at');
            })
            ->whereNull('vtdd.deleted_at')
            ->groupBy('vtdd.vendorPaymentId')
            ->select([
                'vtdd.vendorPaymentId',
                DB::raw('MAX(vtd.withholding_tax_number) as withholding_tax_number'),
                DB::raw('COALESCE(MAX(vtdd.pph_amount), MAX(vtd.withholding_tax_amount)) as withholding_tax_amount'),
                DB::raw('MAX(vtd.withholding_tax_date) as withholding_tax_date'),
                DB::raw('MAX(vtd.id) as tax_deduction_id'),
                DB::raw('MAX(vtd.file_name) as tax_file_name'),
            ]);

        $query = VendorPayment::query()
            ->select([
                'vendor_payment.id',
                DB::raw(self::NOTA_DATE_EXPR.' as notaDate'),
                'fleet_company.npwp',
                'fleet_company.name as vendorName',
                'order.orderDate',
                'material.name as materialName',
                'fleet_company.address as vendorAddress',
                DB::raw(self::NOTA_NUMBER_EXPR.' as notaNumber'),
                DB::raw('COALESCE(order.qty, 0) as tonase'),
                DB::raw(self::OA_EXPR.' as oa'),
                DB::raw('COALESCE(vendor_payment.amount, 0) as dpp'),
                'vendor_payment.tax_invoice_number',
                'vendor_payment.tax_invoice_file_name',
                'vph.lastPaymentDate',
                DB::raw('COALESCE(vp_tax.withholding_tax_number, vendor_payment.withholding_tax_number) as withholding_tax_number'),
                DB::raw('COALESCE(vp_tax.withholding_tax_amount, vendor_payment.withholding_tax_amount) as withholding_tax_amount'),
                DB::raw('COALESCE(vp_tax.withholding_tax_date, vendor_payment.withholding_tax_date) as withholding_tax_date'),
                'vp_tax.tax_deduction_id',
                'vp_tax.tax_file_name',
            ])
            ->leftJoin('order', function (JoinClause $join) {
                $join->on('order.code', '=', 'vendor_payment.orderCode')
                    ->whereNull('order.deleted_at');
            })
            ->leftJoin('fleet', function (JoinClause $join) {
                $join->on('fleet.code', '=', 'order.fleetCode')
                    ->whereNull('fleet.deleted_at');
            })
            ->leftJoin('fleet_company', function (JoinClause $join) {
                $join->on('fleet_company.code', '=', 'fleet.fleetCompanyCode')
                    ->whereNull('fleet_company.deleted_at');
            })
            ->leftJoin('material', function (JoinClause $join) {
                $join->on('material.code', '=', 'order.materialCode')
                    ->whereNull('material.deleted_at');
            })
            ->leftJoinSub($latestPaymentSub, 'vph', function (JoinClause $join) {
                $join->on(
                    DB::raw('vph.vendor_payment_id COLLATE utf8mb4_unicode_ci'),
                    '=',
                    DB::raw('vendor_payment.id COLLATE utf8mb4_unicode_ci')
                );
            })
            ->leftJoinSub($taxAggSub, 'vp_tax', 'vp_tax.vendorPaymentId', '=', 'vendor_payment.id')
            ->whereNull('vendor_payment.deleted_at');

        if ($filters['fleetCompanyCode']) {
            $query->where('fleet_company.code', $filters['fleetCompanyCode']);
        }

        if ($filters['taxStatus'] === 'filled') {
            $query->where(function (Builder $q) {
                $q->where(fn (Builder $inner) => $inner->whereNotNull('vendor_payment.tax_invoice_number')->where('vendor_payment.tax_invoice_number', '<>', ''))
                    ->orWhere(fn (Builder $inner) => $inner->whereNotNull('vp_tax.withholding_tax_number')->where('vp_tax.withholding_tax_number', '<>', ''))
                    ->orWhere(fn (Builder $inner) => $inner->whereNotNull('vendor_payment.withholding_tax_number')->where('vendor_payment.withholding_tax_number', '<>', ''));
            });
        } elseif ($filters['taxStatus'] === 'empty') {
            $query->where(function (Builder $q) {
                $q->whereNull('vendor_payment.tax_invoice_number')
                    ->orWhere('vendor_payment.tax_invoice_number', '');
            })->where(function (Builder $q) {
                $q->whereNull('vp_tax.withholding_tax_number')
                    ->orWhere('vp_tax.withholding_tax_number', '');
            })->where(function (Builder $q) {
                $q->whereNull('vendor_payment.withholding_tax_number')
                    ->orWhere('vendor_payment.withholding_tax_number', '');
            });
        }

        if ($filters['startDate']) {
            $query->whereRaw('DATE('.self::NOTA_DATE_EXPR.') >= ?', [$filters['startDate']]);
        }

        if ($filters['endDate']) {
            $query->whereRaw('DATE('.self::NOTA_DATE_EXPR.') <= ?', [$filters['endDate']]);
        }

        return $query;
    }

    /**
     * @return array{fleetCompanyCode: ?string, taxStatus: ?string, startDate: ?string, endDate: ?string}
     */
    private function extractFilters(Request $request): array
    {
        return [
            'fleetCompanyCode' => $request->input('fleetCompanyCode') ?: null,
            'taxStatus' => $request->input('taxStatus') ?: null,
            'startDate' => $request->input('startDate') ?: null,
            'endDate' => $request->input('endDate') ?: null,
        ];
    }

    private function filterDate(Builder $query, string $expr, string $keyword): void
    {
        $keyword = trim($keyword);
        $query->whereRaw("DATE_FORMAT({$expr}, '%d-%m-%Y') LIKE ?", ["%{$keyword}%"]);
    }

    private function filterNumeric(Builder $query, string $expr, string $keyword): void
    {
        $digits = preg_replace('/\D/', '', $keyword) ?? '';
        if ($digits === '') {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereRaw("CAST({$expr} AS CHAR) LIKE ?", ["{$digits}%"]);
    }
}
