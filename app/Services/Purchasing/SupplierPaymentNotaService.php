<?php

namespace App\Services\Purchasing;

use App\Models\Bank\UserBank;
use App\Models\Inventory\Supplier;
use App\Models\Purchasing\Purchase;
use App\Models\Purchasing\SupplierPaymentNota;
use App\Models\Purchasing\SupplierPaymentNotaDetail;
use App\Models\Purchasing\SupplierPaymentNotaPayment;
use App\Services\Report\SupplierPaymentReportService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SupplierPaymentNotaService
{
    /**
     * Rekening sumber dana otomatis per perusahaan mobil.
     * Blok lain (stok/tanpa mobil) mengikuti rekening PHL.
     */
    public const GROUP_BANK_ACCOUNT_NUMBERS = [
        'wijaya' => '0209918899',
        'pribadi' => '0200414866',
        'phl' => '0208888351',
        'lainnya' => '0208888351',
        // Seluruh vendor luar dibayar jadi satu melalui rekening Hendri Wijaya.
        'vendor_luar' => '0200414866',
    ];

    /** Kunci blok vendor luar per nama perusahaan fleet eksternal. */
    public const VENDOR_BLOCK_PREFIX = 'vendor:';

    /** Kunci grup pembayaran gabungan seluruh vendor luar. */
    public const VENDOR_PAY_GROUP = 'vendor_luar';

    public function __construct(private readonly PurchasePaymentService $paymentService) {}

    /**
     * Rekening sumber dana bawaan untuk satu perusahaan mobil.
     */
    public function defaultBankForGroup(string $groupKey): ?UserBank
    {
        $accountNumber = self::GROUP_BANK_ACCOUNT_NUMBERS[$groupKey] ?? null;
        if ($accountNumber === null) {
            return null;
        }

        return UserBank::query()
            ->where('type', 2)
            ->where('rekening_type', 'internal')
            ->where('accountNumber', $accountNumber)
            ->whereNull('deleted_at')
            ->with('bank')
            ->first();
    }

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
    public function unpaidPurchases(string $supplierCode, ?string $startDate = null, ?string $endDate = null): Collection
    {
        $purchases = Purchase::query()
            ->with('details')
            ->where('supplierCode', $supplierCode)
            ->when($startDate, fn ($query) => $query->whereDate('date', '>=', $startDate))
            ->when($endDate, fn ($query) => $query->whereDate('date', '<=', $endDate))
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
     * Alokasi nominal nota per perusahaan mobil dan per PO, untuk pembayaran
     * terpisah per perusahaan.
     *
     * @return array<string, array{label: string, total: int, items: array<string, int>}>
     */
    public function payGroups(SupplierPaymentNota $nota): array
    {
        $grouped = $this->groupedDetail($nota);

        $groups = [];
        foreach ($grouped['blocks'] as $key => $block) {
            // Vendor luar tampil terpisah per vendor, tetapi dibayar jadi
            // satu grup melalui rekening Hendri Wijaya.
            $groupKey = str_starts_with($key, self::VENDOR_BLOCK_PREFIX)
                ? self::VENDOR_PAY_GROUP
                : $key;
            if (! isset($groups[$groupKey])) {
                $groups[$groupKey] = [
                    'label' => $groupKey === self::VENDOR_PAY_GROUP
                        ? 'Vendor Luar (gabungan)'
                        : $block['label'],
                    'total' => 0,
                    'items' => [],
                ];
            }
            foreach ($block['rows'] as $row) {
                $groups[$groupKey]['items'][$row['purchaseCode']] =
                    ($groups[$groupKey]['items'][$row['purchaseCode']] ?? 0) + (int) $row['amount'];
            }
            $groups[$groupKey]['total'] += (int) $block['total'];
        }

        return $groups;
    }

    /**
     * Bayar nota per perusahaan mobil: setiap perusahaan menjadi batch
     * pembayaran sendiri dengan tanggal bayar dan rekening sumber dana
     * masing-masing, lalu nota ditandai lunas.
     *
     * @param  array<string, array{paidDate: string, userBankCode: string}>  $groupPayments
     */
    public function pay(SupplierPaymentNota $nota, array $groupPayments, ?string $paidBy): SupplierPaymentNota
    {
        if (! $nota->isPending()) {
            throw new \DomainException('Nota ini sudah tidak menunggu pembayaran.', 409);
        }

        $nota->loadMissing('details');
        $groups = $this->payGroups($nota);

        foreach (array_keys($groups) as $key) {
            if (empty($groupPayments[$key]['paidDate']) || empty($groupPayments[$key]['userBankCode'])) {
                throw new \DomainException('Tanggal bayar dan sumber dana untuk '.$groups[$key]['label'].' wajib diisi.', 422);
            }
        }

        return DB::transaction(function () use ($nota, $groups, $groupPayments, $paidBy) {
            // Sisa tagihan berjalan per PO: PO yang terbagi ke beberapa
            // perusahaan dibayar bertahap antar-batch dalam transaksi ini.
            $remainingByPurchase = [];
            $purchases = Purchase::query()
                ->with('details')
                ->whereIn('code', $nota->details->pluck('purchaseCode')->all())
                ->lockForUpdate()
                ->get()
                ->keyBy('code');

            foreach ($nota->details as $detail) {
                $purchase = $purchases->get($detail->purchaseCode);
                $billing = $purchase ? $this->paymentService->billingOf($purchase) : 0;
                $paid = $purchase ? (int) round((float) ($purchase->paidAmount ?? 0)) : 0;
                $remainingByPurchase[$detail->purchaseCode] = max(0, $billing - $paid);
            }

            $batchCodes = [];
            $paidDates = [];

            foreach ($groups as $key => $group) {
                $payments = [];
                foreach ($group['items'] as $purchaseCode => $amount) {
                    if ($amount < 1) {
                        continue;
                    }
                    $payments[] = [
                        'purchase_code' => $purchaseCode,
                        'amount' => $amount,
                        'expected_remaining' => $remainingByPurchase[$purchaseCode] ?? 0,
                    ];
                    $remainingByPurchase[$purchaseCode] -= $amount;
                }

                if ($payments === []) {
                    continue;
                }

                $paidDate = $groupPayments[$key]['paidDate'];
                $userBankCode = $groupPayments[$key]['userBankCode'];

                $request = new Request([
                    'requestKey' => (string) Str::uuid(),
                    'payments' => $payments,
                    'date' => $paidDate,
                    'userBankCode' => $userBankCode,
                    'description' => 'Pembayaran nota '.$nota->code.' ('.$group['label'].')',
                    'supplierPaymentNotaCode' => $nota->code,
                ]);

                $result = $this->paymentService->storeBatch($request, 'Nota Pembayaran Supplier');

                SupplierPaymentNotaPayment::create([
                    'notaCode' => $nota->code,
                    'groupKey' => $key,
                    'groupLabel' => $group['label'],
                    'amount' => $group['total'],
                    'paidDate' => $paidDate,
                    'userBankCode' => $userBankCode,
                    'batchCode' => $result['batch_code'],
                ]);

                $batchCodes[] = $result['batch_code'];
                $paidDates[] = $paidDate;
            }

            $nota->status = 'paid';
            $nota->paidDate = $paidDates === [] ? null : max($paidDates);
            $nota->userBankCode = $groupPayments[array_key_first($groups)]['userBankCode'] ?? null;
            $nota->batchCode = $batchCodes[0] ?? null;
            $nota->paidBy = $paidBy;
            $nota->save();

            return $nota->fresh(['details', 'payments']);
        });
    }

    /**
     * Rincian nota terkelompok per perusahaan mobil (untuk tampil & cetak),
     * urut tanggal pembelian terlama dulu, di dalam satu PO urut tanggal
     * pemakaian (maintenance.date). Pemakaian mobil yang sama pada tanggal
     * berbeda tampil sebagai baris terpisah dengan nominal masing-masing.
     * Nomor PO + tanggal pembelian hanya ditandai tampil pada baris pertama
     * PO itu di dalam blok ('showPurchase'), baris lanjutan dikosongkan.
     *
     * Nominal dialokasikan dulu per bucket mobil seperti sebelumnya (total
     * per perusahaan tidak berubah), baru dipecah per tanggal pemakaian.
     */
    public function groupedDetail(SupplierPaymentNota $nota): array
    {
        $nota->loadMissing(['details.purchase.details', 'supplier']);

        $purchases = $nota->details
            ->map(fn (SupplierPaymentNotaDetail $detail) => $detail->purchase)
            ->filter()
            ->values();

        $breakdowns = $this->paymentService->resolveVehicleBreakdownForPurchases($purchases);
        $usageBreakdowns = $this->paymentService->resolveVehicleBreakdownForPurchases($purchases, true);

        $blocks = [];
        foreach (SupplierPaymentReportService::GROUPS as $key => $label) {
            $blocks[$key] = ['label' => $label, 'rows' => [], 'total' => 0, 'isExternalVendor' => false];
        }

        // Perusahaan fleet eksternal (vendor luar) dipisah per vendor.
        $externalOwners = DB::table('fleet_company')
            ->where('type', 'External')
            ->whereNull('deleted_at')
            ->pluck('name')
            ->map(fn ($name) => strtoupper(trim((string) $name)))
            ->flip();

        $details = $nota->details
            ->sortBy(fn (SupplierPaymentNotaDetail $detail) => ($detail->purchase?->date ?? '').' '.($detail->purchase?->time ?? '').' '.$detail->purchaseCode)
            ->values();

        foreach ($details as $detail) {
            $purchase = $detail->purchase;
            $amount = (int) $detail->amount;
            $dateLabel = $purchase?->date ? Carbon::parse($purchase->date)->format('d-m-Y') : '-';
            $buckets = $breakdowns[$detail->purchaseCode] ?? [];
            $usageBuckets = $usageBreakdowns[$detail->purchaseCode] ?? [];

            $allocations = $this->allocateToBuckets($buckets, $amount);

            if ($allocations === []) {
                $blocks['lainnya']['rows'][] = [
                    'purchaseCode' => $detail->purchaseCode,
                    'dateLabel' => $dateLabel,
                    'usageDate' => null,
                    'usageDateLabel' => '-',
                    'plate' => '-',
                    'amount' => $amount,
                    'showPurchase' => true,
                ];
                $blocks['lainnya']['total'] += $amount;
                continue;
            }

            // Baris per PO dikumpulkan per blok dulu supaya bisa diurutkan
            // per tanggal pemakaian sebelum masuk ke bloknya.
            $rowsByBlock = [];
            foreach ($allocations as $allocation) {
                $ownerName = trim((string) ($allocation['owner_name'] ?? ''));
                $key = SupplierPaymentReportService::groupKey($ownerName);
                if ($key === 'lainnya' && $ownerName !== '' && $ownerName !== '-'
                    && $externalOwners->has(strtoupper($ownerName))) {
                    $key = self::VENDOR_BLOCK_PREFIX.$ownerName;
                    if (! isset($blocks[$key])) {
                        $blocks[$key] = [
                            'label' => 'Vendor Luar — '.$ownerName,
                            'rows' => [],
                            'total' => 0,
                            'isExternalVendor' => true,
                        ];
                    }
                }
                foreach ($this->splitAllocationByUsageDate($allocation, $usageBuckets) as $row) {
                    $rowsByBlock[$key][] = [
                        'purchaseCode' => $detail->purchaseCode,
                        'dateLabel' => $dateLabel,
                        'usageDate' => $row['usage_date'],
                        'usageDateLabel' => $row['usage_date']
                            ? Carbon::parse($row['usage_date'])->format('d-m-Y')
                            : '-',
                        'plate' => $row['plate_number'] ?: '-',
                        'amount' => $row['amount'],
                        'showPurchase' => true,
                    ];
                    $blocks[$key]['total'] += $row['amount'];
                }
            }

            foreach ($rowsByBlock as $key => $rows) {
                usort($rows, function (array $a, array $b): int {
                    $byDate = strcmp((string) ($a['usageDate'] ?? '9999-12-31'), (string) ($b['usageDate'] ?? '9999-12-31'));

                    return $byDate !== 0 ? $byDate : strcmp($a['plate'], $b['plate']);
                });
                foreach ($rows as $row) {
                    $blocks[$key]['rows'][] = $row;
                }
            }
        }

        // Nomor PO + tanggal pembelian cukup tampil sekali per PO di dalam
        // blok; baris barang/pemakaian lanjutan di bawahnya dikosongkan.
        foreach ($blocks as $key => $block) {
            $seen = [];
            foreach ($block['rows'] as $index => $row) {
                if (isset($seen[$row['purchaseCode']])) {
                    $blocks[$key]['rows'][$index]['showPurchase'] = false;
                }
                $seen[$row['purchaseCode']] = true;
            }
        }

        $blocks = array_filter($blocks, fn ($block) => $block['rows'] !== []);

        // Urutan tampil: perusahaan internal, vendor luar (A-Z), lalu lainnya.
        $ordered = [];
        foreach (['wijaya', 'pribadi', 'phl'] as $key) {
            if (isset($blocks[$key])) {
                $ordered[$key] = $blocks[$key];
            }
        }
        $vendorKeys = array_values(array_filter(
            array_keys($blocks),
            fn ($key) => str_starts_with($key, self::VENDOR_BLOCK_PREFIX)
        ));
        sort($vendorKeys, SORT_NATURAL | SORT_FLAG_CASE);
        $externalTotal = 0;
        foreach ($vendorKeys as $key) {
            $ordered[$key] = $blocks[$key];
            $externalTotal += (int) $blocks[$key]['total'];
        }
        if (isset($blocks['lainnya'])) {
            $ordered['lainnya'] = $blocks['lainnya'];
        }

        return [
            'blocks' => $ordered,
            'grandTotal' => (int) $nota->totalAmount,
            'externalTotal' => $externalTotal,
            'externalVendorCount' => count($vendorKeys),
        ];
    }

    /**
     * Pecah nominal satu bucket mobil ke baris per tanggal pemakaian secara
     * proporsional terhadap nilai pemakaian tanggal itu (sisa pembulatan ke
     * baris terbesar), sehingga total bucket mobil tidak berubah.
     *
     * @param  array<string, mixed>  $allocation
     * @param  array<int, array<string, mixed>>  $usageBuckets
     * @return array<int, array{plate_number: string, usage_date: ?string, amount: int}>
     */
    private function splitAllocationByUsageDate(array $allocation, array $usageBuckets): array
    {
        $fleetCode = $allocation['fleet_code'] ?? null;
        $plate = (string) ($allocation['plate_number'] ?? '');

        $matches = array_values(array_filter($usageBuckets, function (array $bucket) use ($fleetCode, $plate): bool {
            if ($fleetCode !== null && $fleetCode !== '') {
                return ($bucket['fleet_code'] ?? null) === $fleetCode;
            }

            return empty($bucket['fleet_code'])
                && (string) ($bucket['plate_number'] ?? '') === $plate;
        }));

        $amount = (int) $allocation['amount'];
        if ($matches === []) {
            return [[
                'plate_number' => $plate,
                'usage_date' => null,
                'amount' => $amount,
            ]];
        }

        $weights = array_map(function (array $bucket): int {
            $remaining = (int) round((float) ($bucket['remaining_amount'] ?? 0));
            $billing = (int) round((float) ($bucket['billing_amount'] ?? 0));

            return max(0, $remaining > 0 ? $remaining : $billing);
        }, $matches);
        $totalWeight = array_sum($weights);

        if ($totalWeight <= 0) {
            return [[
                'plate_number' => $plate,
                'usage_date' => $matches[0]['usage_date'] ?? null,
                'amount' => $amount,
            ]];
        }

        $allocated = 0;
        $largestIndex = 0;
        $rows = [];
        foreach ($matches as $index => $bucket) {
            $share = (int) floor($amount * $weights[$index] / $totalWeight);
            $rows[] = [
                'plate_number' => (string) ($bucket['plate_number'] ?? $plate),
                'usage_date' => $bucket['usage_date'] ?? null,
                'amount' => $share,
            ];
            $allocated += $share;
            if ($weights[$index] > $weights[$largestIndex]) {
                $largestIndex = $index;
            }
        }
        $rows[$largestIndex]['amount'] += $amount - $allocated;

        return array_values(array_filter($rows, fn ($row) => $row['amount'] > 0));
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
                'fleet_code' => $bucket['fleet_code'] ?? null,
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
                'fleet_code' => $bucket['fleet_code'],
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
