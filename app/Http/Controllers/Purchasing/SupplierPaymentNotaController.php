<?php

namespace App\Http\Controllers\Purchasing;

use App\Exports\SupplierPaymentNotaExport;
use App\Http\Controllers\Controller;
use App\Models\Inventory\Supplier;
use App\Models\Purchasing\Purchase;
use App\Models\Purchasing\SupplierPaymentNota;
use App\Models\Bank\UserBank;
use App\Services\Purchasing\SupplierPaymentNotaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Mpdf\Mpdf;
use Throwable;

class SupplierPaymentNotaController extends Controller
{
    protected $view = 'purchasing.supplier-payment-nota.';

    protected $title = 'Nota Pembayaran Supplier';

    public function __construct(private readonly SupplierPaymentNotaService $service) {}

    public function index(Request $request)
    {
        $status = $request->query('status', 'pending');

        // Filter periode tanggal nota pembelian: nota masuk bila ada PO di
        // dalamnya yang tanggal pembeliannya (purchase.date) masuk periode,
        // walau nota pembayaran dibuat/dibayar di bulan berikutnya.
        // Kode PO diambil dulu karena join langsung ke purchase bentrok
        // collation (utf8mb4_unicode_ci vs utf8mb4_0900_ai_ci).
        $purchaseCodes = null;
        if ($request->filled('purchaseStartDate') || $request->filled('purchaseEndDate')) {
            $purchaseCodes = Purchase::query()
                ->when($request->filled('purchaseStartDate'), fn ($query) => $query->whereDate('date', '>=', $request->purchaseStartDate))
                ->when($request->filled('purchaseEndDate'), fn ($query) => $query->whereDate('date', '<=', $request->purchaseEndDate))
                ->pluck('code');
        }

        $notas = SupplierPaymentNota::query()
            ->with(['supplier', 'details.purchase'])
            ->when($status !== 'all', fn ($query) => $query->where('status', $status))
            ->when($request->filled('supplierCode'), fn ($query) => $query->where('supplierCode', $request->supplierCode))
            ->when($purchaseCodes !== null, fn ($query) => $query->whereHas(
                'details',
                fn ($detail) => $detail->whereIn('purchaseCode', $purchaseCodes)
            ))
            ->when($request->filled('startDate'), fn ($query) => $query->whereDate('created_at', '>=', $request->startDate))
            ->when($request->filled('endDate'), fn ($query) => $query->whereDate('created_at', '<=', $request->endDate))
            ->orderByDesc('created_at')
            ->orderByDesc('code')
            ->get();

        return view($this->view.'index', [
            'title' => $this->title,
            'view' => $this->view,
            'notas' => $notas,
            'status' => $status,
            'suppliers' => Supplier::query()->whereNull('deleted_at')->orderBy('name')->get(['code', 'name']),
            'pendingCount' => SupplierPaymentNota::query()->where('status', 'pending')->count(),
            'pendingTotal' => (int) SupplierPaymentNota::query()->where('status', 'pending')->sum('totalAmount'),
        ]);
    }

    public function create(Request $request)
    {
        return view($this->view.'create', [
            'title' => 'Buat '.$this->title,
            'view' => $this->view,
            'suppliers' => Supplier::query()->whereNull('deleted_at')->orderBy('name')->get(['code', 'name']),
            'supplierCode' => $request->query('supplierCode'),
        ]);
    }

