<?php

namespace App\Services\Report;

use App\Models\Finance\Invoice;
use App\Models\Operational\Order;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class OverallReportService
{
    public function __construct(private readonly ?ProfitLossService $profitLossService = null) {}

    /**
     * Query dasar Order dengan eager-load lengkap untuk Laporan Keseluruhan.
     *
     * @param  array{startDate: ?string, endDate: ?string, plateNumber?: ?string, customerCode: ?string, fleetCompanyCode: ?string, factoryStatus: ?string, vendorStatus: ?string}  $filters
     */
    public function filteredQuery(array $filters): Builder
    {
        $query = Order::query()
            ->with([
                'customer.company',
                'material',
                // withTrashed: material yang sudah dihapus dari master tetap
                // tampil di laporan historis sesuai input order saat itu.
                'orderMaterial.material' => fn ($q) => $q->withTrashed(),
                'route.material',
                'route.originLocation',
                'route.destinationLocation',
                'fleet.company',
                'invoiceDetail.invoice.details.order.cost',
                'invoiceDetail.invoice.payments',
                'invoiceDetail.invoice.claims',
                'vendorPayments.paymentHistory',
                'orderPayment.paymentHistory',
                'cost.costComponent',
                'orderCommissions.costComponent',
                'orderCommissions.commissionReport',
            ])
            ->whereNull('order.deleted_at');

        if ($filters['startDate']) {
            $query->whereDate('order.orderDate', '>=', $filters['startDate']);
        }

        if ($filters['endDate']) {
            $query->whereDate('order.orderDate', '<=', $filters['endDate']);
        }

        if (! empty($filters['plateNumber'])) {
            $query->wherePlateNumberLike(trim((string) $filters['plateNumber']));
        }

        if ($filters['customerCode']) {
            $query->where('order.customerCode', $filters['customerCode']);
        }

        if ($filters['fleetCompanyCode']) {
            $fleetCompanyCode = $filters['fleetCompanyCode'];
            $query->whereHas('fleet', fn (Builder $q) => $q->where('fleetCompanyCode', $fleetCompanyCode));
        }

        if ($filters['factoryStatus'] === 'paid') {
            $query->where(function (Builder $q) {
                $q->whereHas('invoiceDetail.invoice', fn (Builder $inv) => $inv->where('status', Invoice::STATUS_FULL))
                    ->orWhere(function (Builder $direct) {
                        $direct->whereDoesntHave('invoiceDetail.invoice')
                            ->whereHas('orderPayment', fn (Builder $op) => $op->where('status', 1));
                    });
            });
        } elseif ($filters['factoryStatus'] === 'unpaid') {
            $query->where(function (Builder $q) {
                $q->whereHas('invoiceDetail.invoice', fn (Builder $inv) => $inv->where('status', '<>', Invoice::STATUS_FULL))
                    ->orWhere(function (Builder $direct) {
                        $direct->whereDoesntHave('invoiceDetail.invoice')
                            ->whereDoesntHave('orderPayment', fn (Builder $op) => $op->where('status', 1));
                    });
            });
        }

        if ($filters['vendorStatus'] === 'paid') {
            $query->whereHas('vendorPayments', fn (Builder $vp) => $vp->where('payment_status', 'paid'));
        } elseif ($filters['vendorStatus'] === 'unpaid') {
            $query->whereDoesntHave('vendorPayments', fn (Builder $vp) => $vp->where('payment_status', 'paid'));
        }

        return $query;
    }

    /**
     * Pencarian global yang dipakai seragam oleh DataTable, Totals, Excel, dan PDF.
     */
    public function applySearch(Builder $query, string $search): Builder
    {
        $search = trim($search);
        if ($search === '') {
            return $query;
        }

        $query->where(function (Builder $q) use ($search) {
            $q->where('order.code', 'like', "%{$search}%")
                ->orWhere('order.plateNumber', 'like', "%{$search}%")
                ->orWhere('order.notes', 'like', "%{$search}%")
                ->orWhere('order.returnDescription', 'like', "%{$search}%")
                ->orWhereRaw("DATE_FORMAT(order.orderDate, '%d-%m-%Y') LIKE ?", ["%{$search}%"])
                ->orWhereHas('customer', fn (Builder $c) => $c->where('name', 'like', "%{$search}%"))
                ->orWhereHas('orderMaterial.material', fn (Builder $m) => $m->withTrashed()->where('name', 'like', "%{$search}%"))
                ->orWhereHas('material', fn (Builder $m) => $m->where('name', 'like', "%{$search}%"))
                ->orWhere(function (Builder $fallback) use ($search) {
                    $fallback->whereDoesntHave('orderMaterial')
                        ->whereNull('order.materialCode')
                        ->whereHas('route', fn (Builder $r) => $r->where('description', 'like', "%{$search}%")
                            ->orWhereHas('material', fn (Builder $m) => $m->where('name', 'like', "%{$search}%")));
                })
                ->orWhereHas('fleet', fn (Builder $f) => $f->where('plateNumber', 'like', "%{$search}%")
                    ->orWhereHas('company', fn (Builder $fc) => $fc->where('name', 'like', "%{$search}%")))
                ->orWhereHas('route.originLocation', fn (Builder $l) => $l->where('name', 'like', "%{$search}%"))
                ->orWhereHas('route.destinationLocation', fn (Builder $l) => $l->where('name', 'like', "%{$search}%"))
                ->orWhereHas('invoiceDetail.invoice', fn (Builder $inv) => $inv->where('invoiceNumber', 'like', "%{$search}%"))
                ->orWhereHas('vendorPayments', fn (Builder $vp) => $vp->where('nota_number', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"))
                ->orWhereHas('orderPayment', fn (Builder $op) => $op->where('nota_number', 'like', "%{$search}%")->orWhere('code', 'like', "%{$search}%"));
        });

        return $query;
    }

    /**
     * Hitung 34 kolom laporan keseluruhan untuk 1 order secara konsisten (DataTable, Excel, PDF).
     *
     * @return array<string, mixed>
     */
    public function buildRow(Order $order, array &$invoiceWeightCache = []): array
    {
        // 1. Info Order (8 kolom)
        $orderDate = $order->orderDate ? Carbon::parse($order->orderDate)->format('d-m-Y') : '-';
        $plateNumber = $order->plateNumber ?: ($order->fleet?->plateNumber ?? '-');
        $customerName = $order->customer?->name ?? '-';
        // Jenis barang: utamakan material yang diinput di order (order_material);
        // bila user belum input material di order, baru ambil dari rute.
        $orderMaterialNames = $order->orderMaterial
            ->map(fn ($om) => $om->material?->name)
            ->filter()
            ->unique()
            ->values();
        $materialName = $orderMaterialNames->isNotEmpty()
            ? $orderMaterialNames->implode(', ')
            : ($order->material?->name ?? ($order->route?->material_label ?: '-'));
        $origin = $order->route?->originLocation?->name ?? '-';
        $destination = $order->route?->destinationLocation?->name ?? '-';
        $fleetOwner = $order->fleet?->company?->name ?? '-';
        $expeditionName = $order->customer?->company?->name ?? '-';

        // Biaya ditagihkan (on charge) masuk omset pabrik & customer,
        // ditampilkan sebagai kolom tersendiri di kedua blok.
        $onChargeAmount = (float) ($order->cost ?? collect())
            ->filter(fn ($cost) => strtolower(trim((string) ($cost->type ?? ''))) === 'on charge')
            ->sum('nominal');

        // 2. Blok Pabrik / Piutang (11 kolom)
        $factoryTonase = (float) ($order->qty ?? 0);
        $factoryOa = (float) ($order->price ?? 0);
        $routeAmount = (float) ($order->routeAmount ?? 0);
        $factoryAmount = ($routeAmount > 0 ? $routeAmount : ($factoryTonase * $factoryOa)) + $onChargeAmount;
        $factoryOnCharge = $onChargeAmount;

        $invoice = $order->invoiceDetail?->invoice;
        $invoiceOrderCount = $invoice ? max($invoice->details->count(), 1) : 1;
        $invoiceRouteAmount = $invoice ? (float) ($invoice->routeAmount ?? 0) : 0.0;
        $invoiceBase = $invoice
            ? ($invoiceRouteAmount > 0 ? $invoiceRouteAmount : (float) ($invoice->invoiceAmount ?? 0))
            : 0.0;
        $shareRatio = ($invoice && $invoiceBase > 0 && $invoiceOrderCount > 1)
            ? min(1.0, $factoryAmount / $invoiceBase)
            : ($invoiceOrderCount > 1 ? 1 / $invoiceOrderCount : 1.0);

        $profitLoss = $this->profitLossService ?? app(ProfitLossService::class);

        if ($invoice) {
            // Prorata PPh mengikuti basis invoice (pphBaseType: 'route' vs 'subtotal')
            // dengan bobot aktual per order di invoice.details agar On Charge order lain tidak bocor.
            $invoicePph = (float) ($invoice->pphAmount ?? 0);
            $hasLoadedDetailOrders = ($invoice->details ?? collect())
                ->contains(fn ($detail) => $detail->order !== null);

            if ($invoicePph <= 0) {
                $factoryTax = 0.0;
            } elseif ($invoiceOrderCount <= 1 || $hasLoadedDetailOrders) {
                $factoryTax = $profitLoss->resolveOrderTax($order, $invoiceWeightCache);
            } else {
                $factoryTax = round($invoicePph * $shareRatio, 2);
            }
        } else {
            // Order belum punya invoice: hitung estimasi PPh dari setting master customer
            // (menghormati customer.pph dan customer.pphBaseType, selaras ProfitLossService).
            $factoryTax = $profitLoss->resolveEstimatedCustomerTax($order);
        }
        $factoryClaim = $invoice ? round((float) $invoice->claims->sum('amount') * $shareRatio, 2) : 0.0;
        $factoryTotal = $factoryAmount - $factoryTax - $factoryClaim;
        $factoryInvoiceNo = $invoice ? ($invoice->invoiceNumber ?: ($invoice->code ?: '-')) : '-';

        $factoryDp = 0.0;
        $factoryPaymentDate = '-';
        $factoryPaid = false;

        if (! $invoice && $order->orderPayment) {
            // Pembayaran Langsung (customer non-invoice): blok pabrik membaca nota pembayaran langsung.
            $direct = $order->orderPayment;
            $factoryAmount = (float) ($direct->cost ?? 0) + (float) ($direct->additional_cost ?? 0);
            $factoryOnCharge = (float) ($direct->additional_cost ?? 0);
            // PPh pembayaran langsung: pakai nilai tersimpan di nota; bila belum tersimpan,
            // hitung dari setting PPh master customer (persen x subtotal), sama seperti
            // DirectPaymentService::orderFinancials(). Customer tanpa setting PPh = tidak dipotong.
            if (isset($direct->pph)) {
                $factoryTax = (float) $direct->pph;
            } elseif (isset($order->customer->pph) && (float) $order->customer->pph > 0) {
                $directPphBase = $order->resolvesPphIncludeOnCharge()
                    ? $factoryAmount
                    : (float) ($direct->cost ?? 0);
                $factoryTax = round($directPphBase * ((float) $order->customer->pph / 100), 2);
            } else {
                $factoryTax = 0.0;
            }
            $factoryClaim = (float) ($direct->claim ?? 0);
            $factoryTotal = $factoryAmount - $factoryTax - $factoryClaim;
            $factoryInvoiceNo = $direct->nota_number ?: ($direct->code ?: '-');
            $factoryPaid = (int) $direct->status === 1;

            $histories = $direct->paymentHistory->sortBy('date')->values();
            $lastPayDate = $histories->max('date');
            $factoryPaymentDate = $lastPayDate ? Carbon::parse($lastPayDate)->format('d-m-Y') : '-';

            if (! $factoryPaid) {
                $factoryDp = (float) $histories->sum('nominal');
            } elseif ($histories->count() > 1) {
                $factoryDp = (float) $histories->slice(0, -1)->sum('nominal');
            }
        }

        if ($invoice) {
            $payments = $invoice->payments->sortBy('paymentDate')->values();
            $factoryPaid = (int) $invoice->status === Invoice::STATUS_FULL;

            if ($payments->isNotEmpty()) {
                $lastPayDate = $payments->max('paymentDate');
                $factoryPaymentDate = $lastPayDate ? Carbon::parse($lastPayDate)->format('d-m-Y') : '-';

                if (! $factoryPaid) {
                    $factoryDp = round((float) $payments->sum('amount') * $shareRatio, 2);
                } elseif ($payments->count() > 1) {
                    $factoryDp = round((float) $payments->slice(0, -1)->sum('amount') * $shareRatio, 2);
                }
            }
        }

        $factoryStatus = $factoryPaid ? 'Lunas' : 'Belum Lunas';

        // 3. Blok Komisi (4 kolom)
        $commissions = $order->orderCommissions;
        $commissionNames = [];
        $commissionAmount = 0.0;
        $commissionPaymentDate = '-';
        $commissionStatus = '-';

        if ($commissions->isNotEmpty()) {
            $commissionNames = $commissions
                ->map(fn ($c) => $c->costComponent?->name)
                ->filter()
                ->unique()
                ->values()
                ->all();
            $commissionAmount = (float) $commissions->sum('amount');

            $latestCommDate = $commissions
                ->map(fn ($c) => $c->payment_date?->format('Y-m-d') ?? $c->commissionReport?->payment_date?->format('Y-m-d'))
                ->filter()
                ->max();
            $commissionPaymentDate = $latestCommDate ? Carbon::parse($latestCommDate)->format('d-m-Y') : '-';

            $allPaid = $commissions->every(function ($c) {
                $st = strtolower((string) $c->status);

                return in_array($st, ['paid', 'lunas', 'processed', '1'], true) || $c->payment_date !== null;
            });
            $commissionStatus = $commissionAmount > 0 ? ($allPaid ? 'Lunas' : 'Belum Lunas') : '-';
        } else {
            $commissionCosts = $order->cost->filter(function ($cost) {
                $compName = strtolower((string) ($cost->componentName ?: $cost->costComponent?->name));

                return str_contains($compName, 'komisi');
            });

            if ($commissionCosts->isNotEmpty()) {
                $commissionNames = $commissionCosts
                    ->map(fn ($c) => $c->componentName ?: $c->costComponent?->name)
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
                $commissionAmount = (float) $commissionCosts->sum('nominal');
                $commissionStatus = $commissionAmount > 0 ? 'Belum Lunas' : '-';
            }
        }

        $commissionName = $commissionNames !== [] ? implode(', ', $commissionNames) : '-';

        // 4. Blok Customer / Nota Pembayaran Vendor (10 kolom)
        $vendorTonase = (float) ($order->qty ?? 0);
        // Cast decimal:2 di model Order mengembalikan string "0.00" (truthy di PHP),
        // sehingga harus dibanding > 0 secara numerik agar fallback ke personalVendorPrice* berjalan.
        $vendorPriceSingle = (float) ($order->vendorPriceSingle ?? 0);
        $personalVendorPriceSingle = (float) ($order->personalVendorPriceSingle ?? 0);
        $vendorOa = $vendorPriceSingle > 0 ? $vendorPriceSingle : $personalVendorPriceSingle;
        $vendorReturnDate = $order->returnDate ? Carbon::parse($order->returnDate)->format('d-m-Y') : '-';

        $orderVendorPrice = (float) ($order->vendorPrice ?? 0);
        $orderPersonalVendorPrice = (float) ($order->personalVendorPrice ?? 0);
        $baseVendorAmount = $orderVendorPrice > 0
            ? $orderVendorPrice
            : ($orderPersonalVendorPrice > 0 ? $orderPersonalVendorPrice : ($vendorTonase * $vendorOa));

        if ($vendorOa <= 0 && $baseVendorAmount > 0 && $vendorTonase > 0) {
            $vendorOa = round($baseVendorAmount / $vendorTonase, 2);
        }

        $vendorOnCharge = $onChargeAmount;
        $grossVendorAmount = $baseVendorAmount + $vendorOnCharge;

        // Aturan PPh vendor mengikuti VendorPaymentService::generateNota():
        // perusahaan customer PRIBADI bebas PPh; selain itu pakai tarif fleet_company.pph.
        $customerCompanyName = strtoupper(trim((string) ($order->customer?->company?->name ?? '')));
        $defaultVendorPphRate = $customerCompanyName === 'PRIBADI'
            ? 0.0
            : max(0.0, min(100.0, (float) ($order->fleet?->company?->pph ?? 0)));

        $vendorPayment = $order->vendorPayments->first();

        if ($vendorPayment) {
            $vpAmount = (float) ($vendorPayment->amount ?? 0);
            $vpPphRate = (float) ($vendorPayment->pph_rate ?? 0);
            $vpPphAmount = (float) ($vendorPayment->pph_amount ?? 0);
            $vpClaimAmount = (float) ($vendorPayment->claim_amount ?? 0);
            $hasFinalNota = filled($vendorPayment->nota_number);

            // Jumlah Harga = DPP bruto order (harga dasar vendor + On Charge).
            // Di vendor_payment, kolom amount sudah net (DPP + PPN - PPh - Claim)
            // dan pph_amount adalah total PPh 1 nota (bisa multi-order).
            $vendorAmount = $grossVendorAmount > 0 ? $grossVendorAmount : $vpAmount;

            if ($vpPphRate > 0) {
                $vendorTax = round($vendorAmount * ($vpPphRate / 100), 2);
                $vendorTotal = $vpAmount;
            } elseif ($vpPphAmount > 0) {
                $vendorTax = $vpPphAmount;
                $vendorTotal = ($grossVendorAmount > 0 && abs($grossVendorAmount - $vpAmount) >= 1)
                    ? $vpAmount
                    : max(0.0, round($vendorAmount - $vendorTax - $vpClaimAmount, 2));
            } elseif (! $hasFinalNota && $defaultVendorPphRate > 0) {
                $vendorTax = round($vendorAmount * ($defaultVendorPphRate / 100), 2);
                $vendorTotal = round($vendorAmount - $vendorTax - $vpClaimAmount, 2);
            } else {
                $vendorTax = 0.0;
                $vendorTotal = $vpAmount;
            }

            $vendorNotaNo = $vendorPayment->nota_number ?: ($vendorPayment->code ?: '-');
            $vendorPaid = strtolower((string) $vendorPayment->payment_status) === 'paid';

            $histories = $vendorPayment->paymentHistory->sortBy('payment_date')->values();
            $lastVendorDate = $histories->max('payment_date');
            $vendorPaymentDate = $lastVendorDate ? Carbon::parse($lastVendorDate)->format('d-m-Y') : '-';

            if (! $vendorPaid) {
                $vendorDp = (float) ($vendorPayment->paid_amount ?? $histories->sum('amount'));
            } elseif ($histories->count() > 1) {
                $vendorDp = (float) $histories->slice(0, -1)->sum('amount');
            } else {
                $vendorDp = 0.0;
            }

            $vendorStatus = $vendorPaid ? 'Lunas' : 'Belum Lunas';
        } else {
            $vendorAmount = $grossVendorAmount;
            $vendorTax = $defaultVendorPphRate > 0
                ? round($vendorAmount * ($defaultVendorPphRate / 100), 2)
                : 0.0;
            $vendorTotal = round($vendorAmount - $vendorTax, 2);
            $vendorNotaNo = '-';
            $vendorDp = 0.0;
            $vendorPaymentDate = '-';
            $vendorStatus = 'Belum Lunas';
        }

        // 5. Ringkasan (2 kolom)
        $profit = self::calculateProfit($factoryTotal, $commissionAmount, $vendorTotal);
        $notesParts = array_values(array_filter([
            trim((string) ($order->notes ?? '')),
            trim((string) ($order->returnDescription ?? '')),
        ], fn (string $v) => $v !== ''));
        $notes = $notesParts !== [] ? implode(' | ', $notesParts) : '-';

        return [
            'order_date' => $orderDate,
            'plate_number' => $plateNumber,
            'customer_name' => $customerName,
            'material_name' => $materialName,
            'origin' => $origin,
            'destination' => $destination,
            'fleet_owner' => $fleetOwner,
            'expedition_name' => $expeditionName,
            'factory_tonase' => $factoryTonase,
            'factory_oa' => $factoryOa,
            'factory_on_charge' => $factoryOnCharge,
            'factory_amount' => $factoryAmount,
            'factory_tax' => $factoryTax,
            'factory_claim' => $factoryClaim,
            'factory_total' => $factoryTotal,
            'factory_invoice_no' => $factoryInvoiceNo,
            'factory_dp' => $factoryDp,
            'factory_payment_date' => $factoryPaymentDate,
            'factory_status' => $factoryStatus,
            'commission_name' => $commissionName,
            'commission_amount' => $commissionAmount,
            'commission_payment_date' => $commissionPaymentDate,
            'commission_status' => $commissionStatus,
            'vendor_tonase' => $vendorTonase,
            'vendor_oa' => $vendorOa,
            'vendor_on_charge' => $vendorOnCharge,
            'vendor_amount' => $vendorAmount,
            'vendor_tax' => $vendorTax,
            'vendor_total' => $vendorTotal,
            'vendor_return_date' => $vendorReturnDate,
            'vendor_nota_no' => $vendorNotaNo,
            'vendor_dp' => $vendorDp,
            'vendor_payment_date' => $vendorPaymentDate,
            'vendor_status' => $vendorStatus,
            'profit' => $profit,
            'notes' => $notes,
        ];
    }

    /**
     * Jumlahkan semua kolom angka dari baris-baris hasil buildRow()
     * untuk baris GRAND TOTAL (web, Excel, PDF).
     *
     * @param  iterable<array<string, mixed>>  $rows
     * @return array<string, float|int>
     */
    public function sumRows(iterable $rows): array
    {
        $keys = [
            'factory_tonase', 'factory_oa', 'factory_on_charge', 'factory_amount', 'factory_tax',
            'factory_claim', 'factory_total', 'factory_dp',
            'commission_amount',
            'vendor_tonase', 'vendor_oa', 'vendor_on_charge', 'vendor_amount', 'vendor_tax',
            'vendor_total', 'vendor_dp',
            'profit',
        ];

        $totals = array_fill_keys($keys, 0.0);
        $count = 0;

        foreach ($rows as $row) {
            $count++;
            foreach ($keys as $key) {
                $totals[$key] += (float) ($row[$key] ?? 0);
            }
        }

        $totals['count'] = $count;

        return $totals;
    }

    /**
     * Rumus Untung sesuai sheet Excel:
     * Total Jumlah Pabrik - Komisi - Total Jumlah Vendor.
     */
    public static function calculateProfit(float $factoryTotal, float $commissionAmount, float $vendorTotal): float
    {
        return round($factoryTotal - $commissionAmount - $vendorTotal, 2);
    }
}
