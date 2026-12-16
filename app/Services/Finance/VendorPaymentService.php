<?php

namespace App\Services\Finance;

use App\Helpers\GenerateCode;
use App\Models\Bank\UserBank;
use App\Models\Finance\InvoiceDetail;
use App\Models\Finance\VendorPayment;
use App\Models\Finance\VendorPaymentBatch;
use App\Models\Finance\VendorPaymentHistory;
use App\Models\LiveMutation;
use App\Models\Mutation;
use App\Models\Operational\Order;
use App\Traits\LogActivity;
use Illuminate\Support\Facades\DB;

class VendorPaymentService
{
    use LogActivity;

    private const COMPANY_FUND_SOURCE_BANK_BY_FORMAT = [
        'PHL' => 'PT PUTRI HOKI LOGISTIK',
        'WTMS' => 'PT WIJAYA TRANS MAKMUR SEJAHTERA',
        'P' => 'HENDRI WIJAYA',
    ];

    protected $service;

    protected $order;

    protected $userBank;

    protected $mutation;

    protected $paymentHistory;

    public function __construct(VendorPayment $vendorPayment, Order $order, UserBank $userBank, Mutation $mutation, VendorPaymentHistory $paymentHistory)
    {
        $this->service = $vendorPayment;
        $this->order = $order;
        $this->userBank = $userBank;
        $this->mutation = $mutation;
        $this->paymentHistory = $paymentHistory;
    }

    public function isEligibleVendorOrder($order): bool
    {
        if (! $order || ! $order->fleet || ! $order->fleet->company) {
            return false;
        }

        $fleetCompany = $order->fleet->company;
        $type = strtolower(trim((string) ($fleetCompany->type ?? '')));

        if ($type === 'external') {
            return true;
        }

        if ($type === 'internal') {
            $fleetParentCode = trim((string) ($fleetCompany->companyCode ?? ''));
            $customerCompanyCode = trim((string) ($order->customer?->companyCode ?? ($order->customer?->company?->code ?? '')));

            return $fleetParentCode !== '' && $customerCompanyCode !== '' && $fleetParentCode !== $customerCompanyCode;
        }

        return false;
    }

    /**
     * Filter query order yang layak masuk modul Hutang Vendor:
     * armada External, atau armada Internal yang perusahaan induknya berbeda
     * dengan perusahaan customer (antar PT Internal).
     */
    public function applyEligibleVendorOrderScope($query)
    {
        $orderTable = $this->order->getTable();

        return $query->where(function ($outer) use ($orderTable) {
            $outer->whereHas('fleet.company', function ($q) {
                $q->whereRaw('LOWER(TRIM(type)) = ?', ['external']);
            })->orWhereExists(function ($sub) use ($orderTable) {
                $sub->selectRaw('1')
                    ->from('fleet')
                    ->join('fleet_company', 'fleet_company.code', '=', 'fleet.fleetCompanyCode')
                    ->join('customer', 'customer.code', '=', $orderTable.'.customerCode')
                    ->whereColumn('fleet.code', $orderTable.'.fleetCode')
                    ->whereNull('fleet.deleted_at')
                    ->whereNull('fleet_company.deleted_at')
                    ->whereNull('customer.deleted_at')
                    ->whereRaw('LOWER(TRIM(fleet_company.type)) = ?', ['internal'])
                    ->whereNotNull('fleet_company.companyCode')
                    ->whereNotNull('customer.companyCode')
                    ->whereRaw("TRIM(fleet_company.companyCode) != ''")
                    ->whereRaw("TRIM(customer.companyCode) != ''")
                    ->whereRaw('TRIM(fleet_company.companyCode) != TRIM(customer.companyCode)');
            });
        });
    }

    public function findAll()
    {
        return $this->applyEligibleVendorOrderScope($this->order->newQuery())
            ->with(['fleet', 'fleet.company', 'fleet.company.company', 'customer', 'customer.company', 'driver', 'route', 'route.originLocation', 'route.destinationLocation', 'vendorPayments'])
            ->orderBy('orderDate', 'asc')
            ->get();
    }

    /**
     * Nilai dasar tagihan vendor: harga vendor + seluruh cost component On Charge.
     * Cost lain (mis. biaya internal/Reductional) tidak ditagihkan ke vendor.
     */
    public function vendorOnChargeCosts($order)
    {
        return collect($order->cost ?? [])
            ->filter(fn ($cost) => strtolower(trim((string) ($cost->type ?? ''))) === 'on charge')
            ->values();
    }

    public function vendorBaseAmount($order, $vendorPayment = null): float
    {
        if ($vendorPayment) {
            return max(0, (float) ($vendorPayment->amount ?? 0));
        }

        $vendorPrice = (float) ($order?->vendorPrice ?? 0);
        if ($vendorPrice > 0) {
            return $vendorPrice;
        }

        return max(0, (float) ($order?->personalVendorPrice ?? 0));
    }

    /**
     * Hitung harga satuan & subtotal dasar vendor untuk satu order (dipakai PDF Nota).
     * Order antar PT Internal menyimpan harga pada personalVendorPrice/Single.
     *
     * @return array{unit_price: float, subtotal: float}
     */
    public function resolveOrderVendorLineAmounts($order): array
    {
        $qty = (float) ($order?->qty ?? 0);
        $vendorPrice = (float) ($order?->vendorPrice ?? 0);

        if ($vendorPrice > 0) {
            $unitPrice = (float) ($order?->vendorPriceSingle ?? 0);
            if ($unitPrice <= 0) {
                $unitPrice = $qty > 0 ? $vendorPrice / $qty : $vendorPrice;
            }

            return [
                'unit_price' => max(0, $unitPrice),
                'subtotal' => max(0, $vendorPrice),
            ];
        }

        $personalVendorPrice = (float) ($order?->personalVendorPrice ?? 0);
        $unitPrice = (float) ($order?->personalVendorPriceSingle ?? 0);
        if ($unitPrice <= 0 && $personalVendorPrice > 0) {
            $unitPrice = $qty > 0 ? $personalVendorPrice / $qty : $personalVendorPrice;
        }
        if ($unitPrice <= 0) {
            $routeVendorPrice = (float) ($order?->route?->vendorPrice ?? 0);
            $routePersonalVendorPrice = (float) ($order?->route?->personalVendorPrice ?? 0);
            $unitPrice = $routeVendorPrice > 0 ? $routeVendorPrice : $routePersonalVendorPrice;
        }

        $subtotal = $personalVendorPrice > 0
            ? $personalVendorPrice
            : ($qty > 0 ? $qty * $unitPrice : 0);

        return [
            'unit_price' => max(0, $unitPrice),
            'subtotal' => max(0, $subtotal),
        ];
    }

    public function vendorBillingAmount($order, $vendorPayment = null): float
    {
        $baseAmount = $this->vendorBaseAmount($order, $vendorPayment);
        $onChargeAmount = $this->vendorOnChargeCosts($order)
            ->sum(fn ($cost) => (float) ($cost->nominal ?? 0));

        return max(0, $baseAmount + $onChargeAmount);
    }

    /**
     * Order fleet external atau antar PT internal yang belum punya nota.
     * Termasuk order yang punya vendor_payment lama tanpa nota_number.
     */
    public function findWaitingOrders(array $filters = [])
    {
        $query = $this->applyEligibleVendorOrderScope($this->order->newQuery())
            ->with(['fleet', 'fleet.company', 'fleet.company.company', 'customer', 'customer.company', 'driver', 'route', 'route.originLocation', 'route.destinationLocation', 'orderStatus', 'vendorPayments', 'cost.costComponent'])
            ->where(function ($q) {
                $q->doesntHave('vendorPayments')
                    ->orWhereHas('vendorPayments', function ($q2) {
                        $q2->whereNull('nota_number');
                    });
            });

        $startDate = trim((string) ($filters['startDate'] ?? ''));
        $endDate = trim((string) ($filters['endDate'] ?? ''));
        $fleetCompanyCode = trim((string) ($filters['fleetCompanyCode'] ?? ''));
        $companyCode = trim((string) ($filters['companyCode'] ?? ''));
        $customerCode = trim((string) ($filters['customerCode'] ?? ''));
        $plateNumber = trim((string) ($filters['plateNumber'] ?? ''));

        if ($startDate !== '') {
            $query->whereDate('orderDate', '>=', $startDate);
        }

        if ($endDate !== '') {
            $query->whereDate('orderDate', '<=', $endDate);
        }

        if ($fleetCompanyCode !== '') {
            $query->whereHas('fleet', function ($q) use ($fleetCompanyCode) {
                $q->where('fleetCompanyCode', $fleetCompanyCode);
            });
        }

        if ($companyCode !== '') {
            $query->whereHas('customer', function ($q) use ($companyCode) {
                $q->where('companyCode', $companyCode);
            });
        }

        if ($customerCode !== '') {
            $query->where('customerCode', $customerCode);
        }

        if ($plateNumber !== '') {
            $query->wherePlateNumberLike($plateNumber);
        }

        return $query
            ->orderBy('orderDate', 'asc')
            ->orderBy('created_at', 'asc')
            ->get();
    }

