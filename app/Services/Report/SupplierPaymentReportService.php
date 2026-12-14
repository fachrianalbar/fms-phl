<?php

namespace App\Services\Report;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Laporan Pembayaran Supplier ala rekap manual staf:
 * per supplier, baris pemakaian maintenance dikelompokkan per perusahaan
 * armada (Mobil PT Wijaya / Mobil Pribadi / Mobil PT PHL / lainnya),
 * kolom PO - Tanggal - Plat Mobil - Harga, dengan total per kelompok.
 *
 * Supplier efektif per baris mengikuti MaintenancePaymentStatusService:
 * supplier PO tertaut (maintenance_purchase), fallback supplier master item.
 * Status bayar per baris juga dari service yang sama (lunas/belum/tanpa PO).
 */
class SupplierPaymentReportService
{
    /** Urutan blok seperti contoh rekap staf. */
    public const GROUPS = [
        'wijaya' => 'Mobil PT Wijaya',
        'pribadi' => 'Mobil Pribadi',
        'phl' => 'Mobil PT PHL',
        'lainnya' => 'Mobil Lainnya',
    ];

    public function __construct(private readonly MaintenancePaymentStatusService $paymentStatus) {}

    public static function groupKey(?string $fleetCompanyName): string
    {
        $name = strtoupper(trim((string) $fleetCompanyName));

        return match (true) {
            str_contains($name, 'WIJAYA TRANS') => 'wijaya',
            $name === 'HENDRI WIJAYA' => 'pribadi',
            str_contains($name, 'PUTRI HOKI') => 'phl',
            default => 'lainnya',
        };
    }

    /**
     * @param  array{supplierCode: ?string, startDate: ?string, endDate: ?string, status: ?string}  $filters
     * @return Collection<int, object> baris pemakaian terurut tanggal
     */
    public function rows(array $filters): Collection
    {
        $query = $this->paymentStatus->joinFleet($this->paymentStatus->baseQuery(true))
            ->select([
                DB::raw(MaintenancePaymentStatusService::SUPPLIER_CODE.' as supplierCode'),
                'supplier.name as supplierName',
                'supplier.bank_name as supplierBankName',
                'supplier.bank_account_number as supplierBankAccountNumber',
                'supplier.bank_account_name as supplierBankAccountName',
                DB::raw('COALESCE(mps.poDate, maintenance.date) as date'),
                'maintenance.date as usageDate',
                'fleet.plateNumber as plateNumber',
                'fleet_company.name as fleetCompanyName',
                'mps.poCodes as poCodes',
                'maintenance_detail.qty as qty',
                'maintenance_detail.price as price',
                DB::raw(MaintenancePaymentStatusService::LINE_AMOUNT.' as amount'),
                DB::raw(MaintenancePaymentStatusService::PAYMENT_STATUS.' as paymentStatus'),
            ])
            ->whereNotNull(DB::raw(MaintenancePaymentStatusService::SUPPLIER_CODE));

        if (! empty($filters['supplierCode'])) {
            $query->whereRaw(MaintenancePaymentStatusService::SUPPLIER_CODE.' = ?', [$filters['supplierCode']]);
        }
        // Basis tanggal laporan = tanggal nota keluar (tanggal PO asal pemakaian),
        // bukan tanggal pemakaian di maintenance.
        if (! empty($filters['startDate'])) {
            $query->whereDate(DB::raw('COALESCE(mps.poDate, maintenance.date)'), '>=', $filters['startDate']);
        }
        if (! empty($filters['endDate'])) {
            $query->whereDate(DB::raw('COALESCE(mps.poDate, maintenance.date)'), '<=', $filters['endDate']);
        }
        if (! empty($filters['status'])) {
            $query->whereRaw('('.MaintenancePaymentStatusService::PAYMENT_STATUS.') = ?', [$filters['status']]);
        }

        $rows = $query
            ->orderBy('supplier.name')
            ->orderBy(DB::raw('COALESCE(mps.poDate, maintenance.date)'))
            ->orderBy('fleet.plateNumber')
            ->limit(10000)
            ->get()
            ->map(function ($row) {
                $row->amount = (float) $row->amount;
                $row->groupKey = self::groupKey($row->fleetCompanyName);

                return $row;
            });

        // Satu PO + satu plat langsung dijumlahkan (tidak terpisah per item).
        return $rows
            ->groupBy(fn ($row) => implode('|', [
                $row->supplierCode,
                $row->groupKey,
                $row->poCodes ?? '-',
                $row->plateNumber ?? '-',
                $row->date ?? '-',
                $row->paymentStatus,
            ]))
            ->map(function (Collection $group) {
                $row = $group->first();
                $row->amount = (float) $group->sum('amount');
                $row->qty = (float) $group->sum('qty');

                return $row;
            })
            ->values();
    }

    /**
     * Kelompokkan baris menjadi struktur siap tampil:
     * [supplierCode => [supplier, blocks[ groupKey => [label, rows, total, statusCounts] ], total, statusTotals]]
     */
    public function grouped(array $filters): Collection
    {
        return $this->rows($filters)
            ->groupBy('supplierCode')
            ->map(function (Collection $supplierRows) {
                $blocks = collect(self::GROUPS)
                    ->map(function (string $label, string $key) use ($supplierRows) {
                        $rows = $supplierRows->where('groupKey', $key)->values();

                        return [
                            'key' => $key,
                            'label' => $label,
                            'rows' => $rows,
                            'total' => (float) $rows->sum('amount'),
                            'statusCounts' => $rows->countBy('paymentStatus'),
                            'allPaid' => $rows->isNotEmpty()
                                && $rows->every(fn ($r) => $r->paymentStatus === MaintenancePaymentStatusService::STATUS_PAID),
                        ];
                    })
                    // Blok utama selalu tampil (seperti contoh), blok Lainnya hanya bila ada isi.
                    ->filter(fn (array $block) => $block['key'] !== 'lainnya' || $block['rows']->isNotEmpty())
                    ->values();

                return [
                    'supplierCode' => $supplierRows->first()->supplierCode,
                    'supplierName' => $supplierRows->first()->supplierName ?: $supplierRows->first()->supplierCode,
                    'supplierBankName' => $supplierRows->first()->supplierBankName ?? null,
                    'supplierBankAccountNumber' => $supplierRows->first()->supplierBankAccountNumber ?? null,
                    'supplierBankAccountName' => $supplierRows->first()->supplierBankAccountName ?? null,
                    'blocks' => $blocks,
                    'total' => (float) $supplierRows->sum('amount'),
                    'rowCount' => $supplierRows->count(),
                    'statusTotals' => $supplierRows->groupBy('paymentStatus')
                        ->map(fn (Collection $g) => ['count' => $g->count(), 'amount' => (float) $g->sum('amount')]),
                ];
            })
            ->values();
    }
}