    public function unpaidPurchases(Request $request, string $supplierCode)
    {
        $rows = $this->service->unpaidPurchases(
            $supplierCode,
            $request->query('startDate') ?: null,
            $request->query('endDate') ?: null,
        );

        return response()->json([
            'success' => true,
            'data' => $rows->map(fn ($row) => [
                'code' => $row->code,
                'dateLabel' => $row->dateLabel,
                'dueDateLabel' => $row->dueDateLabel,
                'billing' => $row->billing,
                'paid' => $row->paid,
                'remaining' => $row->remaining,
                'lockedByNota' => $row->lockedByNota,
                'vehicleText' => $row->vehicleText,
            ])->values(),
        ]);
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'supplierCode' => ['required', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.purchase_code' => ['required', 'string', 'distinct'],
            'items.*.amount' => ['required', 'integer', 'min:1'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return redirect()->back()->withInput()->with('fail', $validator->errors()->first());
        }

        try {
            $nota = $this->service->create(
                $request->supplierCode,
                $request->items,
                $request->description,
                Auth::user()?->name ?? Auth::id()
            );

            return redirect()->route($this->view.'show', $nota->code)
                ->with('success', 'Nota '.$nota->code.' berhasil dibuat dan menunggu pembayaran.');
        } catch (\DomainException $exception) {
            return redirect()->back()->withInput()->with('fail', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->back()->withInput()->with('fail', 'Nota gagal dibuat. Silakan coba lagi.');
        }
    }

    public function show(string $code)
    {
        $nota = SupplierPaymentNota::query()
            ->with(['supplier', 'details.purchase', 'payments.userBank.bank'])
            ->where('code', $code)
            ->firstOrFail();

        $grouped = $this->service->groupedDetail($nota);
        $payGroups = $this->service->payGroups($nota);

        $defaultBanks = [];
        foreach (array_keys($payGroups) as $groupKey) {
            $defaultBanks[$groupKey] = $this->service->defaultBankForGroup($groupKey)?->code;
        }

        return view($this->view.'show', [
            'title' => $this->title.' '.$nota->code,
            'view' => $this->view,
            'nota' => $nota,
            'blocks' => $grouped['blocks'],
            'grandTotal' => $grouped['grandTotal'],
            'externalTotal' => $grouped['externalTotal'],
            'externalVendorCount' => $grouped['externalVendorCount'],
            'payGroups' => $payGroups,
            'defaultBanks' => $defaultBanks,
            'banks' => UserBank::query()
                ->where('type', 2)
                ->where('rekening_type', 'internal')
                ->whereNull('deleted_at')
                ->with('bank')->orderBy('accountNumber')
                ->get(),
        ]);
    }

    public function pay(Request $request, string $code)
    {
        $validator = Validator::make($request->all(), [
            'payments' => ['required', 'array', 'min:1'],
            'payments.*.paidDate' => ['required', 'date'],
            'payments.*.userBankCode' => ['required', 'string',
                Rule::exists('user_bank', 'code')
                    ->where('type', 2)
                    ->where('rekening_type', 'internal')
                    ->whereNull('deleted_at'),
            ],
        ]);

        if ($validator->fails()) {
            return redirect()->back()->with('fail', $validator->errors()->first());
        }

        $nota = SupplierPaymentNota::query()->where('code', $code)->firstOrFail();

        try {
            $this->service->pay($nota, $request->payments, Auth::user()?->name ?? Auth::id());

            return redirect()->route($this->view.'show', $nota->code)
                ->with('success', 'Nota '.$nota->code.' sudah dibayar per perusahaan.');
        } catch (\DomainException $exception) {
            return redirect()->back()->with('fail', $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);

            return redirect()->back()->with('fail', 'Pembayaran nota gagal diproses. Silakan coba lagi.');
        }
    }

    public function cancel(string $code)
    {
        $nota = SupplierPaymentNota::query()->where('code', $code)->firstOrFail();

        try {
            $this->service->cancel($nota);

            return redirect()->route($this->view.'index')
                ->with('success', 'Nota '.$nota->code.' dibatalkan. PO di dalamnya dapat dibayar kembali.');
        } catch (\DomainException $exception) {
            return redirect()->back()->with('fail', $exception->getMessage());
        }
    }

    public function pdf(string $code)
    {
        $nota = SupplierPaymentNota::query()
            ->with(['supplier', 'details.purchase'])
            ->where('code', $code)
            ->firstOrFail();

        $grouped = $this->service->groupedDetail($nota);

        $html = view($this->view.'pdf', [
            'nota' => $nota,
            'blocks' => $grouped['blocks'],
            'grandTotal' => $grouped['grandTotal'],
            'externalTotal' => $grouped['externalTotal'],
            'externalVendorCount' => $grouped['externalVendorCount'],
        ])->render();

        $mpdf = new Mpdf([
            'tempDir' => storage_path('app/mpdf-temp'),
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 12,
            'margin_right' => 12,
            'margin_top' => 12,
            'margin_bottom' => 12,
        ]);
        $mpdf->WriteHTML($html);

        return response($mpdf->Output('', 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="Nota-Pembayaran-Supplier-'.str_replace('/', '-', $nota->code).'.pdf"',
        ]);
    }

    public function excel(string $code)
    {
        $nota = SupplierPaymentNota::query()
            ->with(['supplier', 'details.purchase', 'payments.userBank.bank'])
            ->where('code', $code)
            ->firstOrFail();

        $grouped = $this->service->groupedDetail($nota);

        return Excel::download(
            new SupplierPaymentNotaExport($nota, $grouped['blocks'], $grouped['grandTotal'], $grouped['externalTotal'], $grouped['externalVendorCount']),
            'Nota-Pembayaran-Supplier-'.str_replace('/', '-', $nota->code).'.xlsx'
        );
    }
}