    /**
     * Grup vendor_payment per nomor nota (1 nota = 1 invoice ke vendor).
     * Return koleksi objek nota dengan agregat tagihan/terbayar/sisa & status.
     */
    public function findNotaGroups(array $filters = [])
    {
        $vendorPayments = $this->service->with([
            'order.fleet',
            'order.fleet.company',
            'order.customer',
            'order.customer.company',
            'order.driver',
            'order.route',
            'order.route.originLocation',
            'order.route.destinationLocation',
            'paymentHistory',
        ])
            ->whereNotNull('nota_number')
            ->get();

        $groups = $vendorPayments->groupBy('nota_number')->map(function ($group, $notaNumber) {
            $orders = $group->pluck('order')->filter();
            $firstPayment = $group->first();
            $firstOrder = $orders->first();

            $totalAmount = (float) $group->sum('amount');
            $totalPaid = (float) $group->sum('paid_amount');
            $totalRemaining = (float) $group->sum('remaining_amount');

            // PPN/PPh disimpan di semua baris nota dengan nilai sama →
            // ambil MAX agar tidak terhitung ganda saat agregasi
            $notaPpn = (float) $group->max('ppn_amount');
            $notaPph = (float) $group->max('pph_amount');
            $notaClaim = (float) $group->max('claim_amount');
            $notaPpnRate = (float) $group->max('ppn_rate');
            $notaPphRate = (float) $group->max('pph_rate');
            $latestBatchCode = $group
                ->flatMap(fn ($payment) => $payment->paymentHistory)
                ->pluck('batch_code')
                ->filter()
                ->sortDesc(SORT_STRING)
                ->first();

            $status = 'pending';
            if ($group->every(fn ($vp) => $vp->payment_status === 'paid')) {
                $status = 'paid';
            } elseif ($totalPaid > 0) {
                $status = 'partial';
            }

            $companyCodes = $orders
                ->map(fn ($o) => trim((string) ($o?->customer?->companyCode ?? ($o?->customer?->company?->code ?? ''))))
                ->filter()
                ->unique()
                ->values();

            return (object) [
                'nota_number' => $notaNumber,
                'fleet_company_name' => $firstOrder?->fleet?->company?->name,
                'fleetCompanyCode' => $firstOrder?->fleet?->fleetCompanyCode,
                'companyCode' => $firstOrder?->customer?->companyCode ?? ($firstOrder?->customer?->company?->code ?? null),
                'company_name' => $firstOrder?->customer?->company?->name,
                'company_codes' => $companyCodes,
                'order_format' => strtoupper(trim((string) ($firstOrder?->customer?->company?->format ?? ''))),
                'order_count' => $group->count(),
                'orders' => $orders,
                'order_codes' => $group->pluck('orderCode')->values(),
                // Rincian per order dalam nota (dipakai modal "Order dalam Nota").
                'order_items' => $group->map(function ($payment) {
                    $order = $payment->order;

                    return [
                        'code' => $payment->orderCode,
                        'shipment_number' => $order?->shipmentNumber,
                        'plate_number' => $order?->plateNumber ?: $order?->fleet?->plateNumber,
                        'customer' => $order?->customer?->name,
                        'origin' => $order?->route?->originLocation?->name,
                        'destination' => $order?->route?->destinationLocation?->name,
                        'amount' => (float) $payment->amount,
                        'paid_amount' => (float) $payment->paid_amount,
                        'remaining_amount' => (float) $payment->remaining_amount,
                        'payment_status' => $payment->payment_status,
                    ];
                })->values()->all(),
                'plate_numbers' => $orders->map(fn ($o) => $o?->plateNumber ?: ($o?->fleet?->plateNumber))->filter()->values(),
                // Format ISO agar sorting di server (yajra) benar secara
                // kronologis; tampilan diformat ulang di sisi JavaScript.
                'nota_date' => optional($group->min('created_at'))->format('Y-m-d\TH:i:s'),
                'date' => $firstPayment?->date,
                'amount' => $totalAmount,
                'paid_amount' => $totalPaid,
                'remaining_amount' => $totalRemaining,
                'ppn_amount' => $notaPpn,
                'pph_amount' => $notaPph,
                'claim_amount' => $notaClaim,
                'ppn_rate' => $notaPpnRate,
                'pph_rate' => $notaPphRate,
                'payment_status' => $status,
                'user_bank_code' => $firstPayment?->user_bank_code,
                'latest_batch_code' => $latestBatchCode,
            ];
        })->values();

        return $this->filterNotaGroups($groups, $filters);
    }

    private function filterNotaGroups($groups, array $filters)
    {
        $startDate = trim((string) ($filters['startDate'] ?? ''));
        $endDate = trim((string) ($filters['endDate'] ?? ''));
        $fleetCompanyCode = trim((string) ($filters['fleetCompanyCode'] ?? ''));
        $companyCode = trim((string) ($filters['companyCode'] ?? ''));
        $notaNumber = trim((string) ($filters['notaNumber'] ?? ''));

        if ($startDate === '' && $endDate === '' && $fleetCompanyCode === '' && $companyCode === '' && $notaNumber === '') {
            return $groups;
        }

        return $groups->filter(function ($nota) use ($startDate, $endDate, $fleetCompanyCode, $companyCode, $notaNumber) {
            $notaDate = substr((string) ($nota->nota_date ?? ''), 0, 10);

            if ($startDate !== '' && ($notaDate === '' || $notaDate < $startDate)) {
                return false;
            }

            if ($endDate !== '' && ($notaDate === '' || $notaDate > $endDate)) {
                return false;
            }

            if ($fleetCompanyCode !== '' && trim((string) ($nota->fleetCompanyCode ?? '')) !== $fleetCompanyCode) {
                return false;
            }

            if ($companyCode !== '') {
                $matchesCompany = $nota->company_codes->contains($companyCode)
                    || trim((string) ($nota->companyCode ?? '')) === $companyCode;
                if (! $matchesCompany) {
                    return false;
                }
            }

            if ($notaNumber !== '' && ! str_contains(mb_strtolower((string) ($nota->nota_number ?? '')), mb_strtolower($notaNumber))) {
                return false;
            }

            return true;
        })->values();
    }

    /**
     * Nota yang belum memiliki pembayaran.
     */
    public function findPendingNotas(array $filters = [])
    {
        return $this->findNotaGroups($filters)->filter(fn ($nota) => $nota->payment_status === 'pending')->values();
    }

    /**
     * Nota yang sudah dibayar sebagian tetapi masih memiliki sisa tagihan.
     */
    public function findPartialNotas(array $filters = [])
    {
        return $this->findNotaGroups($filters)->filter(fn ($nota) => $nota->payment_status === 'partial')->values();
    }

    /**
     * Nota yang belum lunas (pending / partial).
     */
    public function findUnpaidNotas(array $filters = [])
    {
        return $this->findNotaGroups($filters)->filter(fn ($nota) => $nota->payment_status !== 'paid')->values();
    }

    /**
     * Nota yang sudah lunas (semua order di dalamnya paid).
     */
    public function findPaidNotas(array $filters = [])
    {
        return $this->findNotaGroups($filters)->filter(fn ($nota) => $nota->payment_status === 'paid')->values();
    }

    /**
     * Daftar pembayaran vendor per transaksi.
     *
     * Satu transaksi baru disimpan dengan satu batch_code, meski dialokasikan
     * ke beberapa order dalam satu atau beberapa nota. Riwayat lama yang belum
     * memiliki batch_code tetap ditampilkan per alokasi agar tidak hilang.
     */
    public function findPayments(array $filters = [])
    {
        $query = $this->paymentHistory->with($this->paymentHistoryRelations());

        $startDate = trim((string) ($filters['startDate'] ?? ''));
        $endDate = trim((string) ($filters['endDate'] ?? ''));
        $userBankCode = trim((string) ($filters['userBankCode'] ?? ''));
        $fleetCompanyCode = trim((string) ($filters['fleetCompanyCode'] ?? ''));

        if ($startDate !== '') {
            $query->whereDate('payment_date', '>=', $startDate);
        }

        if ($endDate !== '') {
            $query->whereDate('payment_date', '<=', $endDate);
        }

        if ($userBankCode !== '') {
            $query->where('user_bank_code', $userBankCode);
        }

        $histories = $query
            ->orderByDesc('payment_date')
            ->orderByDesc('created_at')
            ->get();

        $transactions = $this->mapPaymentTransactions($histories);

        if ($fleetCompanyCode !== '') {
            $transactions = $transactions->filter(function ($transaction) use ($fleetCompanyCode) {
                return $transaction->vendor_codes->contains($fleetCompanyCode);
            })->values();
        }

        return $transactions;
    }

