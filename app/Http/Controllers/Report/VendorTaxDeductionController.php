<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Requests\Report\VendorTaxDeductionRequest;
use App\Models\Finance\VendorTaxDeduction;
use App\Models\Master\FleetCompany;
use App\Services\Finance\VendorTaxDeductionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\DataTables;

class VendorTaxDeductionController extends Controller
{
    protected string $title = 'Potongan Pajak Vendor';

    protected string $view = 'report.vendor-tax-deduction.';

    public function __construct(private VendorTaxDeductionService $service) {}

    public function index()
    {
        $vendors = FleetCompany::query()->orderBy('name')->get(['code', 'name']);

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

        $query = VendorTaxDeduction::query()
            ->with('fleetCompany')
            ->withCount('details')
            ->when($request->input('fleetCompanyCode'), fn ($q, $v) => $q->where('fleetCompanyCode', $v))
            ->when($request->input('startDate'), fn ($q, $v) => $q->whereDate('withholding_tax_date', '>=', $v))
            ->when($request->input('endDate'), fn ($q, $v) => $q->whereDate('withholding_tax_date', '<=', $v));

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('action', function ($row) {
                $show = route('report.vendor-tax-deduction.show', $row->id);
                $edit = route('report.vendor-tax-deduction.edit', $row->id);
                $destroy = route('report.vendor-tax-deduction.destroy', $row->id);

                return '<div class="d-flex gap-1 justify-content-center">'
                    .'<a href="'.e($show).'" class="btn btn-icon btn-sm bg-info-subtle text-info" data-bs-toggle="tooltip" title="Lihat Detail"><i class="mdi mdi-eye-outline fs-14"></i></a>'
                    .'<a href="'.e($edit).'" class="btn btn-icon btn-sm bg-primary-subtle text-primary" data-bs-toggle="tooltip" title="Edit"><i class="mdi mdi-pencil-outline fs-14"></i></a>'
                    .'<button type="button" class="btn btn-icon btn-sm bg-danger-subtle text-danger" onclick="confirmDeleteVendorTaxDeduction(this)" data-url="'.e($destroy).'" data-code="'.e($row->code).'" title="Hapus"><i class="mdi mdi-trash-can-outline fs-14"></i></button>'
                    .'</div>';
            })
            ->addColumn('vendorName', fn ($row) => $row->fleetCompany?->name ?: '-')
            ->editColumn('withholding_tax_number', fn ($row) => $row->withholding_tax_number ?: '-')
            ->editColumn('withholding_tax_amount', fn ($row) => 'Rp '.number_format((float) $row->withholding_tax_amount, 0, ',', '.'))
            ->editColumn('withholding_tax_date', fn ($row) => $row->withholding_tax_date ? Carbon::parse($row->withholding_tax_date)->format('d-m-Y') : '-')
            ->addColumn('file', function ($row) {
                if (! $row->file_name) {
                    return '-';
                }

                return '<a href="'.e(route('report.vendor-tax-deduction.file', $row->id)).'" target="_blank" class="text-primary"><i class="mdi mdi-file-document-outline"></i> Lihat</a>';
            })
            ->rawColumns(['action', 'file'])
            ->toJson();
    }

    public function create()
    {
        $vendors = FleetCompany::query()->orderBy('name')->get(['code', 'name']);

        return view($this->view.'create')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('vendors', $vendors);
    }

    public function store(VendorTaxDeductionRequest $request)
    {
        $this->service->store($request->validated(), $request->file('file'));

        return redirect()->route('report.vendor-tax-deduction.index')
            ->with('success', 'Potongan pajak vendor berhasil dibuat.');
    }

    public function show(string $id)
    {
        $deduction = VendorTaxDeduction::query()
            ->with(['fleetCompany', 'details.vendorPayment'])
            ->findOrFail($id);

        return view($this->view.'show')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('deduction', $deduction);
    }

    public function edit(string $id)
    {
        $deduction = VendorTaxDeduction::query()->with('details')->findOrFail($id);
        $vendors = FleetCompany::query()->orderBy('name')->get(['code', 'name']);

        return view($this->view.'edit')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('vendors', $vendors)
            ->with('deduction', $deduction)
            ->with('selectedNotaCodes', $deduction->details->pluck('vendorPaymentId')->all())
            ->with('pphAmounts', $deduction->details->pluck('pph_amount', 'vendorPaymentId')->all());
    }

    public function update(VendorTaxDeductionRequest $request, string $id)
    {
        $deduction = VendorTaxDeduction::query()->findOrFail($id);
        $this->service->update($deduction, $request->validated(), $request->file('file'));

        return redirect()->route('report.vendor-tax-deduction.show', $deduction->id)
            ->with('success', 'Potongan pajak vendor berhasil diperbarui.');
    }

    public function destroy(string $id): JsonResponse
    {
        $deduction = VendorTaxDeduction::query()->findOrFail($id);
        $this->service->destroy($deduction);

        return response()->json([
            'status' => 'success',
            'message' => 'Potongan pajak vendor berhasil dihapus.',
        ]);
    }

    public function notas(Request $request): JsonResponse
    {
        $request->validate(['fleetCompanyCode' => ['required', 'string']]);

        return response()->json([
            'data' => $this->service->notasForVendor(
                $request->input('fleetCompanyCode'),
                $request->input('excludeDeductionCode')
            ),
        ]);
    }

    public function file(string $id)
    {
        $deduction = VendorTaxDeduction::query()->findOrFail($id);

        if (! $deduction->file_name || ! Storage::disk('public')->exists('vendor-tax-deduction/'.$deduction->file_name)) {
            abort(404);
        }

        return Storage::disk('public')->response('vendor-tax-deduction/'.$deduction->file_name);
    }
}
