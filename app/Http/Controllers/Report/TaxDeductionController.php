<?php

namespace App\Http\Controllers\Report;

use App\Http\Controllers\Controller;
use App\Http\Requests\Report\TaxDeductionRequest;
use App\Models\Finance\TaxDeduction;
use App\Models\Master\Customer;
use App\Services\Finance\TaxDeductionService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Yajra\DataTables\DataTables;

class TaxDeductionController extends Controller
{
    protected string $title = 'Potongan Pajak';

    protected string $view = 'report.tax-deduction.';

    public function __construct(private TaxDeductionService $service) {}

    public function index()
    {
        $customers = Customer::query()->orderBy('name')->get(['code', 'name']);

        return view($this->view.'index')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('customers', $customers);
    }

    public function datatable(Request $request)
    {
        if (! $request->ajax()) {
            abort(404);
        }

        $query = TaxDeduction::query()
            ->with('customer')
            ->withCount('details')
            ->when($request->input('customerCode'), fn ($q, $v) => $q->where('customerCode', $v))
            ->when($request->input('startDate'), fn ($q, $v) => $q->whereDate('withholding_tax_date', '>=', $v))
            ->when($request->input('endDate'), fn ($q, $v) => $q->whereDate('withholding_tax_date', '<=', $v));

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('action', function ($row) {
                $show = route('report.tax-deduction.show', $row->id);
                $edit = route('report.tax-deduction.edit', $row->id);
                $destroy = route('report.tax-deduction.destroy', $row->id);

                return '<div class="d-flex gap-1 justify-content-center">'
                    .'<a href="'.e($show).'" class="btn btn-icon btn-sm bg-info-subtle text-info" data-bs-toggle="tooltip" title="Lihat Detail"><i class="mdi mdi-eye-outline fs-14"></i></a>'
                    .'<a href="'.e($edit).'" class="btn btn-icon btn-sm bg-primary-subtle text-primary" data-bs-toggle="tooltip" title="Edit"><i class="mdi mdi-pencil-outline fs-14"></i></a>'
                    .'<button type="button" class="btn btn-icon btn-sm bg-danger-subtle text-danger" onclick="confirmDeleteTaxDeduction(this)" data-url="'.e($destroy).'" data-code="'.e($row->code).'" title="Hapus"><i class="mdi mdi-trash-can-outline fs-14"></i></button>'
                    .'</div>';
            })
            ->addColumn('customerName', fn ($row) => $row->customer?->name ?: '-')
            ->editColumn('withholding_tax_number', fn ($row) => $row->withholding_tax_number ?: '-')
            ->editColumn('withholding_tax_amount', fn ($row) => 'Rp '.number_format((float) $row->withholding_tax_amount, 0, ',', '.'))
            ->editColumn('withholding_tax_date', fn ($row) => $row->withholding_tax_date ? Carbon::parse($row->withholding_tax_date)->format('d-m-Y') : '-')
            ->addColumn('file', function ($row) {
                if (! $row->file_name) {
                    return '-';
                }

                return '<a href="'.e(route('report.tax-deduction.file', $row->id)).'" target="_blank" class="text-primary"><i class="mdi mdi-file-document-outline"></i> Lihat</a>';
            })
            ->rawColumns(['action', 'file'])
            ->toJson();
    }

    public function create()
    {
        $customers = Customer::query()->orderBy('name')->get(['code', 'name']);

        return view($this->view.'create')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('customers', $customers);
    }

    public function store(TaxDeductionRequest $request)
    {
        $this->service->store($request->validated(), $request->file('file'));

        return redirect()->route('report.tax-deduction.index')
            ->with('success', 'Potongan pajak berhasil dibuat.');
    }

    public function show(string $id)
    {
        $deduction = TaxDeduction::query()
            ->with(['customer', 'details.invoice'])
            ->findOrFail($id);

        return view($this->view.'show')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('deduction', $deduction);
    }

    public function edit(string $id)
    {
        $deduction = TaxDeduction::query()->with('details')->findOrFail($id);
        $customers = Customer::query()->orderBy('name')->get(['code', 'name']);

        return view($this->view.'edit')
            ->with('view', $this->view)
            ->with('title', $this->title)
            ->with('customers', $customers)
            ->with('deduction', $deduction)
            ->with('selectedInvoiceCodes', $deduction->details->pluck('invoiceCode')->all())
            ->with('pphAmounts', $deduction->details->pluck('pph_amount', 'invoiceCode')->all());
    }

    public function update(TaxDeductionRequest $request, string $id)
    {
        $deduction = TaxDeduction::query()->findOrFail($id);
        $this->service->update($deduction, $request->validated(), $request->file('file'));

        return redirect()->route('report.tax-deduction.show', $deduction->id)
            ->with('success', 'Potongan pajak berhasil diperbarui.');
    }

    public function destroy(string $id): JsonResponse
    {
        $deduction = TaxDeduction::query()->findOrFail($id);
        $this->service->destroy($deduction);

        return response()->json([
            'status' => 'success',
            'message' => 'Potongan pajak berhasil dihapus.',
        ]);
    }

    public function invoices(Request $request): JsonResponse
    {
        $request->validate(['customerCode' => ['required', 'string']]);

        return response()->json([
            'data' => $this->service->invoicesForCustomer(
                $request->input('customerCode'),
                $request->input('excludeDeductionCode')
            ),
        ]);
    }

    public function file(string $id)
    {
        $deduction = TaxDeduction::query()->findOrFail($id);

        if (! $deduction->file_name || ! Storage::disk('public')->exists('tax-deduction/'.$deduction->file_name)) {
            abort(404);
        }

        return Storage::disk('public')->response('tax-deduction/'.$deduction->file_name);
    }
}