    /** Ambil satu transaksi beserta rincian nota dan order-nya. */
    public function findPaymentDetail(string $transactionKey)
    {
        $query = $this->paymentHistory->with($this->paymentHistoryRelations());

        if (str_starts_with($transactionKey, 'batch:')) {
            $query->where('batch_code', substr($transactionKey, 6));
        } elseif (str_starts_with($transactionKey, 'legacy:')) {
            $query->whereKey(substr($transactionKey, 7));
        } else {
            return null;
        }

        return $this->mapPaymentTransactions(
            $query->orderByDesc('payment_date')->orderByDesc('created_at')->get()
        )->first();
    }

    private function paymentHistoryRelations(): array
    {
        return [
            'userBank.bank',
            'vendorPayment.order.fleet.company',
            'vendorPayment.order.driver',
            'vendorPayment.order.customer',
        ];
    }

    private function mapPaymentTransactions($histories)
    {
        return $histories
            ->groupBy(fn ($history) => $history->batch_code
                ? 'batch:'.$history->batch_code
                : 'legacy:'.$history->id)
            ->map(function ($transaction, $transactionKey) {
                $firstHistory = $transaction->first();
                $isLegacy = empty($firstHistory->batch_code);

                $notas = $transaction
                    ->groupBy(fn ($history) => (string) ($history->vendorPayment?->nota_number ?: '-'))
                    ->map(function ($notaHistories, $notaNumber) {
                        $orders = $notaHistories->map(function ($history) {
                            $payment = $history->vendorPayment;
                            $order = $payment?->order;

                            return (object) [
                                'code' => $order?->code ?: ($payment?->orderCode ?: '-'),
                                'shipment_number' => $order?->shipmentNumber,
                                'vendor_code' => $order?->fleet?->fleetCompanyCode,
                                'vendor_name' => $order?->fleet?->company?->name,
                                'amount' => (float) $history->amount,
                            ];
                        })->sortBy('code')->values();

                        return (object) [
                            'number' => $notaNumber,
                            'amount' => (float) $notaHistories->sum('amount'),
                            'orders' => $orders,
                        ];
                    })
                    ->sortBy('number')
                    ->values();

                return (object) [
                    'transaction_key' => $transactionKey,
                    'payment_date' => $firstHistory->payment_date,
                    'batch_code' => $firstHistory->batch_code,
                    'legacy_code' => $firstHistory->vendorPayment?->code,
                    'is_legacy' => $isLegacy,
                    'amount' => (float) $transaction->sum('amount'),
                    'userBank' => $firstHistory->userBank,
                    'description' => $transaction->pluck('description')->filter()->first(),
                    'notas' => $notas,
                    'vendor_codes' => $notas
                        ->flatMap(fn ($nota) => $nota->orders->pluck('vendor_code'))
                        ->filter()
                        ->unique()
                        ->values(),
                    'vendors' => $notas
                        ->flatMap(fn ($nota) => $nota->orders->pluck('vendor_name'))
                        ->filter()
                        ->unique()
                        ->sort()
                        ->values(),
                    'order_count' => (int) $notas->sum(fn ($nota) => $nota->orders->count()),
                ];
            })
            ->values();
    }

    /**
     * Statistik untuk halaman Invoice Belum Lunas.
     */
    /**
     * Statistik untuk halaman Order Menunggu Nota (order belum punya nota).
     */
    public function statsWaiting()
    {
        $waiting = $this->findWaitingOrders();

        $totalBilling = (float) $waiting->sum(function ($order) {
            $vp = $order->vendorPayments->sortByDesc('created_at')->first();

            return $this->vendorBillingAmount($order, $vp);
        });

        $vendorCount = $waiting->map(function ($order) {
            return $order->fleet->fleetCompanyCode ?? null;
        })->filter()->unique()->count();

        return [
            'waitingCount' => $waiting->count(),
            'totalBilling' => $totalBilling,
            'vendorCount' => $vendorCount,
        ];
    }

    private function statsForNotas($notas): array
    {
        return [
            'notaCount' => $notas->count(),
            'orderCount' => (int) $notas->sum('order_count'),
            'totalCount' => $notas->count(),
            'partialCount' => $notas->where('payment_status', 'partial')->count(),
            'pendingCount' => $notas->where('payment_status', 'pending')->count(),
            'totalBilling' => (float) $notas->sum('amount'),
            'totalPaid' => (float) $notas->sum('paid_amount'),
            'totalRemaining' => (float) $notas->sum('remaining_amount'),
        ];
    }

    /**
     * Statistik untuk halaman Invoice Belum Dibayar (nota pending).
     */
    public function statsUnpaid()
    {
        return $this->statsForNotas($this->findPendingNotas());
    }

    /**
     * Statistik untuk halaman Invoice Dibayar Sebagian (nota partial).
     */
    public function statsPartial()
    {
        return $this->statsForNotas($this->findPartialNotas());
    }

    /**
     * Statistik untuk halaman Invoice Lunas.
     */
    public function statsPaid()
    {
        $paidNotas = $this->findPaidNotas();

        return [
            'notaCount' => $paidNotas->count(),
            'orderCount' => (int) $paidNotas->sum('order_count'),
            'totalPaid' => (float) $paidNotas->sum('paid_amount'),
        ];
    }

    /**
     * Statistik untuk halaman Daftar Pembayaran.
     */
    public function statsPayments()
    {
        $payments = $this->findPayments();

        return [
            'paymentCount' => $payments->count(),
            'paymentSum' => (float) $payments->sum('amount'),
            'notaCount' => $payments
                ->flatMap(fn ($payment) => $payment->notas->pluck('number'))
                ->filter(fn ($nota) => $nota !== '-')
                ->unique()
                ->count(),
            'vendorCount' => $payments
                ->flatMap(fn ($payment) => $payment->vendors)
                ->unique()
                ->count(),
        ];
    }

