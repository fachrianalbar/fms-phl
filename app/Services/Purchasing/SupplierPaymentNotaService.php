<?php

namespace App\Services\Purchasing;

use App\Models\Inventory\Supplier;
use App\Models\Purchasing\Purchase;
use App\Models\Purchasing\SupplierPaymentNota;
use App\Models\Purchasing\SupplierPaymentNotaDetail;
use App\Services\Report\SupplierPaymentReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupplierPaymentNotaService
{
    public function __construct(private readonly PurchasePaymentService $paymentService) {}

    /**
     * PO yang sedang terkunci di nota aktif (pending).
     *
     * @return array<string, string> purchaseCode => notaCode
     */
    public static function activeLocks(array $purchaseCodes = []): array
    {
        $query = SupplierPaymentNotaDetail::query()
            ->join('supplier_payment_nota', 'supplier_payment_nota.code', '=', 'supplier_payment_nota_detail.notaCode')
            ->where('supplier_payment_nota.status', 'pending');

        if ($purchaseCodes !== []) {
            $query->whereIn('supplier_payment_nota_detail.purchaseCode', $purchaseCodes);
        }

        return $query
            ->pluck('supplier_payment_nota_detail.notaCode', 'supplier_payment_nota_detail.purchaseCode')
            ->all();
    }

    /**
     * Daftar PO belum lunas milik supplier untuk dipilih saat membuat nota.
     */
    public function unpaidPurchases(string $supplierCode): Collection
    {
        $purchases = Purchase::query()
            ->with('details')
            ->where('supplierCode', $supplierCode)
            ->whereNull('deleted_at')
            ->orderBy('date')
            ->orderBy('time')
            ->orderBy('code')
            ->get()
            ->filter(function (Purchase $purchase) {
                $billing = $this->paymentService->billingOf($purchase);
                $paid = (int) round((float) ($purchase->paidAmount ?? 0));

                return $billing > 0 && $billing - $paid > 0 && $purchase->paymentStatus !== 'Paid';
            })
            ->values();

        $locks = self::activeLocks($purchases->pluck('code')->all());
        $breakdowns = $this->paymentService->resolveVehicleBreakdownForPurchases($purchases);

        return $purchases->map(function (Purchase $purchase) use ($locks, $breakdowns) {
            $billing = $this->paymentService->billingOf($purchase);
            $paid = (int) round((float) ($purchase->paidAmount ?? 0));

            return (object) [
                'code' => $purchase->code,
                'date' => $purchase->date ? Carbon::parse($purchase->date)->format('Y-m-d') : null,
                'dateLabel' => $purchase->date ? Carbon::parse($purchase->date)->format('d-m-Y') : '-',
                'dueDateLabel' => $purchase->dueDate && Carbon::parse($purchase->dueDate)->year >= 2020
                    ? Carbon::parse($purchase->dueDate)->format('d-m-Y')
                    : '-',
                'billing' => $billing,
                'paid' => $paid,
                'remaining' => max(0, $billing - $paid),
                'lockedByNota' => $locks[$purchase->code] ?? null,
                'vehicleText' => $this->paymentService->formatVehicleBreakdownText($breakdowns[$purchase->code] ?? [], 'unpaid'),
            ];
        });
    }

    /**
     * Buat nota pembayaran supplier dari PO terpilih.
     *
     * @param  array<int, array{purchase_code: string, amount: int}>  $items
     */
    public function create(string $supplierCode, array $items, ?string $description, ?string $createdBy): SupplierPaymentNota
    {
        $supplier = Supplier::query()->where('code', $supplierCode)->whereNull('deleted_at')->first();
        if (! $supplier) {
            throw new \DomainException('Supplier tidak ditemukan.', 422);
        }

        $items = collect($items)
            ->map(fn ($item) => [
                'purchase_code' => trim((string) ($item['purchase_code'] ?? '')),
                'amount' => (int) ($item['amount'] ?? 0),
            ])
            ->filter(fn ($item) => $item['purchase_code'] !== '')
            ->values();

        if ($items->isEmpty()) {
            throw new \DomainException('Pilih minimal satu PO untuk dibuatkan nota.', 422);
        }

        if ($items->pluck('purchase_code')->unique()->count() !== $items->count()) {
            throw new \DomainException('Data PO tidak boleh duplikat.', 422);
        }

        if ($items->contains(fn ($item) => $item['amount'] < 1)) {
            throw new \DomainException('Nominal pembayaran setiap PO harus berupa rupiah positif.', 422);
        }

        return DB::transaction(function () use ($supplierCode, $items, $description, $createdBy) {
            $purchaseCodes = $items->pluck('purchase_code')->all();

            $purchases = Purchase::query()
                ->with('details')
                ->whereIn('code', $purchaseCodes)
                ->lockForUpdate()
                ->get()
                ->keyBy('code');

            if ($purchases->count() !== count($purchaseCodes)) {
                throw new \DomainException('Satu atau beberapa PO tidak ditemukan.', 422);
            }

            $locks = self::activeLocks($purchaseCodes);

            $details = [];
            $total = 0;

            foreach ($items as $item) {
                $purchase = $purchases->get($item['purchase_code']);

                if ($purchase->supplierCode !== $supplierCode) {
                    throw new \DomainException('PO '.$purchase->code.' bukan milik supplier yang dipilih. Satu nota hanya untuk satu supplier.', 422);
                }

                if (isset($locks[$purchase->code])) {
                    throw new \DomainException('PO '.$purchase->code.' sudah masuk nota '.$locks[$purchase->code].' yang menunggu pembayaran.', 409);
                }

                $billing = $this->paymentService->billingOf($purchase);
                $paid = (int) round((float) ($purchase->paidAmount ?? 0));
                $remaining = max(0, $billing - $paid);

                if ($remaining < 1 || $purchase->paymentStatus === 'Paid') {
                    throw new \DomainException('PO '.$purchase->code.' sudah lunas.', 409);
                }

                if ($item['amount'] > $remaining) {
                    throw new \DomainException('Nominal nota untuk PO '.$purchase->code.' melebihi sisa tagihan.', 422);
                }

                $details[] = [
                    'purchaseCode' => $purchase->code,
                    'amount' => $item['amount'],
                    'expectedRemaining' => $remaining,
                ];
                $total += $item['amount'];
            }

            $nota = SupplierPaymentNota::create([
                'code' => $this->generateNotaCode(),
                'supplierCode' => $supplierCode,
                'status' => 'pending',
                'totalAmount' => $total,
                'description' => $description,
                'createdBy' => $createdBy,
            ]);

            foreach ($details as $detail) {
                SupplierPaymentNotaDetail::create([
                    'notaCode' => $nota->code,
                    'purchaseCode' => $detail['purchaseCode'],
                    'amount' => $detail['amount'],
                    'expectedRemaining' => $detail['expectedRemaining'],
                ]);
            }

            return $nota->fresh('details');
        });
    }

    public function cancel(SupplierPaymentNota $nota): SupplierPaymentNota
    {
        if (! $nota->isPending()) {
            throw new \DomainException('Hanya nota yang menunggu pembayaran yang dapat dibatalkan.', 409);
        }

        $nota->status = 'cancelled';
        $nota->save();

        return $nota;
    }

    /**
     * Bayar nota: jalankan pembayaran asli (batch) lalu tandai nota lunas.
     */
    public function pay(SupplierPaymentNota $nota, string $paidDate, string $userBankCode, ?string $paidBy): SupplierPaymentNota
    {
        if (! $nota->isPending()) {
            throw new \DomainException('Nota ini sudah tidak menunggu pembayaran.', 409);
        }

        $nota->loadMissing('details');

        $payments = $nota->details
            ->sortBy('purchaseCode', SORT_STRING)
            ->map(fn (SupplierPaymentNotaDetail $detail) => [
                'purchase_code' => $detail->purchaseCode,
                'amount' => (int) $detail->amount,
                'expected_remaining' => (int) $detail->expectedRemaining,
            ])
            ->values()
            ->all();

        $request = new Request([
            'requestKey' => (string) Str::uuid(),
            'payments' => $payments,
            'date' => $paidDate,
            'userBankCode' => $userBankCode,
            'description' => 'Pembayaran nota '.$nota->code,
            'supplierPaymentNotaCode' => $nota->code,
        ]);

        $result = DB::transaction(fn () => $this->paymentService->storeBatch($request, 'Nota Pembayaran Supplier'));

        $nota->status = 'paid';
        $nota->paidDate = $paidDate;
        $nota->userBankCode = $userBankCode;
        $nota->batchCode = $result['batch_code'];
        $nota->paidBy = $paidBy;
        $nota->save();

        return $nota;
    }

    /**
     * Rincian nota terkelompok per perusahaan mobil (untuk tampil & cetak),
     * urut tanggal pembelian terlama dulu.
     */
    public function groupedDetail(SupplierPaymentNota $nota): array
    {
        $nota->loadMissing(['details.purchase.details', 'supplier']);

        $purchases = $nota->details
            ->map(fn (SupplierPaymentNotaDetail $detail) => $detail->purchase)
            ->filter()
            ->values();

        $breakdowns = $this->paymentService->resolveVehicleBreakdownForPurchases($purchases);

        $blocks = [];
        foreach (SupplierPaymentReportService::GROUPS as $key => $label) {
            $blocks[$key] = ['label' => $label, 'rows' => [], 'total' => 0];
        }

        $details = $nota->details
            ->sortBy(fn (SupplierPaymentNotaDetail $detail) => ($detail->purchase?->date ?? '').' '.($detail->purchase?->time ?? '').' '.$detail->purchaseCode)
            ->values();

        foreach ($details as $detail) {
            $purchase = $detail->purchase;
            $amount = (int) $detail->amount;
            $dateLabel = $purchase?->date ? Carbon::parse($purchase->date)->format('d-m-Y') : '-';
            $buckets = $breakdowns[$detail->purchaseCode] ?? [];

            $allocations = $this->allocateToBuckets($buckets, $amount);

            if ($allocations === []) {
                $blocks['lainnya']['rows'][] = [
                    'purchaseCode' => $detail->purchaseCode,
                    'dateLabel' => $dateLabel,
                    'plate' => '-',
                    'amount' => $amount,
                ];
                $blocks['lainnya']['total'] += $amount;
                continue;
            }

            foreach ($allocations as $allocation) {
                $key = SupplierPaymentReportService::groupKey($allocation['owner_name'] ?? null);
                $blocks[$key]['rows'][] = [
                    'purchaseCode' => $detail->purchaseCode,
                    'dateLabel' => $dateLabel,
                    'plate' => $allocation['plate_number'] ?: '-',
                    'amount' => $allocation['amount'],
                ];
                $blocks[$key]['total'] += $allocation['amount'];
            }
        }

        $blocks = array_filter($blocks, fn ($block) => $block['rows'] !== []);

        return [
            'blocks' => $blocks,
            'grandTotal' => (int) $nota->totalAmount,
        ];
    }

    /**
     * Bagi nominal nota ke bucket kendaraan secara proporsional terhadap
     * nilai bucket (sisa pembulatan ke bucket terbesar).
     */
    private function allocateToBuckets(array $buckets, int $amount): array
    {
        $normalized = [];

        foreach ($buckets as $bucket) {
            $remaining = (int) round((float) ($bucket['remaining_amount'] ?? 0));
            $billing = (int) round((float) ($bucket['billing_amount'] ?? 0));
            $bucketAmount = $remaining > 0 ? $remaining : $billing;
            $normalized[] = [
                'plate_number' => (string) ($bucket['plate_number'] ?? ''),
                'owner_name' => (string) ($bucket['owner_name'] ?? ''),
                'weight' => max(0, $bucketAmount),
            ];
        }

        $totalWeight = array_sum(array_column($normalized, 'weight'));
        if ($normalized === [] || $totalWeight <= 0) {
            return [];
        }

        $allocated = 0;
        $result = [];
        $largestIndex = 0;

        foreach ($normalized as $index => $bucket) {
            $share = (int) floor($amount * $bucket['weight'] / $totalWeight);
            $result[] = [
                'plate_number' => $bucket['plate_number'],
                'owner_name' => $bucket['owner_name'],
                'amount' => $share,
            ];
            $allocated += $share;
            if ($bucket['weight'] > $normalized[$largestIndex]['weight']) {
                $largestIndex = $index;
            }
        }

        $result[$largestIndex]['amount'] += $amount - $allocated;

        return array_values(array_filter($result, fn ($row) => $row['amount'] > 0));
    }

    private function generateNotaCode(): string
    {
        $year = now()->format('Y');
        $prefix = 'NPS/';

        $last = SupplierPaymentNota::query()
            ->where('code', 'like', $prefix.'%/'.$year)
            ->lockForUpdate()
            ->orderByDesc('code')
            ->value('code');

        $seq = 1;
        if ($last && preg_match('#^NPS/(\d+)/\d{4}$#', $last, $matches)) {
            $seq = (int) $matches[1] + 1;
        }

        return $prefix.str_pad((string) $seq, 4, '0', STR_PAD_LEFT).'/'.$year;
    }
}
