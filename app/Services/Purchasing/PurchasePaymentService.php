<?php

namespace App\Services\Purchasing;

use App\Helpers\GenerateCode;
use App\Models\Bank\UserBank;
use App\Models\LiveMutation;
use App\Models\Mutation;
use App\Models\Purchasing\Purchase;
use App\Models\Purchasing\PurchasePaymentHistory;
use App\Models\Purchasing\SupplierPaymentBatch;
use App\Traits\LogActivity;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PurchasePaymentService
{
    use LogActivity;

    /** Kode tipe mutasi "Purchase" pada tabel transaction_type. */
    public const TRANSACTION_TYPE = 'FTT250306114138';

    protected Purchase $service;

    protected LiveMutation $liveMutation;

    protected Mutation $mutation;

    protected PurchasePaymentHistory $history;

    protected SupplierPaymentBatch $batch;

    public function __construct(
        Purchase $purchase,
        LiveMutation $liveMutation,
        Mutation $mutation,
        PurchasePaymentHistory $history,
        SupplierPaymentBatch $batch
    ) {
        $this->service = $purchase;
        $this->liveMutation = $liveMutation;
        $this->mutation = $mutation;
        $this->history = $history;
        $this->batch = $batch;
    }

    /* ------------------------------------------------------------------ */
    /* Query */
    /* ------------------------------------------------------------------ */

    public function getById(string $id)
    {
        return $this->service->newQuery()->where('id', $id)->with([
            'details',
            'details.item',
            'supplier',
            'purchaseStatus',
            'paymentHistories',
        ])->first();
    }

    public function getByCode(string $code)
    {
        return $this->service->newQuery()->where('code', $code)->first();
    }

    /**
     * Ekspresi SQL tanggal jatuh tempo efektif.
     *
     * Kolom `dueDate` kadang berisi tahun tidak wajar (mis. 0026, 0206, 2926)
     * akibat salah input, sehingga bila diurutkan apa adanya baris sampah akan
     * berada di paling atas. Karena itu dipakai tanggal jatuh tempo efektif:
     * pakai `dueDate` bila tahunnya wajar (2020-2030); jika tidak, pakai tanggal
     * PO; jika itu pun tidak wajar, pakai tanggal hari ini. Konsisten dengan
     * laporan Supplier (SupplierPurchaseReport).
     */
    public static function effectiveDueDateSql(): string
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            return 'COALESCE('
                ."CASE WHEN CAST(strftime('%Y', purchase.dueDate) AS INTEGER) BETWEEN 2020 AND 2030 THEN date(purchase.dueDate) END,"
                ."CASE WHEN CAST(strftime('%Y', purchase.date) AS INTEGER) BETWEEN 1000 AND 9999 THEN date(purchase.date) END,"
                .'CURRENT_DATE)';
        }

        return 'COALESCE('
            .'CASE WHEN YEAR(purchase.dueDate) BETWEEN 2020 AND 2030 THEN DATE(purchase.dueDate) END,'
            .'CASE WHEN YEAR(purchase.date) BETWEEN 1000 AND 9999 THEN DATE(purchase.date) END,'
            .'CURRENT_DATE)';
    }

    public function datatableUnpaid()
    {
        return $this->service->newQuery()->with([
            'supplier',
            'warehouse',
            'purchaseStatus',
            'details',
            'transferUserBank.bank',
            'fleet',
            'maintenances.fleet',
        ])->where('paymentStatus', '!=', 'Paid')
            ->orderBy('purchase.date', 'asc')
            ->orderBy('purchase.time', 'asc')
            ->orderByRaw(self::effectiveDueDateSql().' asc');
    }

    public function filteredUnpaid(array $filters)
    {
        $query = $this->datatableUnpaid();

        if (! empty($filters['code'])) {
            $query->where('purchase.code', 'like', '%'.$filters['code'].'%');
        }

        if (! empty($filters['supplierCode'])) {
            $query->where('purchase.supplierCode', $filters['supplierCode']);
        }

        if (in_array($filters['paymentStatus'] ?? '', ['Unpaid', 'Partial'], true)) {
            $query->where('purchase.paymentStatus', $filters['paymentStatus']);
        }

        if (! empty($filters['startDate'])) {
            $query->whereDate('purchase.date', '>=', $filters['startDate']);
        }

        if (! empty($filters['endDate'])) {
            $query->whereDate('purchase.date', '<=', $filters['endDate']);
        }

        return $query;
    }

    public function datatablePaid()
    {
        return $this->service->newQuery()->with([
            'supplier',
            'warehouse',
            'purchaseStatus',
            'details',
            'paymentBatch',
            'fleet',
            'maintenances.fleet',
        ])->where('paymentStatus', 'Paid')
            ->orderBy('paymentDate', 'desc')
            ->orderBy('date', 'desc')
            ->orderBy('time', 'desc');
    }

    public function filteredPaid(array $filters)
    {
        $query = $this->datatablePaid();

        if (! empty($filters['code'])) {
            $query->where('purchase.code', 'like', '%'.$filters['code'].'%');
        }

        if (! empty($filters['supplierCode'])) {
            $query->where('purchase.supplierCode', $filters['supplierCode']);
        }

        if (! empty($filters['startDate'])) {
            $query->whereDate('purchase.date', '>=', $filters['startDate']);
        }

        if (! empty($filters['endDate'])) {
            $query->whereDate('purchase.date', '<=', $filters['endDate']);
        }

        return $query;
    }

    /**
     * Nilai tagihan satu pembelian (basis hutang).
     *
     * Kolom `nominal` hanya terisi sebagian (data lama sering NULL), sehingga
     * bila kosong nilainya dihitung dari detail (price * qty) — konsisten
     * dengan cara PurchaseService menyimpan `nominal`.
     */
    public function billingOf(Purchase $purchase): int
    {
        $nominal = (int) round((float) ($purchase->nominal ?? 0));

        if ($nominal > 0) {
            return $nominal;
        }

        $total = 0.0;

        foreach ($purchase->details as $detail) {
            $quantity = (float) ($detail->qty ?: $detail->receivedQty);
            $total += (float) $detail->price * $quantity;
        }

        return (int) round($total);
    }

    /**
     * Rekap hutang belum lunas per supplier — dasar halaman utama
     * "Hutang Belum Lunas" yang menampilkan nama supplier + total utang.
     *
     * Nilai tagihan mengikuti statsUnpaid(): nominal bila terisi, jika tidak
     * jumlah dari detail (price * qty/receivedQty) lewat joinSub agregat.
     */
    public function unpaidBySupplier()
    {
        return $this->filteredUnpaidBySupplier([]);
    }

    public function filteredUnpaidBySupplier(array $filters)
    {
        $detailSums = DB::table('purchase_detail')
            ->whereNull('deleted_at')
            ->groupBy('purchaseCode')
            ->selectRaw('purchaseCode, SUM(price * COALESCE(qty, receivedQty)) as detail_sum');

        $query = $this->service->newQuery()
            ->join('supplier', 'supplier.code', '=', 'purchase.supplierCode')
            ->leftJoinSub($detailSums, 'ds', 'ds.purchaseCode', '=', 'purchase.code')
            ->where('purchase.paymentStatus', '!=', 'Paid')
            ->whereNull('supplier.deleted_at');

        if (! empty($filters['supplierCode'])) {
            $query->where('purchase.supplierCode', $filters['supplierCode']);
        }

        if (in_array($filters['paymentStatus'] ?? '', ['Unpaid', 'Partial'], true)) {
            $query->where('purchase.paymentStatus', $filters['paymentStatus']);
        }

        if (! empty($filters['startDate'])) {
            $query->whereDate('purchase.date', '>=', $filters['startDate']);
        }

        if (! empty($filters['endDate'])) {
            $query->whereDate('purchase.date', '<=', $filters['endDate']);
        }

        return $query
            ->groupBy('purchase.supplierCode', 'supplier.name')
            ->selectRaw('purchase.supplierCode as supplierCode')
            ->selectRaw('supplier.name as supplierName')
            ->selectRaw('MIN(purchase.date) as oldestPurchaseDate')
            ->selectRaw('COUNT(*) as poCount')
            ->selectRaw("SUM(CASE WHEN purchase.paymentStatus = 'Unpaid' THEN 1 ELSE 0 END) as unpaidCount")
            ->selectRaw("SUM(CASE WHEN purchase.paymentStatus = 'Partial' THEN 1 ELSE 0 END) as partialCount")
            ->selectRaw('SUM(COALESCE(NULLIF(purchase.nominal, 0), ds.detail_sum, 0)) as totalBilling')
            ->selectRaw('SUM(COALESCE(purchase.paidAmount, 0)) as totalPaid')
            ->selectRaw(
                'SUM(COALESCE(NULLIF(purchase.nominal, 0), ds.detail_sum, 0))'
                .' - SUM(COALESCE(purchase.paidAmount, 0)) as totalRemaining'
            );
    }

    /**
     * Detail rekap satu supplier untuk halaman daftar PO milik supplier.
     */
    public function supplierSummary(string $supplierCode): ?array
    {
        return $this->unpaidBySupplier()
            ->where('purchase.supplierCode', $supplierCode)
            ->first()
            ?->toArray();
    }

    public function statsUnpaid(?string $supplierCode = null, array $filters = []): array
    {
        // Nilai tagihan = nominal bila terisi, jika tidak dihitung dari detail.
        // Dihitung sebagai satu agregat SQL (derived table) agar tidak memuat
        // ribuan model maupun subquery berkorelasi per baris.
        $detailSums = DB::table('purchase_detail')
            ->whereNull('deleted_at')
            ->groupBy('purchaseCode')
            ->selectRaw('purchaseCode, SUM(price * COALESCE(qty, receivedQty)) as detail_sum');

        $row = $this->service->newQuery()
            ->leftJoinSub($detailSums, 'ds', 'ds.purchaseCode', '=', 'purchase.code')
            ->where('purchase.paymentStatus', '!=', 'Paid')
            ->when($supplierCode, fn ($query) => $query->where('purchase.supplierCode', $supplierCode))
            ->when(! empty($filters['code']), fn ($query) => $query->where('purchase.code', 'like', '%'.$filters['code'].'%'))
            ->when(in_array($filters['paymentStatus'] ?? '', ['Unpaid', 'Partial'], true), fn ($query) => $query->where('purchase.paymentStatus', $filters['paymentStatus']))
            ->when(! empty($filters['startDate']), fn ($query) => $query->whereDate('purchase.date', '>=', $filters['startDate']))
            ->when(! empty($filters['endDate']), fn ($query) => $query->whereDate('purchase.date', '<=', $filters['endDate']))
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw("SUM(CASE WHEN purchase.paymentStatus = 'Unpaid' THEN 1 ELSE 0 END) as unpaid_count")
            ->selectRaw("SUM(CASE WHEN purchase.paymentStatus = 'Partial' THEN 1 ELSE 0 END) as partial_count")
            ->selectRaw('SUM(COALESCE(NULLIF(purchase.nominal, 0), ds.detail_sum, 0)) as total_billing')
            ->selectRaw('SUM(COALESCE(purchase.paidAmount, 0)) as total_paid')
            ->first();

        $totalBilling = (float) ($row->total_billing ?? 0);
        $totalPaid = (float) ($row->total_paid ?? 0);

        return [
            'totalCount' => (int) ($row->total_count ?? 0),
            'unpaidCount' => (int) ($row->unpaid_count ?? 0),
            'partialCount' => (int) ($row->partial_count ?? 0),
            'totalBilling' => $totalBilling,
            'totalPaid' => $totalPaid,
            'totalRemaining' => max(0, $totalBilling - $totalPaid),
        ];
    }

    public function statsPaid(): array
    {
        $rows = $this->service->newQuery()
            ->where('paymentStatus', 'Paid')
            ->get();

        return [
            'totalCount' => $rows->count(),
            'totalPaid' => $rows->sum(fn ($row) => (float) $row->paidAmount),
        ];
    }

    /**
     * Detail pembelian + riwayat pembayaran (untuk modal detail / ajax).
     */
    public function findPaymentDetail(string $purchaseCode): array
    {
        $purchase = $this->service->newQuery()
            ->with(['supplier', 'details', 'fleet', 'maintenances.fleet'])
            ->where('code', $purchaseCode)
            ->first();

        if (! $purchase) {
            return [];
        }

        $histories = $this->history->newQuery()
            ->with(['userBank.bank'])
            ->where('purchaseCode', $purchaseCode)
            ->orderBy('paymentDate')
            ->orderBy('created_at')
            ->get();

        $billing = (float) $this->billingOf($purchase);
        $paid = (float) $purchase->paidAmount;
        $subtotal = (float) ($purchase->subtotal ?: $purchase->details->sum(fn ($d) => (float) $d->price * (float) ($d->qty ?: $d->receivedQty)));
        $ppnRate = (float) ($purchase->ppn_rate ?? 0);
        $ppnAmount = (float) ($purchase->ppn_amount ?? max(0, $billing - $subtotal));
        $vehicleBreakdown = $this->resolveVehicleBreakdown($purchase);

        return [
            'code' => $purchase->code,
            'supplier' => $purchase->supplier->name ?? '-',
            'date' => $purchase->date,
            'due_date' => $purchase->dueDate,
            'subtotal' => $subtotal,
            'ppn_rate' => $ppnRate,
            'ppn_amount' => $ppnAmount,
            'billing' => $billing,
            'paid' => $paid,
            'remaining' => max(0, $billing - $paid),
            'payment_status' => $purchase->paymentStatus,
            'fleet_plate' => $purchase->plate_number_display ?? '-',
            'vehicle_breakdown' => $vehicleBreakdown,
            'histories' => $histories->map(fn ($h) => [
                'batch_code' => $h->batch_code,
                'amount' => (float) $h->amount,
                'payment_date' => $h->paymentDate,
                'bank' => $h->userBank?->bank?->name,
                'description' => $h->description,
            ])->values()->all(),
        ];
    }

    /**
     * Hitung rincian pemakaian & pembayaran per mobil untuk satu PO/invoice.
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolveVehicleBreakdown(Purchase $purchase): array
    {
        $map = $this->resolveVehicleBreakdownForPurchases(collect([$purchase]));

        return $map[$purchase->code] ?? [];
    }

    /**
     * Hitung rincian pemakaian & pembayaran per mobil untuk sekumpulan PO/invoice
     * secara bulk (bebas N+1) untuk DataTables & Export.
     *
     * Bila $byUsageDate true, bucket dipisah juga per tanggal pemakaian
     * (maintenance.date lewat maintenance_fifo), sehingga pemakaian mobil yang
     * sama pada tanggal berbeda tampil sebagai baris terpisah. Baris hasil
     * membawa 'usage_date' (Y-m-d, null bila belum terpakai/stok).
     *
     * @param  Collection<int, Purchase>  $purchases
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function resolveVehicleBreakdownForPurchases(Collection $purchases, bool $byUsageDate = false): array
    {
        $purchaseCodes = $purchases->pluck('code')->filter()->unique()->values()->all();
        if ($purchaseCodes === []) {
            return [];
        }

        // 1. Ambil semua purchase_detail + nama item secara bulk
        $details = DB::table('purchase_detail as pd')
            ->leftJoin('item as it', 'it.code', '=', 'pd.itemCode')
            ->whereIn('pd.purchaseCode', $purchaseCodes)
            ->whereNull('pd.deleted_at')
            ->select([
                'pd.code',
                'pd.purchaseCode',
                'pd.itemCode',
                'pd.qty',
                'pd.receivedQty',
                'pd.price',
                'it.name as item_name',
            ])
            ->get();

        $detailsByPurchase = $details->groupBy('purchaseCode');
        $detailCodes = $details->pluck('code')->filter()->unique()->values()->all();

        // 2. Ambil semua alokasi maintenance_fifo -> maintenance_detail -> maintenance -> fleet -> fleet_company
        $fifosByDetail = collect();
        if ($detailCodes !== []) {
            $fifosByDetail = DB::table('maintenance_fifo as mf')
                ->join('maintenance_detail as md', function ($join) {
                    $join->on('md.code', '=', 'mf.maintenanceDetailCode')
                        ->whereNull('md.deleted_at');
                })
                ->join('maintenance as m', function ($join) {
                    $join->on('m.code', '=', 'md.maintenanceCode')
                        ->whereNull('m.deleted_at');
                })
                ->leftJoin('fleet as f', 'f.code', '=', 'm.fleetCode')
                ->leftJoin('fleet_company as fc', 'fc.code', '=', 'f.fleetCompanyCode')
                ->whereIn('mf.purchaseDetailCode', $detailCodes)
                ->select([
                    'mf.purchaseDetailCode',
                    'mf.qty as used_qty',
                    'm.fleetCode as fleet_code',
                    'm.date as usage_date',
                    'f.plateNumber as plate_number',
                    'fc.name as owner_name',
                ])
                ->get()
                ->groupBy('purchaseDetailCode');
        }

        // 3. Ambil info fleet header untuk PO yang memiliki fleetCode langsung
        $headerFleetCodes = $purchases->pluck('fleetCode')->filter()->unique()->values()->all();
        $headerFleets = collect();
        if ($headerFleetCodes !== []) {
            $headerFleets = DB::table('fleet as f')
                ->leftJoin('fleet_company as fc', 'fc.code', '=', 'f.fleetCompanyCode')
                ->whereIn('f.code', $headerFleetCodes)
                ->select([
                    'f.code as fleet_code',
                    'f.plateNumber as plate_number',
                    'fc.name as owner_name',
                ])
                ->get()
                ->keyBy('fleet_code');
        }

        $result = [];

        foreach ($purchases as $purchase) {
            $totalBilling = $this->billingOf($purchase);
            $totalPaid = min($totalBilling, (int) round((float) ($purchase->paidAmount ?? 0)));
            $purchaseDetails = $detailsByPurchase->get($purchase->code, collect());

            $buckets = [];

            $addToBucket = function (
                string $key,
                ?string $fleetCode,
                string $plateNumber,
                string $ownerName,
                bool $isStock,
                string $itemCode,
                string $itemName,
                float $qty,
                float $price,
                ?string $usageDate = null
            ) use (&$buckets): void {
                if (! isset($buckets[$key])) {
                    $buckets[$key] = [
                        'fleet_code' => $fleetCode,
                        'plate_number' => $plateNumber,
                        'owner_name' => $ownerName,
                        'is_stock' => $isStock,
                        'usage_date' => $usageDate,
                        'dpp_raw' => 0.0,
                        'items_map' => [],
                    ];
                }

                $lineSubtotal = $qty * $price;
                $buckets[$key]['dpp_raw'] += $lineSubtotal;

                $itemKey = $itemCode.'|'.$price;
                if (! isset($buckets[$key]['items_map'][$itemKey])) {
                    $buckets[$key]['items_map'][$itemKey] = [
                        'item_code' => $itemCode,
                        'item_name' => $itemName,
                        'qty' => 0.0,
                        'price' => (int) round($price),
                        'subtotal' => 0.0,
                    ];
                }

                $buckets[$key]['items_map'][$itemKey]['qty'] += $qty;
                $buckets[$key]['items_map'][$itemKey]['subtotal'] += $lineSubtotal;
            };

            foreach ($purchaseDetails as $detail) {
                $detailQty = (float) ($detail->qty ?: $detail->receivedQty ?: 0);
                $detailPrice = (float) ($detail->price ?? 0);
                $itemCode = (string) ($detail->itemCode ?? '');
                $itemName = (string) ($detail->item_name ?: $itemCode ?: '-');

                $fifos = $fifosByDetail->get($detail->code, collect());
                $usedSum = 0.0;

                foreach ($fifos as $fifo) {
                    $usedQty = (float) ($fifo->used_qty ?? 0);
                    if ($usedQty <= 0) {
                        continue;
                    }
                    $usedSum += $usedQty;
                    $fCode = $fifo->fleet_code ?: null;
                    $usageDate = $byUsageDate ? ($fifo->usage_date ?: null) : null;
                    $key = ($fCode ?: '__STOCK__').($byUsageDate ? '|'.($usageDate ?? '-') : '');
                    $plate = $fifo->plate_number ?: ($fCode ?: 'Stok Gudang');
                    $owner = $fifo->owner_name ?: '-';
                    $isStock = $fCode === null;

                    $addToBucket($key, $fCode, $plate, $owner, $isStock, $itemCode, $itemName, $usedQty, $detailPrice, $usageDate);
                }

                $unassignedQty = max(0.0, $detailQty - $usedSum);
                if ($unassignedQty > 0.0001) {
                    if (! empty($purchase->fleetCode)) {
                        $hf = $headerFleets->get($purchase->fleetCode);
                        $plate = $hf?->plate_number ?: ($purchase->fleet?->plateNumber ?: $purchase->fleetCode);
                        $owner = $hf?->owner_name ?: '-';
                        $addToBucket(
                            $purchase->fleetCode.($byUsageDate ? '|-' : ''),
                            $purchase->fleetCode,
                            $plate,
                            $owner,
                            false,
                            $itemCode,
                            $itemName,
                            $unassignedQty,
                            $detailPrice
                        );
                    } else {
                        $addToBucket(
                            '__STOCK__'.($byUsageDate ? '|-' : ''),
                            null,
                            'Stok Gudang',
                            '-',
                            true,
                            $itemCode,
                            $itemName,
                            $unassignedQty,
                            $detailPrice
                        );
                    }
                }
            }

            // Fallback bila PO tidak memiliki baris detail tetapi memiliki nominal
            if ($buckets === [] && $totalBilling > 0) {
                if (! empty($purchase->fleetCode)) {
                    $hf = $headerFleets->get($purchase->fleetCode);
                    $buckets[$purchase->fleetCode] = [
                        'fleet_code' => $purchase->fleetCode,
                        'plate_number' => $hf?->plate_number ?: ($purchase->fleet?->plateNumber ?: $purchase->fleetCode),
                        'owner_name' => $hf?->owner_name ?: '-',
                        'is_stock' => false,
                        'usage_date' => null,
                        'dpp_raw' => (float) $totalBilling,
                        'items_map' => [],
                    ];
                } else {
                    $buckets['__STOCK__'] = [
                        'fleet_code' => null,
                        'plate_number' => 'Stok Gudang',
                        'owner_name' => '-',
                        'is_stock' => true,
                        'usage_date' => null,
                        'dpp_raw' => (float) $totalBilling,
                        'items_map' => [],
                    ];
                }
            }

            // Urutkan: mobil dulu (A-Z plate_number), lalu Stok Gudang di paling akhir.
            // Mode per tanggal pemakaian: tanggal pemakaian terlama dulu, lalu plat.
            $ordered = array_values($buckets);
            usort($ordered, function (array $a, array $b) use ($byUsageDate): int {
                if ($a['is_stock'] !== $b['is_stock']) {
                    return $a['is_stock'] ? 1 : -1;
                }

                if ($byUsageDate) {
                    $byDate = strcmp((string) ($a['usage_date'] ?? '9999-12-31'), (string) ($b['usage_date'] ?? '9999-12-31'));
                    if ($byDate !== 0) {
                        return $byDate;
                    }
                }

                return strcmp($a['plate_number'], $b['plate_number']);
            });

            $count = count($ordered);
            if ($count === 0) {
                $result[$purchase->code] = [];

                continue;
            }

            $sumDppRaw = array_sum(array_column($ordered, 'dpp_raw'));
            $targetDppTotal = $sumDppRaw > 0 ? min($totalBilling, (int) round($sumDppRaw)) : $totalBilling;
            $targetPpnTotal = max(0, $totalBilling - $targetDppTotal);

            $allocatedDpp = 0;
            $allocatedPpn = 0;
            $allocatedPaid = 0;
            $rows = [];

            foreach ($ordered as $idx => $bucket) {
                $isLast = ($idx === $count - 1);
                $weight = $sumDppRaw > 0 ? ($bucket['dpp_raw'] / $sumDppRaw) : (1 / $count);

                $dppAmount = $isLast
                    ? max(0, $targetDppTotal - $allocatedDpp)
                    : (int) round($targetDppTotal * $weight);
                $allocatedDpp += $dppAmount;

                $ppnAmount = $isLast
                    ? max(0, $targetPpnTotal - $allocatedPpn)
                    : (int) round($targetPpnTotal * $weight);
                $allocatedPpn += $ppnAmount;

                $billingAmount = $dppAmount + $ppnAmount;

                $paidWeight = $totalBilling > 0 ? ($billingAmount / $totalBilling) : (1 / $count);
                $paidAmount = $isLast
                    ? max(0, $totalPaid - $allocatedPaid)
                    : min($billingAmount, (int) round($totalPaid * $paidWeight));
                $allocatedPaid += $paidAmount;

                $remainingAmount = max(0, $billingAmount - $paidAmount);

                $itemsList = array_values(array_map(function (array $it): array {
                    $it['qty'] = round((float) $it['qty'], 2);
                    $it['subtotal'] = (int) round((float) $it['subtotal']);

                    return $it;
                }, $bucket['items_map']));

                $rows[] = [
                    'fleet_code' => $bucket['fleet_code'],
                    'plate_number' => $bucket['plate_number'],
                    'owner_name' => $bucket['owner_name'],
                    'is_stock' => $bucket['is_stock'],
                    'usage_date' => $bucket['usage_date'] ?? null,
                    'dpp_amount' => $dppAmount,
                    'ppn_amount' => $ppnAmount,
                    'billing_amount' => $billingAmount,
                    'paid_amount' => $paidAmount,
                    'remaining_amount' => $remainingAmount,
                    'items' => $itemsList,
                ];
            }

            $result[$purchase->code] = $rows;
        }

        return $result;
    }

    /**
     * Format teks ringkas kolom Mobil untuk Export Excel & PDF.
     *
     * @param  array<int, array<string, mixed>>  $breakdown
     */
    public function formatVehicleBreakdownText(array $breakdown, string $mode = 'unpaid', ?string $fallbackPlate = null): string
    {
        if ($breakdown === []) {
            return $fallbackPlate ?: '-';
        }

        if (count($breakdown) === 1 && ! ($breakdown[0]['is_stock'] ?? false)) {
            return (string) ($breakdown[0]['plate_number'] ?: ($fallbackPlate ?: '-'));
        }

        if (count($breakdown) === 1 && ($breakdown[0]['is_stock'] ?? false)) {
            return $fallbackPlate && $fallbackPlate !== '-' ? $fallbackPlate : 'Stok Gudang';
        }

        return collect($breakdown)->map(function (array $row) use ($mode): string {
            $amount = $mode === 'paid'
                ? (int) ($row['paid_amount'] ?? $row['billing_amount'] ?? 0)
                : (int) ($row['remaining_amount'] ?? $row['billing_amount'] ?? 0);

            return $row['plate_number'].' (Rp '.number_format($amount, 0, ',', '.').')';
        })->implode(', ');
    }

    /* ------------------------------------------------------------------ */
    /* Pembayaran tunggal (halaman edit lama) */
    /* ------------------------------------------------------------------ */

    public function update($request, string $id, string $title): void
    {
        $this->logActivity($title, $this->getById($id), 'Before Update');

        $purchase = $this->service->newQuery()->with('details')->where('id', $id)->lockForUpdate()->first();

        if (! $purchase) {
            throw new \DomainException('Data pembelian tidak ditemukan.', 422);
        }

        $this->assertNotLockedByNota([$purchase->code], $request->supplierPaymentNotaCode ?? null);

        $paymentAmount = (float) str_replace(['Rp', '.', ',', ' '], '', (string) $request->nominal);
        $billing = (float) $this->billingOf($purchase);
        $paid = (float) $purchase->paidAmount;
        $remaining = max(0, $billing - $paid);

        if ($paymentAmount <= 0) {
            throw new \DomainException('Nominal pembayaran harus lebih besar dari 0.', 422);
        }

        if ($paymentAmount > $remaining) {
            throw new \DomainException('Nominal pembayaran melebihi sisa hutang (Rp '.number_format($remaining, 0, ',', '.').').', 422);
        }

        $userBank = UserBank::query()->where('code', $request->userBankCode)->first();

        if (! $userBank) {
            throw new \DomainException('Sumber dana wajib dipilih dan valid.', 422);
        }

        $batchCode = GenerateCode::generateUniqueCode('FSP', 'supplier_payment_batch');

        $newPaid = $paid + $paymentAmount;
        $newRemaining = max(0, $billing - $newPaid);
        $paymentStatus = $newRemaining <= 0 ? 'Paid' : 'Partial';

        $this->history->create([
            'purchaseCode' => $purchase->code,
            'batch_code' => $batchCode,
            'amount' => $paymentAmount,
            'paymentDate' => $request->paymentDate,
            'userBankCode' => $userBank->code,
            'description' => $request->description,
        ]);

        $purchase->paidAmount = $newPaid;
        $purchase->paymentStatus = $paymentStatus;
        $purchase->paymentDate = $request->paymentDate;
        $purchase->paymentCode = $batchCode;
        $purchase->userBankCode = $userBank->code;

        if ($paymentStatus === 'Paid') {
            $purchase->status = 3;
        }

        $purchase->save();

        $this->mutation->create([
            'code' => GenerateCode::generateUniqueCode('FMT', 'mutation'),
            'userBankCode' => $userBank->code,
            'nominal' => $paymentAmount,
            'type' => 'Out',
            'date' => $request->paymentDate,
            'description' => 'Pembayaran Pembelian '.$purchase->code.' sebesar '.number_format($paymentAmount, 0, '.', ','),
            'transactionCode' => $batchCode,
            'transactionTypeCode' => self::TRANSACTION_TYPE,
        ]);

        $this->applyBankMovement($userBank->code, $paymentAmount, 'out');

        $this->batch->create([
            'code' => $batchCode,
            'request_key' => null,
            'payload_hash' => null,
            'status' => 'active',
            'payment_date' => $request->paymentDate,
            'user_bank_code' => $userBank->code,
            'amount' => $paymentAmount,
            'purchase_count' => 1,
            'fully_paid_count' => $paymentStatus === 'Paid' ? 1 : 0,
            'partial_count' => $paymentStatus === 'Paid' ? 0 : 1,
            'description' => $request->description,
        ]);

        $this->logActivity($title, $this->getById($id), 'After Update');
    }

    /* ------------------------------------------------------------------ */
    /* Pembayaran banyak pembelian sekaligus (batch) */
    /* ------------------------------------------------------------------ */

    /**
     * Simpan satu transaksi pembayaran untuk banyak pembelian.
     *
     * Alur: validasi → cek idempotency (request_key) → lock baris pembelian
     * & saldo bank → alokasi per pembelian (history + mutasi) → update saldo
     * → simpan batch. Semua dijalankan dalam satu DB transaction oleh caller.
     */
    /**
     * PO yang masuk nota pembayaran supplier aktif tidak boleh dibayar
     * di luar notanya.
     */
    private function assertNotLockedByNota(array $purchaseCodes, ?string $notaCode): void
    {
        $locks = SupplierPaymentNotaService::activeLocks($purchaseCodes);

        foreach ($locks as $purchaseCode => $lockingNota) {
            if ($notaCode !== null && $lockingNota === $notaCode) {
                continue;
            }

            throw new \DomainException('PO '.$purchaseCode.' sedang masuk nota '.$lockingNota.' yang menunggu pembayaran. Bayar melalui nota tersebut atau batalkan notanya terlebih dahulu.', 409);
        }
    }

    public function storeBatch($request, string $title): array
    {
        $requestKey = trim((string) $request->requestKey);

        $payments = collect($request->payments ?? [])->map(function ($payment) {
            if (! is_array($payment)) {
                throw new \DomainException('Data alokasi pembayaran tidak valid.', 422);
            }

            return [
                'purchase_code' => trim((string) ($payment['purchase_code'] ?? '')),
                'amount' => (int) ($payment['amount'] ?? 0),
                'expected_remaining' => (int) ($payment['expected_remaining'] ?? 0),
            ];
        });

        if ($payments->isEmpty() || $payments->contains(fn ($payment) => $payment['purchase_code'] === '')) {
            throw new \DomainException('Pilih minimal satu pembelian yang valid untuk dibayar.', 422);
        }

        if ($payments->pluck('purchase_code')->unique()->count() !== $payments->count()) {
            throw new \DomainException('Data pembelian tidak boleh duplikat.', 422);
        }

        if ($payments->contains(fn ($payment) => $payment['amount'] < 1 || $payment['expected_remaining'] < 1)) {
            throw new \DomainException('Nominal pembayaran dan sisa tagihan harus berupa rupiah positif.', 422);
        }

        $payments = $payments->sortBy('purchase_code', SORT_STRING)->values();
        $purchaseCodes = $payments->pluck('purchase_code')->all();
        $totalPaymentAmount = (int) $payments->sum('amount');

        $payloadHash = $this->paymentPayloadHash($request, $payments);

        $existingBatch = $this->batch->newQuery()->where('request_key', $requestKey)->first();

        if ($existingBatch) {
            return $this->resolveExistingBatch($existingBatch, $payloadHash);
        }

        $userBank = UserBank::query()->where('code', $request->userBankCode)->first();

        if (! $userBank) {
            throw new \DomainException('Sumber dana tidak ditemukan atau tidak valid.', 422);
        }

        $existingBatch = $this->batch->newQuery()->where('request_key', $requestKey)->lockForUpdate()->first();

        if ($existingBatch) {
            return $this->resolveExistingBatch($existingBatch, $payloadHash);
        }

        $purchases = $this->service->newQuery()
            ->with('details')
            ->whereIn('code', $purchaseCodes)
            ->orderBy('code')
            ->lockForUpdate()
            ->get()
            ->keyBy('code');

        $foundCodes = $purchases->keys()->sort()->values();
        $requestedCodes = collect($purchaseCodes)->sort()->values();

        if ($foundCodes->count() !== $requestedCodes->count() || $foundCodes->all() !== $requestedCodes->all()) {
            throw new \DomainException('Satu atau beberapa data pembelian tidak ditemukan.', 422);
        }

        $this->assertNotLockedByNota($purchaseCodes, $request->supplierPaymentNotaCode ?? null);

        $batchCode = GenerateCode::generateUniqueCode('FSP', 'supplier_payment_batch');
        $fullyPaidCount = 0;
        $partialCount = 0;
        $allocatedTotal = 0;

        foreach ($payments as $payment) {
            /** @var Purchase $purchase */
            $purchase = $purchases->get($payment['purchase_code']);

            $billingAmount = $this->billingOf($purchase);
            $paidAmount = (int) round((float) $purchase->paidAmount);
            $currentRemaining = max(0, $billingAmount - $paidAmount);

            if ($billingAmount < 1) {
                throw new \DomainException('Pembelian '.$purchase->code.' tidak memiliki nilai tagihan.', 422);
            }

            if ($currentRemaining < 1 || $purchase->paymentStatus === 'Paid') {
                throw new \DomainException('Pembelian '.$purchase->code.' sudah lunas.', 409);
            }

            if ($payment['expected_remaining'] !== $currentRemaining) {
                throw new \DomainException('Sisa tagihan salah satu pembelian telah berubah. Muat ulang data sebelum membayar.', 409);
            }

            if ($payment['amount'] > $currentRemaining) {
                throw new \DomainException('Nominal pembayaran melebihi sisa tagihan pembelian '.$purchase->code.'.', 422);
            }

            $newPaidAmount = $paidAmount + $payment['amount'];
            $newRemainingAmount = max(0, $billingAmount - $newPaidAmount);
            $paymentStatus = $newRemainingAmount === 0 ? 'Paid' : 'Partial';

            $purchase->paidAmount = $newPaidAmount;
            $purchase->paymentStatus = $paymentStatus;
            $purchase->paymentDate = $request->date;
            $purchase->paymentCode = $batchCode;
            $purchase->userBankCode = $userBank->code;

            if ($paymentStatus === 'Paid') {
                $purchase->status = 3;
            }

            $purchase->save();

            $this->history->create([
                'purchaseCode' => $purchase->code,
                'batch_code' => $batchCode,
                'amount' => $payment['amount'],
                'paymentDate' => $request->date,
                'userBankCode' => $userBank->code,
                'description' => $request->description,
            ]);

            $this->mutation->create([
                'code' => GenerateCode::generateUniqueCode('FMT', 'mutation'),
                'userBankCode' => $userBank->code,
                'nominal' => $payment['amount'],
                'type' => 'Out',
                'date' => $request->date,
                'description' => 'Pembayaran Pembelian '.$purchase->code.' (Batch '.$batchCode.') sebesar '.number_format($payment['amount'], 0, '.', ','),
                'transactionCode' => $batchCode,
                'transactionTypeCode' => self::TRANSACTION_TYPE,
            ]);

            $this->logActivity($title, $purchase, 'Update');

            if ($paymentStatus === 'Paid') {
                $fullyPaidCount++;
            } else {
                $partialCount++;
            }

            $allocatedTotal += $payment['amount'];
        }

        if ($allocatedTotal !== $totalPaymentAmount) {
            throw new \LogicException('Supplier payment allocation total is inconsistent.');
        }

        $this->applyBankMovement($userBank->code, $totalPaymentAmount, 'out');

        $batch = $this->batch->create([
            'code' => $batchCode,
            'request_key' => $requestKey,
            'payload_hash' => $payloadHash,
            'status' => 'active',
            'payment_date' => $request->date,
            'user_bank_code' => $userBank->code,
            'amount' => $totalPaymentAmount,
            'purchase_count' => count($purchaseCodes),
            'fully_paid_count' => $fullyPaidCount,
            'partial_count' => $partialCount,
            'description' => $request->description,
        ]);

        return $this->buildBatchResult($batch, false);
    }

    public function findBatchResultByRequest($request): ?array
    {
        $payments = collect($request->payments ?? [])->map(fn ($payment) => [
            'purchase_code' => trim((string) ($payment['purchase_code'] ?? '')),
            'amount' => (int) ($payment['amount'] ?? 0),
            'expected_remaining' => (int) ($payment['expected_remaining'] ?? 0),
        ])->sortBy('purchase_code', SORT_STRING)->values();

        $batch = $this->batch->newQuery()->where('request_key', trim((string) $request->requestKey))->first();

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

    private function resolveExistingBatch(SupplierPaymentBatch $batch, string $payloadHash): array
    {
        if (! hash_equals((string) $batch->payload_hash, $payloadHash)) {
            throw new \DomainException('Request key sudah digunakan untuk detail pembayaran yang berbeda.', 409);
        }

        if ($batch->status !== 'active') {
            throw new \DomainException('Pembayaran dengan request key ini sudah dibatalkan dan tidak dapat dibuat ulang.', 409);
        }

        return $this->buildBatchResult($batch, true);
    }

    private function buildBatchResult(SupplierPaymentBatch $batch, bool $idempotent): array
    {
        return [
            'batch_code' => $batch->code,
            'payment_amount' => (int) $batch->amount,
            'purchase_count' => (int) $batch->purchase_count,
            'fully_paid_count' => (int) $batch->fully_paid_count,
            'partial_count' => (int) $batch->partial_count,
            'idempotent' => $idempotent,
        ];
    }

    /* ------------------------------------------------------------------ */
    /* Pembatalan pembayaran (batch) */
    /* ------------------------------------------------------------------ */

    /**
     * Batalkan satu batch pembayaran: kembalikan saldo bank, hapus mutasi,
     * hapus riwayat batch, dan hitung ulang status tiap pembelian.
     */
    public function cancelPayment(string $batchCode, string $title): array
    {
        $batch = $this->batch->newQuery()->where('code', $batchCode)->lockForUpdate()->first();

        if (! $batch) {
            throw new \DomainException('Batch pembayaran tidak ditemukan.', 422);
        }

        if ($batch->status !== 'active') {
            throw new \DomainException('Batch pembayaran ini sudah dibatalkan sebelumnya.', 409);
        }

        $histories = $this->history->newQuery()
            ->where('batch_code', $batchCode)
            ->lockForUpdate()
            ->get();

        if ($histories->isEmpty()) {
            throw new \DomainException('Rincian pembayaran batch tidak ditemukan.', 422);
        }

        $reversedTotal = 0;

        foreach ($histories->groupBy('purchaseCode') as $purchaseCode => $purchaseHistories) {
            foreach ($purchaseHistories as $history) {
                $reversedTotal += (float) $history->amount;
                $history->forceDelete();
            }

            $this->recalculatePurchaseStatus((string) $purchaseCode);
        }

        if ($batch->user_bank_code) {
            $this->applyBankMovement($batch->user_bank_code, $reversedTotal, 'in');
        }

        $this->mutation->newQuery()->where('transactionCode', $batchCode)->forceDelete();

        $batch->status = 'cancelled';
        $batch->cancelled_at = now();
        $batch->save();

        return [
            'batch_code' => $batch->code,
            'reversed_amount' => (int) round($reversedTotal),
        ];
    }

    /**
     * Hitung ulang status pembayaran satu pembelian dari seluruh riwayatnya.
     */
    public function recalculatePurchaseStatus(string $purchaseCode): string
    {
        $purchase = $this->service->newQuery()->with('details')->where('code', $purchaseCode)->first();

        if (! $purchase) {
            return 'Unpaid';
        }

        $billing = (float) $this->billingOf($purchase);
        $paid = (float) $this->history->newQuery()
            ->where('purchaseCode', $purchaseCode)
            ->whereNull('deleted_at')
            ->sum('amount');
        $remaining = max(0, $billing - $paid);

        $paymentStatus = $paid <= 0
            ? 'Unpaid'
            : ($remaining <= 0 ? 'Paid' : 'Partial');

        $lastHistory = $this->history->newQuery()
            ->where('purchaseCode', $purchaseCode)
            ->orderByDesc('paymentDate')
            ->orderByDesc('created_at')
            ->first();

        $purchase->paidAmount = $paid;
        $purchase->paymentStatus = $paymentStatus;
        $purchase->status = $paymentStatus === 'Paid' ? 3 : 0;
        $purchase->paymentDate = $lastHistory?->paymentDate;
        $purchase->paymentCode = $lastHistory?->batch_code;
        $purchase->userBankCode = $lastHistory?->userBankCode;
        $purchase->save();

        return $paymentStatus;
    }

    /* ------------------------------------------------------------------ */
    /* Helper saldo bank */
    /* ------------------------------------------------------------------ */

    /**
     * Terapkan pergerakan saldo bank pada live_mutation.
     * Konvensi aplikasi: balance = debit − credit.
     *  - 'out' (uang keluar / pembayaran)  → credit bertambah
     *  - 'in'  (uang masuk / pembatalan)   → debit bertambah
     */
    private function applyBankMovement(string $userBankCode, float $amount, string $direction): void
    {
        $liveMutation = $this->liveMutation->newQuery()
            ->where('userBankCode', $userBankCode)
            ->lockForUpdate()
            ->first();

        if (! $liveMutation) {
            throw new \DomainException('Saldo sumber dana tidak tersedia.', 422);
        }

        $amount = (int) round($amount);
        $currentCredit = (float) $liveMutation->credit;
        $currentDebit = (float) $liveMutation->debit;

        if ($direction === 'out') {
            $currentCredit += $amount;
        } else {
            $currentDebit += $amount;
        }

        $liveMutation->credit = $currentCredit;
        $liveMutation->debit = $currentDebit;
        $liveMutation->balance = $currentDebit - $currentCredit;
        $liveMutation->save();
    }
}