    public function store($request, $title)
    {
        $requestKey = trim((string) $request->requestKey);
        $payments = collect($request->payments ?? [])->map(function ($payment) {
            if (! is_array($payment)) {
                throw new \DomainException('Data alokasi pembayaran tidak valid.', 422);
            }

            return [
                'nota_number' => trim((string) ($payment['nota_number'] ?? '')),
                'amount' => (int) ($payment['amount'] ?? 0),
                'expected_remaining' => (int) ($payment['expected_remaining'] ?? 0),
            ];
        });

        if ($payments->isEmpty() || $payments->contains(fn ($payment) => $payment['nota_number'] === '')) {
            throw new \DomainException('Pilih minimal satu nota yang valid untuk dibayar.', 422);
        }

        if ($payments->pluck('nota_number')->unique()->count() !== $payments->count()) {
            throw new \DomainException('Nomor nota pembayaran tidak boleh duplikat.', 422);
        }

        if ($payments->contains(fn ($payment) => $payment['amount'] < 1 || $payment['expected_remaining'] < 1)) {
            throw new \DomainException('Nominal pembayaran dan sisa tagihan harus berupa rupiah positif.', 422);
        }

        $payments = $payments->sortBy('nota_number', SORT_STRING)->values();
        $notaNumbers = $payments->pluck('nota_number')->all();
        $totalPaymentAmount = (int) $payments->sum('amount');

        $payloadHash = $this->paymentPayloadHash($request, $payments);
        $existingBatch = VendorPaymentBatch::where('request_key', $requestKey)->first();

        if ($existingBatch) {
            return $this->resolveExistingBatch($existingBatch, $payloadHash);
        }

        $userBank = $this->userBank->where('code', $request->userBankCode)->first();
        if (! $userBank || (int) $userBank->type !== 2) {
            throw new \DomainException('Sumber dana perusahaan tidak ditemukan atau tidak valid.', 422);
        }

        $liveMutation = LiveMutation::where('userBankCode', $userBank->code)
            ->lockForUpdate()
            ->first();

        if (! $liveMutation) {
            throw new \DomainException('Saldo sumber dana tidak tersedia.', 422);
        }

        $existingBatch = VendorPaymentBatch::where('request_key', $requestKey)
            ->lockForUpdate()
            ->first();

        if ($existingBatch) {
            return $this->resolveExistingBatch($existingBatch, $payloadHash);
        }

        $vendorPayments = $this->service->newQuery()
            ->with(['order.fleet.company.company', 'order.customer.company'])
            ->whereIn('nota_number', $notaNumbers)
            ->orderBy('nota_number')
            ->orderBy('orderCode')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $foundNotas = $vendorPayments->pluck('nota_number')->unique()->sort()->values();
        if ($foundNotas->count() !== count($notaNumbers) || $foundNotas->all() !== $notaNumbers) {
            throw new \DomainException('Satu atau beberapa nota tidak ditemukan.', 422);
        }

        foreach ($vendorPayments as $vendorPayment) {
            if (! $this->isEligibleVendorOrder($vendorPayment->order)) {
                throw new \DomainException('Nota hanya dapat dibayar untuk order vendor eksternal atau antar PT internal yang berbeda perusahaan.', 422);
            }
        }

        $orderFormats = $vendorPayments
            ->map(fn ($vendorPayment) => $this->normalizeCompanyFormat($vendorPayment->order?->customer?->company?->format))
            ->filter(fn ($format) => $format !== '')
            ->unique()
            ->values();

        if ($orderFormats->count() > 1) {
            throw new \DomainException(
                'Nota yang dipilih berasal dari perusahaan berbeda ('.$orderFormats->implode(', ').'). Satu pembayaran hanya dapat memakai satu rekening sumber dana, silakan bayar terpisah per perusahaan.',
                422
            );
        }

        if ($orderFormats->count() === 1) {
            $format = $orderFormats->first();
            $expectedAccountName = self::COMPANY_FUND_SOURCE_BANK_BY_FORMAT[$format] ?? null;

            if ($expectedAccountName !== null) {
                $matchingCompanyBanks = $this->userBank->newQuery()
                    ->where('type', 2)
                    ->get()
                    ->filter(function ($bank) use ($expectedAccountName) {
                        if (strtoupper(trim((string) ($bank->accountName ?? ''))) !== $expectedAccountName) {
                            return false;
                        }

                        $rekeningType = strtolower(trim((string) ($bank->rekening_type ?? '')));

                        return $rekeningType === '' || $rekeningType === 'internal';
                    });

                if ($matchingCompanyBanks->isNotEmpty() && ! $matchingCompanyBanks->contains('code', $userBank->code)) {
                    throw new \DomainException(
                        'Rekening sumber dana untuk nota perusahaan '.$format.' harus menggunakan rekening internal '.$expectedAccountName.'.',
                        422
                    );
                }
            }
        }

        $batchCode = GenerateCode::generateUniqueCode('FVB', 'vendor_payment_batch');
        $fullyPaidCount = 0;
        $partialCount = 0;
        $processedOrderCount = 0;
        $allocatedTotal = 0;

        foreach ($payments as $payment) {
            $notaPayments = $vendorPayments->where('nota_number', $payment['nota_number']);
            $remainingByOrder = [];

            foreach ($notaPayments as $vendorPayment) {
                $billingAmount = (int) round((float) $vendorPayment->amount);
                $paidAmount = (int) round((float) $vendorPayment->paid_amount);
                $remainingByOrder[$vendorPayment->id] = max(0, $billingAmount - $paidAmount);
            }

            $currentRemaining = array_sum($remainingByOrder);
            $isFullyPaid = $notaPayments->every(fn ($vendorPayment) => $vendorPayment->payment_status === 'paid');

            if ($isFullyPaid || $currentRemaining < 1) {
                throw new \DomainException('Salah satu nota yang dipilih sudah lunas.', 409);
            }

            if ($payment['expected_remaining'] !== $currentRemaining) {
                throw new \DomainException('Sisa tagihan salah satu nota telah berubah. Muat ulang data sebelum membayar.', 409);
            }

            if ($payment['amount'] > $currentRemaining) {
                throw new \DomainException('Nominal pembayaran salah satu nota melebihi sisa tagihan.', 422);
            }

            $orderAllocations = $this->distributeProportionally(
                $payment['amount'],
                $remainingByOrder,
                $currentRemaining
            );
            $notaAllocatedTotal = array_sum($orderAllocations);

            if ($notaAllocatedTotal !== $payment['amount']) {
                throw new \LogicException('Vendor payment allocation total is inconsistent.');
            }

            foreach ($notaPayments as $vendorPayment) {
                $paymentAmount = (int) ($orderAllocations[$vendorPayment->id] ?? 0);
                if ($paymentAmount < 1) {
                    continue;
                }

                $billingAmount = (int) round((float) $vendorPayment->amount);
                $paidAmount = (int) round((float) $vendorPayment->paid_amount);
                $newPaidAmount = $paidAmount + $paymentAmount;
                $newRemainingAmount = max(0, $billingAmount - $newPaidAmount);
                $paymentStatus = $newRemainingAmount === 0 ? 'paid' : 'partial';

                // user_bank_code pada vendor_payment menyimpan rekening tujuan nota (cetak PDF)
                // sehingga TIDAK ditimpa saat pembayaran; sumber dana dicatat di history, batch & mutation.
                $vendorPayment->update([
                    'date' => $request->date,
                    'code' => $batchCode,
                    'description' => $request->description,
                    'paid_amount' => $newPaidAmount,
                    'remaining_amount' => $newRemainingAmount,
                    'payment_status' => $paymentStatus,
                ]);

                $this->paymentHistory->create([
                    'vendor_payment_id' => $vendorPayment->id,
                    'batch_code' => $batchCode,
                    'amount' => $paymentAmount,
                    'payment_date' => $request->date,
                    'user_bank_code' => $userBank->code,
                    'description' => $request->description,
                ]);

                $this->mutation->create([
                    'code' => GenerateCode::generateUniqueCode('FMT', 'mutation'),
                    'userBankCode' => $userBank->code,
                    'nominal' => $paymentAmount,
                    'type' => 'Out',
                    'date' => $request->date,
                    'description' => 'Vendor Payment Batch '.$batchCode.' for Order '.$vendorPayment->order->code.' with amount '.number_format($paymentAmount, 0, '.', ','),
                    'transactionCode' => $batchCode,
                    'transactionTypeCode' => 'FTT251208001130',
                ]);

                if ($paymentStatus === 'paid') {
                    $vendorPayment->order->update(['status' => 6]);
                }

                $this->logActivity($title, $vendorPayment, 'Update');
                $processedOrderCount++;
                $allocatedTotal += $paymentAmount;
            }

            if ($payment['amount'] === $currentRemaining) {
                $fullyPaidCount++;
            } else {
                $partialCount++;
            }
        }

        if ($allocatedTotal !== $totalPaymentAmount) {
            throw new \LogicException('Vendor payment batch allocation total is inconsistent.');
        }

        $persistedTotal = (int) round((float) $this->paymentHistory
            ->newQuery()
            ->where('batch_code', $batchCode)
            ->sum('amount'));

        if ($persistedTotal !== $totalPaymentAmount) {
            throw new \LogicException('Persisted vendor payment allocation total is inconsistent.');
        }

        $currentCredit = (float) $liveMutation->credit;
        $currentDebit = (float) $liveMutation->debit;
        $liveMutation->credit = $currentCredit + $totalPaymentAmount;
        $liveMutation->balance = $currentDebit - $liveMutation->credit;
        $liveMutation->save();

        $batch = VendorPaymentBatch::create([
            'code' => $batchCode,
            'request_key' => $requestKey,
            'payload_hash' => $payloadHash,
            'status' => 'active',
            'payment_date' => $request->date,
            'user_bank_code' => $userBank->code,
            'amount' => $totalPaymentAmount,
            'nota_count' => count($notaNumbers),
            'order_count' => $processedOrderCount,
            'fully_paid_count' => $fullyPaidCount,
            'partial_count' => $partialCount,
            'description' => $request->description,
        ]);

        return $this->buildBatchResult($batch, false);
    }

    public function findBatchResultByRequest($request): ?array
    {
        $payments = collect($request->payments ?? [])->map(fn ($payment) => [
            'nota_number' => trim((string) ($payment['nota_number'] ?? '')),
            'amount' => (int) ($payment['amount'] ?? 0),
            'expected_remaining' => (int) ($payment['expected_remaining'] ?? 0),
        ])->sortBy('nota_number', SORT_STRING)->values();
        $batch = VendorPaymentBatch::where('request_key', trim((string) $request->requestKey))->first();

        return $batch
            ? $this->resolveExistingBatch($batch, $this->paymentPayloadHash($request, $payments))
            : null;
    }

    private function paymentPayloadHash($request, $payments): string
    {
        $payload = [
            'payments' => $payments->values()->all(),
            'date' => (string) $request->date,
            'user_bank_code' => trim((string) $request->userBankCode),
            'description' => trim((string) $request->description),
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function resolveExistingBatch(VendorPaymentBatch $batch, string $payloadHash): array
    {
        if (! hash_equals((string) $batch->payload_hash, $payloadHash)) {
            throw new \DomainException('Request key sudah digunakan untuk detail pembayaran yang berbeda.', 409);
        }

        if ($batch->status !== 'active') {
            throw new \DomainException('Pembayaran dengan request key ini sudah dibatalkan dan tidak dapat dibuat ulang.', 409);
        }

        return $this->buildBatchResult($batch, true);
    }

    private function buildBatchResult(VendorPaymentBatch $batch, bool $idempotent): array
    {
        $histories = $this->paymentHistory->newQuery()
            ->with('vendorPayment')
            ->where('batch_code', $batch->code)
            ->orderBy('vendor_payment_id')
            ->get();

        $allocations = $histories
            ->groupBy(fn ($history) => (string) ($history->vendorPayment?->nota_number ?? ''))
            ->filter(fn ($group, $notaNumber) => $notaNumber !== '')
            ->map(function ($group, $notaNumber) {
                return [
                    'nota_number' => $notaNumber,
                    'payment_amount' => (int) round((float) $group->sum('amount')),
                    'order_count' => $group->count(),
                    'orders' => $group->map(function ($history) {
                        return [
                            'order_code' => $history->vendorPayment?->orderCode,
                            'payment_amount' => (int) round((float) $history->amount),
                        ];
                    })->values()->all(),
                ];
            })
            ->sortBy('nota_number')
            ->values()
            ->all();

        return [
            'batch_code' => $batch->code,
            'payment_amount' => (int) $batch->amount,
            'nota_count' => (int) $batch->nota_count,
            'processed_count' => (int) $batch->order_count,
            'order_count' => (int) $batch->order_count,
            'fully_paid_count' => (int) $batch->fully_paid_count,
            'partial_count' => (int) $batch->partial_count,
            'allocations' => $allocations,
            'idempotent' => $idempotent,
        ];
    }

    /**
     * Membatalkan satu batch pembayaran terakhir dari nota/order yang dipilih.
     * History batch lain tetap dipertahankan agar cicilan sebelumnya tidak hilang.
     */
    public function cancelPayment($orderCode, $expectedBatchCode, $title): array
    {
        $batchCode = trim((string) $expectedBatchCode);
        $batchSnapshot = VendorPaymentBatch::where('code', $batchCode)->first();

        if (! $batchSnapshot) {
            throw new \DomainException('Batch pembayaran tidak ditemukan.', 422);
        }

        if ($batchSnapshot->status !== 'active') {
            throw new \DomainException('Batch pembayaran ini sudah dibatalkan sebelumnya.', 409);
        }

        $selectedPayment = $this->service->newQuery()
            ->where('orderCode', $orderCode)
            ->first();

        if (! $selectedPayment) {
            throw new \DomainException('Data pembayaran vendor tidak ditemukan.', 422);
        }

        $initialHistories = $this->paymentHistory->newQuery()
            ->with('vendorPayment:id,nota_number')
            ->where('batch_code', $batchCode)
            ->get();
        $batchNotaNumbers = $initialHistories
            ->pluck('vendorPayment.nota_number')
            ->filter()
            ->unique()
            ->sort()
            ->values();

        if ($initialHistories->isEmpty() || $batchNotaNumbers->isEmpty()) {
            throw new \DomainException('Riwayat batch pembayaran tidak ditemukan.', 422);
        }

        if (! $selectedPayment->nota_number || ! $batchNotaNumbers->contains($selectedPayment->nota_number)) {
            throw new \DomainException('Batch pembayaran tidak sesuai dengan nota yang dipilih.', 409);
        }

        $refundsByBank = $initialHistories
            ->groupBy('user_bank_code')
            ->map(fn ($group) => (int) round((float) $group->sum('amount')))
            ->sortKeys();
        $liveMutations = collect();

        foreach ($refundsByBank as $bankCode => $refundAmount) {
            if (! $bankCode || $refundAmount < 1) {
                throw new \DomainException('Data rekening atau nominal refund pada batch tidak valid.', 422);
            }

            $liveMutation = LiveMutation::where('userBankCode', $bankCode)
                ->lockForUpdate()
                ->first();

            if (! $liveMutation) {
                throw new \DomainException('Saldo bank untuk pembatalan batch tidak ditemukan.', 422);
            }

            if ((int) round((float) $liveMutation->credit) < $refundAmount) {
                throw new \DomainException('Akumulasi pengeluaran rekening tidak konsisten dengan nominal batch. Pembatalan dihentikan demi keamanan.', 422);
            }

            $liveMutations->put($bankCode, $liveMutation);
        }

        $batch = VendorPaymentBatch::where('code', $batchCode)
            ->lockForUpdate()
            ->first();

        if (! $batch || $batch->status !== 'active') {
            throw new \DomainException('Batch pembayaran ini sudah dibatalkan atau berubah.', 409);
        }

        $paymentsInBatch = $this->service->newQuery()
            ->with('order')
            ->whereIn('nota_number', $batchNotaNumbers)
            ->orderBy('nota_number')
            ->orderBy('orderCode')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $selectedPayment = $paymentsInBatch->firstWhere('orderCode', $orderCode);

        if (! $selectedPayment || ! $selectedPayment->nota_number
            || ! $batchNotaNumbers->contains($selectedPayment->nota_number)) {
            throw new \DomainException('Data nota telah berubah. Muat ulang halaman sebelum membatalkan.', 409);
        }

        $allPaymentIds = $paymentsInBatch->pluck('id')->sort()->values();
        $allHistories = $this->paymentHistory->newQuery()
            ->whereIn('vendor_payment_id', $allPaymentIds)
            ->orderBy('vendor_payment_id')
            ->orderBy('batch_code')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $histories = $allHistories->where('batch_code', $batchCode)->values();
        $lockedRefundsByBank = $histories
            ->groupBy('user_bank_code')
            ->map(fn ($group) => (int) round((float) $group->sum('amount')))
            ->sortKeys();

        if ($histories->count() !== $initialHistories->count()
            || $lockedRefundsByBank->all() !== $refundsByBank->all()) {
            throw new \DomainException('Data batch pembayaran telah berubah. Muat ulang halaman sebelum membatalkan.', 409);
        }

        if ($refundsByBank->count() !== 1
            || (string) $refundsByBank->keys()->first() !== (string) $batch->user_bank_code
            || (int) $refundsByBank->sum() !== (int) $batch->amount) {
            throw new \DomainException('Ringkasan batch tidak konsisten dengan riwayat pembayaran. Pembatalan dihentikan demi keamanan.', 422);
        }

        foreach ($batchNotaNumbers as $notaNumber) {
            $notaPaymentIds = $paymentsInBatch
                ->where('nota_number', $notaNumber)
                ->pluck('id');
            $latestBatchCode = $allHistories
                ->whereIn('vendor_payment_id', $notaPaymentIds)
                ->pluck('batch_code')
                ->filter()
                ->max();

            if ($latestBatchCode !== $batchCode) {
                throw new \DomainException('Salah satu nota dalam batch memiliki pembayaran lebih baru. Batalkan batch terbaru terlebih dahulu.', 409);
            }
        }

        if ($histories->pluck('vendor_payment_id')->diff($allPaymentIds)->isNotEmpty()) {
            throw new \DomainException('Sebagian data nota pada batch tidak ditemukan.', 422);
        }

        $mutations = $this->mutation->newQuery()
            ->where('transactionCode', $batchCode)
            ->orderBy('userBankCode')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $mutationRefundsByBank = $mutations
            ->where('type', 'Out')
            ->groupBy('userBankCode')
            ->map(fn ($group) => (int) round((float) $group->sum('nominal')))
            ->sortKeys();
        $refundTotal = (int) $refundsByBank->sum();

        if ($mutations->count() !== $histories->count()
            || $mutations->contains(fn ($mutation) => $mutation->type !== 'Out')
            || $mutationRefundsByBank->all() !== $refundsByBank->all()) {
            throw new \DomainException('Nilai mutasi rekening tidak konsisten dengan riwayat pembayaran. Pembatalan dihentikan demi keamanan.', 422);
        }

        foreach ($refundsByBank as $bankCode => $refundAmount) {
            $liveMutation = $liveMutations->get($bankCode);
            $liveMutation->credit = (int) round((float) $liveMutation->credit) - $refundAmount;
            $liveMutation->balance = (int) round((float) $liveMutation->debit) - $liveMutation->credit;
            $liveMutation->save();
        }

        $this->mutation->newQuery()
            ->where('transactionCode', $batchCode)
            ->forceDelete();
        $this->paymentHistory->newQuery()
            ->where('batch_code', $batchCode)
            ->forceDelete();

        foreach ($paymentsInBatch as $payment) {
            $remainingHistories = $allHistories
                ->where('vendor_payment_id', $payment->id)
                ->where('batch_code', '!=', $batchCode)
                ->sortByDesc('batch_code')
                ->values();
            $paidAmount = (int) round((float) $remainingHistories->sum('amount'));
            $billingAmount = (int) round((float) $payment->amount);
            $remainingAmount = max(0, $billingAmount - $paidAmount);
            $lastHistory = $remainingHistories->first();
            $paymentStatus = $remainingAmount === 0 ? 'paid' : ($paidAmount > 0 ? 'partial' : 'pending');

            // Pertahankan user_bank_code (rekening tujuan nota untuk cetak PDF)
            // agar pembatalan pembayaran tidak menghilangkan rekening tujuan pada nota.
            $payment->update([
                'date' => $lastHistory?->payment_date,
                'code' => $lastHistory?->batch_code,
                'description' => $lastHistory?->description,
                'paid_amount' => $paidAmount,
                'remaining_amount' => $remainingAmount,
                'payment_status' => $paymentStatus,
            ]);

            if ($payment->order) {
                $isInvoiced = InvoiceDetail::where('orderCode', $payment->orderCode)
                    ->whereNull('deleted_at')
                    ->exists();
                $payment->order->update([
                    'status' => $paymentStatus === 'paid' ? 6 : ($isInvoiced ? 5 : 4),
                ]);
            }

            $this->logActivity($title, $payment, 'Cancel Payment Batch '.$batchCode);
        }

        $batch->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        return [
            'batch_code' => $batchCode,
            'payment_amount' => $refundTotal,
            'order_count' => $histories->pluck('vendor_payment_id')->unique()->count(),
            'nota_count' => $batchNotaNumbers->count(),
        ];
    }

    /**
     * Generate nomor nota berformat PREFIX/SEQUENCE/YEAR.
     * SEQUENCE = urutan yang reset setiap tahun baru.
     */
    public function generateNotaNumber($prefix)
    {
        $prefix = strtoupper(trim((string) $prefix));
        $year = (int) now()->format('Y');
        $sequence = DB::table('vendor_nota_sequence')
            ->where('prefix', $prefix)
            ->lockForUpdate()
            ->first();

        if (! $sequence) {
            throw new \DomainException('Konfigurasi urutan nomor nota tidak ditemukan.', 422);
        }

        $nextSequence = (int) $sequence->year === $year
            ? (int) $sequence->last_sequence + 1
            : 1;

        DB::table('vendor_nota_sequence')
            ->where('prefix', $prefix)
            ->update([
                'year' => $year,
                'last_sequence' => $nextSequence,
                'updated_at' => now(),
            ]);

        return $prefix.'/'.str_pad((string) $nextSequence, 5, '0', STR_PAD_LEFT).'/'.$year;
    }

    /**
     * Assign nomor nota ke beberapa order sekaligus.
     *
     * PPN diinput sebagai persentase pada level nota. PPh ditentukan otomatis:
     * perusahaan customer bernama PRIBADI tidak dipotong PPh, sedangkan
     * perusahaan lainnya memakai tarif PPh dari master perusahaan armada.
     * Nominal pajak & claim didistribusikan proporsional ke tiap order.
     *
     * @param  string  $userBankCode
     * @param  string  $title
     * @param  float|int  $ppnRate  Persentase PPN (>= 0)
     * @param  float|int  $claimAmount  Biaya Claim (nominal Rupiah, >= 0)
     * @return string Nomor nota yang dihasilkan
     *
     * @throws \Exception
     */
    public function assignNota(array $orderCodes, $userBankCode, $title, $ppnRate = 0, $claimAmount = 0)
    {
        $orderCodes = array_values(array_unique(array_filter($orderCodes)));

        if (empty($orderCodes)) {
            throw new \DomainException('Pilih minimal satu order untuk di-nota-kan.', 422);
        }

        $ppnRate = max(0, min(100, (float) $ppnRate));
        $claimAmount = max(0, (int) round((float) $claimAmount));
        $userBank = $this->userBank->where('code', $userBankCode)->first();

        if (! $userBank || (int) $userBank->type !== 2) {
            throw new \DomainException('Rekening tujuan pembayaran nota tidak valid.', 422);
        }

        // Ambil semua order terpilih dengan relasi customer, company, dan fleet
        $orders = $this->order->with(['customer.company', 'fleet.company.company', 'cost'])
            ->whereIn('code', $orderCodes)
            ->orderBy('code')
            ->lockForUpdate()
            ->get();
        if ($orders->count() !== count($orderCodes)) {
            throw new \DomainException('Beberapa order tidak ditemukan.', 422);
        }

        // Validasi 1: Hanya order vendor eksternal atau antar PT internal yang berbeda perusahaan
        $nonVendorOrders = $orders->filter(function ($order) {
            return ! $this->isEligibleVendorOrder($order);
        });
        if ($nonVendorOrders->isNotEmpty()) {
            throw new \DomainException('Nota hanya dapat dibuat untuk order vendor eksternal atau antar PT internal yang berbeda perusahaan.', 422);
        }

        $fleetCompanyCodes = $orders->map(function ($order) {
            return $order->fleet->fleetCompanyCode ?? null;
        })->filter()->unique();
        if ($fleetCompanyCodes->count() > 1) {
            throw new \DomainException('Gagal: Order yang dipilih memiliki perusahaan kendaraan yang berbeda. Satu nota hanya diperbolehkan untuk perusahaan kendaraan yang sama.', 422);
        }

        // Validasi 3: Perusahaan customer (format nota Pribadi, PHL, WTMS) yang berbeda tidak boleh dalam satu nota
        $companyFormats = $orders->map(function ($order) {
            return strtoupper(trim((string) ($order->customer->company->format ?? '')));
        })->filter()->unique();
        if ($companyFormats->count() > 1) {
            $companyNames = $orders->map(function ($order) {
                return trim((string) ($order->customer->company->name ?? $order->customer->company->format ?? ''));
            })->filter()->unique();
            $labelList = $companyNames->isNotEmpty() ? $companyNames : $companyFormats;

            throw new \DomainException('Gagal: Order yang dipilih memiliki perusahaan yang berbeda ('.$labelList->implode(', ').'). Semua order dalam satu nota harus memiliki perusahaan yang sama.', 422);
        }

        // Cari vendor payment yang sudah ada untuk order-order ini
        $vendorPayments = $this->service
            ->whereIn('orderCode', $orderCodes)
            ->orderBy('orderCode')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        // Validasi: tidak boleh ada order yang sudah memiliki nota
        $alreadyNota = $vendorPayments->whereNotNull('nota_number');
        if ($alreadyNota->isNotEmpty()) {
            throw new \DomainException('Order sudah memiliki nota: '.$alreadyNota->pluck('orderCode')->implode(', '), 409);
        }

        // Ambil format perusahaan dari order pertama.
        $firstOrder = $orders->first();
        $companyFormat = strtoupper(trim((string) ($firstOrder->customer->company->format ?? '')));
        $customerCompanyName = strtoupper(trim((string) ($firstOrder->customer->company->name ?? '')));

        // PPh selalu ditentukan server-side agar nilai request tidak dapat
        // mengganti tarif master. PRIBADI bebas PPh; selain itu gunakan tarif
        // perusahaan armada/vendor yang sama untuk seluruh order pada nota.
        $pphRate = $customerCompanyName === 'PRIBADI'
            ? 0.0
            : max(0, min(100, (float) ($firstOrder->fleet->company->pph ?? 0)));

        // Map format ke prefix nota
        if ($companyFormat === 'P') {
            $prefix = 'P';
        } elseif ($companyFormat === 'WTMS' || $companyFormat === 'WT') {
            $prefix = 'WTMS';
        } else {
            $prefix = 'PHL';
        }

        $notaNumber = $this->generateNotaNumber($prefix);

        // DPP tiap order = tagihan saat ini (vendorPrice / amount lama, dipakai sebagai basis distribusi pajak)
        $dppByOrder = [];
        $totalDpp = 0;
        foreach ($orderCodes as $orderCode) {
            $order = $orders->firstWhere('code', $orderCode);
            $vendorPayment = $vendorPayments->firstWhere('orderCode', $orderCode);
            // DPP vendor = harga dasar yang tersimpan + cost component On Charge.
            $dpp = (int) round($this->vendorBillingAmount($order, $vendorPayment));

            if ($dpp < 0) {
                throw new \DomainException('Nilai DPP order tidak valid.', 422);
            }

            $dppByOrder[$orderCode] = $dpp;
            $totalDpp += $dpp;
        }

        // Nominal pajak dihitung dari total DPP berdasarkan rate nota.
        $ppnAmount = (int) round($totalDpp * $ppnRate / 100);
        $pphAmount = (int) round($totalDpp * $pphRate / 100);

        // Validasi: total bayar (DPP + PPN − PPh − Claim) tidak boleh negatif
        $grandTotal = $totalDpp + $ppnAmount - $pphAmount - $claimAmount;
        if ($grandTotal < 0) {
            throw new \DomainException('Total bayar (DPP + PPN − PPh − Claim) tidak boleh negatif. Periksa kembali persentase PPh dan nominal Biaya Claim yang diinput.', 422);
        }

        // Distribusi nominal pajak & claim proporsional ke tiap order (largest remainder).
        $ppnShares = $this->distributeProportionally($ppnAmount, $dppByOrder, $totalDpp);
        $pphShares = $this->distributeProportionally($pphAmount, $dppByOrder, $totalDpp);
        $claimShares = $this->distributeProportionally($claimAmount, $dppByOrder, $totalDpp);

        $logPayment = null;

        foreach ($orderCodes as $orderCode) {
            $order = $orders->firstWhere('code', $orderCode);
            $vendorPayment = $vendorPayments->firstWhere('orderCode', $orderCode);

            // Amount baru = DPP + porsi PPN − porsi PPh − porsi Claim (integer rupiah)
            $newAmount = $dppByOrder[$orderCode] + $ppnShares[$orderCode] - $pphShares[$orderCode] - $claimShares[$orderCode];

            if ($newAmount < 0 || $newAmount > 2147483647) {
                throw new \DomainException('Total nota berada di luar batas nominal yang didukung.', 422);
            }

            if ($vendorPayment) {
                // Update yang sudah ada (pertahankan riwayat pembayaran)
                $paidAmount = (int) round((float) ($vendorPayment->paid_amount ?? 0));
                if ($paidAmount > $newAmount) {
                    throw new \DomainException('Total nota baru lebih kecil daripada pembayaran yang sudah tercatat pada order '.$orderCode.'.', 422);
                }

                $newPaidAmount = $paidAmount;
                $newRemainingAmount = max(0, $newAmount - $newPaidAmount);
                $newStatus = $newRemainingAmount === 0 ? 'paid' : ($newPaidAmount > 0 ? 'partial' : 'pending');

                $vendorPayment->update([
                    'nota_number' => $notaNumber,
                    'user_bank_code' => $userBankCode,
                    'amount' => $newAmount,
                    'remaining_amount' => $newRemainingAmount,
                    'payment_status' => $newStatus,
                    'ppn_amount' => $ppnAmount,
                    'ppn_rate' => $ppnRate,
                    'pph_amount' => $pphAmount,
                    'pph_rate' => $pphRate,
                    'claim_amount' => $claimAmount,
                ]);

                if ($newStatus === 'paid') {
                    $order->update(['status' => 6]);
                }
            } else {
                // Buat baru jika belum ada
                $vendorPayment = $this->service->create([
                    'date' => now()->format('Y-m-d'),
                    'amount' => $newAmount,
                    'paid_amount' => 0,
                    'remaining_amount' => $newAmount,
                    'payment_status' => 'pending',
                    'orderCode' => $orderCode,
                    'nota_number' => $notaNumber,
                    'user_bank_code' => $userBankCode,
                    'ppn_amount' => $ppnAmount,
                    'ppn_rate' => $ppnRate,
                    'pph_amount' => $pphAmount,
                    'pph_rate' => $pphRate,
                    'claim_amount' => $claimAmount,
                ]);
            }

            if (! $logPayment) {
                $logPayment = $vendorPayment;
            }
        }

        // Log activity
        if ($logPayment) {
            $this->logActivity($title, $logPayment, 'Generate Nota '.$notaNumber);
        }

        return $notaNumber;
    }

    private function normalizeCompanyFormat(?string $format): string
    {
        $normalized = strtoupper(trim((string) $format));

        return $normalized === 'WT' ? 'WTMS' : $normalized;
    }

    /**
     * Distribusi nominal pajak proporsional terhadap DPP tiap order.
     * Menggunakan metode largest remainder agar jumlah seluruh porsi
     * PERSIS sama dengan nominal pajak yang diinput (tanpa selisih pembulatan).
     *
     * @param  float|int  $amount  Nominal yang akan didistribusikan
     * @param  array  $weights  Basis pembobotan per orderCode
     * @param  float|int  $totalWeight  Total bobot
     * @return array Porsi (integer rupiah) per orderCode
     */
    private function distributeProportionally($amount, array $weights, $totalWeight): array
    {
        $amount = max(0, (int) round((float) $amount));
        $shares = [];

        if ($amount <= 0) {
            foreach (array_keys($weights) as $orderCode) {
                $shares[$orderCode] = 0;
            }

            return $shares;
        }

        // Fallback: bila total bobot 0 (semua DPP nol), bagi rata ke semua order
        // agar nominal pajak tidak hilang.
        $effectiveTotal = ((float) $totalWeight) > 0 ? (float) $totalWeight : (float) max(1, count($weights));

        $floors = [];
        $remainders = [];
        $sumFloors = 0;

        foreach ($weights as $orderCode => $weight) {
            $effectiveWeight = ((float) $totalWeight) > 0 ? (float) $weight : 1.0;
            $exact = $amount * $effectiveWeight / $effectiveTotal;
            $floor = (int) floor($exact);

            $floors[$orderCode] = $floor;
            $remainders[$orderCode] = $exact - $floor;
            $sumFloors += $floor;
        }

        // Sisa rupiah akibat pembulatan ke bawah dibagikan ke order
        // dengan sisa pecahan terbesar (largest remainder)
        $leftover = $amount - $sumFloors;
        if ($leftover > 0) {
            arsort($remainders);
            foreach (array_keys($remainders) as $orderCode) {
                if ($leftover <= 0) {
                    break;
                }

                $floors[$orderCode] += 1;
                $leftover -= 1;
            }
        }

        foreach ($floors as $orderCode => $share) {
            $shares[$orderCode] = max(0, $share);
        }

        return $shares;
    }

    /**
     * Susun rencana sinkronisasi satu nota tanpa menyentuh database.
     *
     * Dipakai bersama oleh preview (tombol Sinkronkan nominal) dan proses
     * penyimpanan agar angka yang ditampilkan ke user sama persis dengan
     * angka yang akan disimpan.
     *
     * @param  \Illuminate\Support\Collection  $payments  Baris vendor_payment satu nota
     * @return array<string, mixed>
     */
    private function buildNotaSyncPlan($payments): array
    {
        $orders = $this->order->with('cost')
            ->whereIn('code', $payments->pluck('orderCode')->unique()->all())
            ->get()
            ->keyBy('code');

        // Tarif & claim disimpan sama di seluruh baris nota → pakai MAX.
        $ppnRate = (float) $payments->max('ppn_rate');
        $pphRate = (float) $payments->max('pph_rate');
        $claimAmount = (int) round((float) $payments->max('claim_amount'));

        $dppByOrder = [];
        $totalDpp = 0;

        foreach ($payments as $payment) {
            $order = $orders->get($payment->orderCode);

            // Order tidak ditemukan (data lama): pertahankan nilai yang tersimpan.
            $dpp = $order
                ? (int) round($this->vendorBillingAmount($order))
                : (int) round((float) $payment->amount);

            $dppByOrder[$payment->orderCode] = $dpp;
            $totalDpp += $dpp;
        }

        $ppnAmount = (int) round($totalDpp * $ppnRate / 100);
        $pphAmount = (int) round($totalDpp * $pphRate / 100);

        $plan = [
            'nota_number' => $payments->first()->nota_number,
            'ppn_rate' => $ppnRate,
            'pph_rate' => $pphRate,
            'claim_amount' => $claimAmount,
            'ppn_amount' => $ppnAmount,
            'pph_amount' => $pphAmount,
            'total_dpp' => $totalDpp,
            'items' => [],
            'warnings' => [],
            'invalid' => false,
        ];

        if ($totalDpp + $ppnAmount - $pphAmount - $claimAmount < 0) {
            $plan['invalid'] = true;
            $plan['warnings'][] = 'Total tagihan (DPP + PPN − PPh − Claim) negatif. Periksa harga order, tarif pajak, dan Biaya Claim pada nota ini.';

            return $plan;
        }

        $ppnShares = $this->distributeProportionally($ppnAmount, $dppByOrder, $totalDpp);
        $pphShares = $this->distributeProportionally($pphAmount, $dppByOrder, $totalDpp);
        $claimShares = $this->distributeProportionally($claimAmount, $dppByOrder, $totalDpp);

        foreach ($payments as $payment) {
            $newAmount = $dppByOrder[$payment->orderCode]
                + $ppnShares[$payment->orderCode]
                - $pphShares[$payment->orderCode]
                - $claimShares[$payment->orderCode];
            $currentAmount = (int) round((float) $payment->amount);
            $paid = (int) round((float) $payment->paid_amount);
            $newRemaining = max(0, $newAmount - $paid);
            $newStatus = $newRemaining === 0 ? 'paid' : ($paid > 0 ? 'partial' : 'pending');

            $plan['items'][] = [
                'payment_id' => $payment->id,
                'order_code' => $payment->orderCode,
                'current_amount' => $currentAmount,
                'new_amount' => $newAmount,
                'difference' => $newAmount - $currentAmount,
                'dpp' => $dppByOrder[$payment->orderCode],
                'paid_amount' => $paid,
                'new_remaining' => $newRemaining,
                'new_status' => $newStatus,
                'overpaid' => $paid > $newAmount,
                'changed' => $currentAmount !== $newAmount
                    || (int) round((float) $payment->remaining_amount) !== $newRemaining
                    || $payment->payment_status !== $newStatus
                    || (int) round((float) $payment->ppn_amount) !== $ppnAmount
                    || (int) round((float) $payment->pph_amount) !== $pphAmount,
            ];
        }

        return $plan;
    }

    /**
     * Pratinjau selisih nominal nota terhadap harga order terkini.
     * Tidak mengubah data — dipakai modal konfirmasi tombol Sinkronkan.
     *
     * @return array<string, mixed>|null
     */
    public function previewNotaSync(string $orderCode): ?array
    {
        $snapshot = $this->service->newQuery()->where('orderCode', $orderCode)->first();

        if (! $snapshot || ! $snapshot->nota_number) {
            return null;
        }

        $payments = $this->service->newQuery()
            ->where('nota_number', $snapshot->nota_number)
            ->orderBy('orderCode')
            ->orderBy('id')
            ->get();

        $plan = $this->buildNotaSyncPlan($payments);

        $plan['has_payment'] = $payments->contains(fn ($payment) => (int) round((float) $payment->paid_amount) > 0
            || $payment->payment_status !== 'pending');
        $plan['total_current'] = (int) round((float) $payments->sum('amount'));
        $plan['total_new'] = array_sum(array_column($plan['items'], 'new_amount'));
        $plan['total_paid'] = (int) round((float) $payments->sum('paid_amount'));
        $plan['has_change'] = collect($plan['items'])->contains('changed', true);
        $plan['has_overpaid'] = collect($plan['items'])->contains('overpaid', true);
        $plan['fleet_company_name'] = $payments->first()->order?->fleet?->company?->name;

        return $plan;
    }

    /**
     * Sinkronkan nominal nota vendor dengan harga order terkini.
     *
     * Nomor nota, tarif PPN/PPh, dan Biaya Claim yang sudah tersimpan tetap
     * dipakai. Hanya DPP (harga vendor order + cost component On Charge) yang
     * diambil ulang dari order, lalu pajak & claim didistribusikan ulang
     * proporsional ke setiap baris nota.
     *
     * Dipanggil otomatis saat order yang sudah memiliki nota diedit, sehingga
     * nominal nota tidak tertinggal dari perubahan qty/harga order.
     *
     * Dipanggil otomatis saat order yang sudah memiliki nota diedit maupun
     * lewat tombol Sinkronkan, sehingga nominal tagihan selalu sama dengan
     * nominal order terkini — termasuk saat nominal order turun di bawah
     * pembayaran yang sudah tercatat (nota menjadi kelebihan bayar, riwayat
     * bayar tidak diubah).
     *
     * @return array{changed: bool, warnings: array<int, string>}
     */
    public function syncNotaFromOrders(string $notaNumber, string $title = 'Vendor Payment'): array
    {
        $payments = $this->service->newQuery()
            ->where('nota_number', $notaNumber)
            ->orderBy('orderCode')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($payments->isEmpty()) {
            return ['changed' => false, 'warnings' => []];
        }

        $plan = $this->buildNotaSyncPlan($payments);

        if ($plan['invalid']) {
            return [
                'changed' => false,
                'warnings' => array_map(fn ($warning) => 'Nota '.$notaNumber.' tidak disinkronkan: '.$warning, $plan['warnings']),
            ];
        }

        $changed = false;

        foreach ($payments as $payment) {
            $item = collect($plan['items'])->firstWhere('payment_id', $payment->id);

            if (! $item || ! $item['changed']) {
                continue;
            }

            $payment->update([
                'amount' => $item['new_amount'],
                'remaining_amount' => $item['new_remaining'],
                'payment_status' => $item['new_status'],
                'ppn_amount' => $plan['ppn_amount'],
                'pph_amount' => $plan['pph_amount'],
            ]);

            if ($item['new_status'] === 'paid') {
                $this->order->where('code', $payment->orderCode)->update(['status' => 6]);
            }

            $changed = true;
        }

        $warnings = [];

        if ($changed) {
            $overpaid = collect($plan['items'])->filter(fn ($item) => $item['overpaid']);

            if ($overpaid->isNotEmpty()) {
                $warnings[] = 'Nota '.$notaNumber.': nominal order '
                    .$overpaid->pluck('order_code')->implode(', ')
                    .' lebih kecil dari pembayaran yang sudah tercatat (kelebihan bayar).';
            }

            $this->logActivity($title, $payments->first(), 'Sync Nota '.$notaNumber.' dari harga order');
        }

        return ['changed' => $changed, 'warnings' => $warnings];
    }

    /**
     * Sinkronkan nominal seluruh nota yang belum memiliki pembayaran sama sekali.
     *
     * Nota yang sudah dibayar (sebagian/lunas) sengaja dilewati agar nominal
     * yang sudah menjadi dasar transaksi kas/bank tidak berubah otomatis.
     *
     * @return int Jumlah nota yang berubah
     */
    public function syncPendingNotas(string $title = 'Vendor Payment'): int
    {
        $notaNumbers = $this->service->newQuery()
            ->whereNotNull('nota_number')
            ->get(['id', 'nota_number', 'paid_amount', 'payment_status'])
            ->groupBy('nota_number')
            ->filter(fn ($rows) => $rows->every(fn ($row) => (int) round((float) $row->paid_amount) === 0
                && $row->payment_status === 'pending'))
            ->keys();

        $changed = 0;

        foreach ($notaNumbers as $notaNumber) {
            try {
                if ($this->syncNotaFromOrders($notaNumber, $title)['changed']) {
                    $changed++;
                }
            } catch (\Throwable $th) {
                report($th);
            }
        }

        return $changed;
    }

    /**
     * Sinkronkan semua nota yang memuat order tertentu.
     *
     * @return array{changed: bool, warnings: array<int, string>}
     */
    public function syncNotaForOrder(string $orderCode, string $title = 'Vendor Payment'): array
    {
        $notaNumbers = $this->service->newQuery()
            ->where('orderCode', $orderCode)
            ->whereNotNull('nota_number')
            ->pluck('nota_number')
            ->unique();

        $changed = false;
        $warnings = [];

        foreach ($notaNumbers as $notaNumber) {
            $result = $this->syncNotaFromOrders($notaNumber, $title);
            $changed = $changed || $result['changed'];
            $warnings = array_merge($warnings, $result['warnings']);
        }

        return ['changed' => $changed, 'warnings' => $warnings];
    }

    /**
     * Versi aman untuk alur simpan order: kegagalan sinkronisasi tidak boleh
     * membatalkan perubahan order, cukup menjadi peringatan di UI.
     */
    public function syncNotaForOrderSafely(string $orderCode, string $title = 'Vendor Payment'): void
    {
        try {
            $result = $this->syncNotaForOrder($orderCode, $title);
        } catch (\Throwable $th) {
            report($th);

            $this->flashWarning('Nominal nota vendor gagal disinkronkan dari harga order. Silakan periksa menu Vendor → Invoice.');

            return;
        }

        foreach ($result['warnings'] as $warning) {
            $this->flashWarning($warning);
        }
    }

    /**
     * Flash peringatan bila session tersedia (aman saat dipanggil di CLI/queue).
     */
    private function flashWarning(string $message): void
    {
        try {
            session()->flash('warning', $message);
        } catch (\Throwable $th) {
            logger()->warning($message);
        }
    }

    /**
     * Sinkronisasi manual (tombol per baris nota) yang sudah dikonfirmasi user.
     *
     * @return array{changed: bool, warnings: array<int, string>, nota_number: ?string}
     */
    public function syncNotaByOrderCode(string $orderCode, string $title = 'Vendor Payment'): array
    {
        $snapshot = $this->service->newQuery()->where('orderCode', $orderCode)->first();

        if (! $snapshot) {
            throw new \DomainException('Data nota tidak ditemukan.', 422);
        }

        if (! $snapshot->nota_number) {
            throw new \DomainException('Order ini belum memiliki nota.', 422);
        }

        $result = $this->syncNotaFromOrders($snapshot->nota_number, $title);
        $result['nota_number'] = $snapshot->nota_number;

        return $result;
    }

    public function cancelNota($orderCode, $title): void
    {
        $snapshot = $this->service->newQuery()
            ->where('orderCode', $orderCode)
            ->first();

        if (! $snapshot) {
            throw new \DomainException('Data nota tidak ditemukan.', 422);
        }

        $paymentsInNota = $this->service->newQuery()
            ->when(
                $snapshot->nota_number,
                fn ($query) => $query->where('nota_number', $snapshot->nota_number),
                fn ($query) => $query->whereKey($snapshot->id)
            )
            ->orderBy('orderCode')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $vendorPayment = $paymentsInNota->firstWhere('orderCode', $orderCode);

        if (! $vendorPayment || $paymentsInNota->isEmpty()) {
            throw new \DomainException('Data nota telah berubah. Muat ulang halaman.', 409);
        }

        $hasHistory = $this->paymentHistory->newQuery()
            ->whereIn('vendor_payment_id', $paymentsInNota->pluck('id'))
            ->lockForUpdate()
            ->exists();
        $alreadyPaid = $paymentsInNota->contains(function ($payment) {
            return (int) round((float) $payment->paid_amount) > 0
                || $payment->payment_status !== 'pending';
        });

        if ($hasHistory || $alreadyPaid) {
            throw new \DomainException(
                'Nota '.($vendorPayment->nota_number ?: '-').' sudah memiliki pembayaran. Batalkan batch pembayaran terlebih dahulu.',
                409
            );
        }

        foreach ($paymentsInNota as $payment) {
            $payment->forceDelete();
        }

        $this->logActivity(
            $title,
            $vendorPayment,
            $vendorPayment->nota_number
                ? 'Cancel Nota '.$vendorPayment->nota_number.' (All associated orders reset)'
                : 'Cancel Unassigned Payment Record'
        );
    }
}
