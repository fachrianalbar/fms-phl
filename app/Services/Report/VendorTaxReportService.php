<?php

namespace App\Services\Report;

use App\Http\Controllers\Report\VendorTaxController;
use App\Models\Finance\VendorPayment;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class VendorTaxReportService
{
    /**
     * Daftar grup tab Faktur Pajak Vendor (tanpa array detail item di payload DataTables).
     *
     * @param  array{fleetCompanyCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    public function fakturGroups(array $filters, ?string $search = null): Collection
    {
        $groups = $this->buildFakturData($filters);
        $groups = $this->applyFileStatusFilter($groups, $filters['fileStatus'] ?? null);
        $groups = $this->applySearch($groups, $search, 'faktur');

        return $groups->map(fn (object $group): object => $this->stripItems($group))->values();
    }

    /**
     * Daftar grup tab Faktur Pajak Vendor lengkap dengan rincian nota untuk Export Excel/PDF.
     *
     * @param  array{fleetCompanyCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    public function fakturGroupsWithDetails(array $filters): Collection
    {
        $groups = $this->buildFakturData($filters);

        return $this->applyFileStatusFilter($groups, $filters['fileStatus'] ?? null)->values();
    }

    /**
     * Rincian satu grup Faktur Pajak Vendor untuk expandable child row.
     *
     * @param  array{fleetCompanyCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return array<string, mixed>|null
     */
    public function fakturDetail(string $number, array $filters): ?array
    {
        $key = $this->normalizeNumberKey($number);
        if ($key === '') {
            return null;
        }

        $group = $this->buildFakturData($filters, $key)->first();
        if (! $group) {
            return null;
        }

        return [
            'group' => $this->stripItems($group),
            'items' => $group->items,
            'totals' => [
                'nota_count' => $group->nota_count,
                'tonase' => $group->total_tonase,
                'dpp' => $group->total_dpp,
            ],
            'files' => $group->files,
            'out_of_filter_count' => $group->out_of_filter_count,
        ];
    }

    /**
     * Daftar grup tab Bukti Potong Vendor (tanpa array detail item di payload DataTables).
     *
     * @param  array{fleetCompanyCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    public function bupotGroups(array $filters, ?string $search = null): Collection
    {
        $groups = $this->buildBupotData($filters);
        $groups = $this->applyFileStatusFilter($groups, $filters['fileStatus'] ?? null);
        $groups = $this->applySearch($groups, $search, 'bupot');

        return $groups->map(fn (object $group): object => $this->stripItems($group))->values();
    }

    /**
     * Daftar grup tab Bukti Potong Vendor lengkap dengan rincian nota untuk Export Excel/PDF.
     *
     * @param  array{fleetCompanyCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    public function bupotGroupsWithDetails(array $filters): Collection
    {
        $groups = $this->buildBupotData($filters);

        return $this->applyFileStatusFilter($groups, $filters['fileStatus'] ?? null)->values();
    }

    /**
     * Rincian satu grup Bukti Potong Vendor untuk expandable child row.
     *
     * @param  array{fleetCompanyCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return array<string, mixed>|null
     */
    public function bupotDetail(string $number, array $filters): ?array
    {
        $key = $this->normalizeNumberKey($number);
        if ($key === '') {
            return null;
        }

        $group = $this->buildBupotData($filters, $key)->first();
        if (! $group) {
            return null;
        }

        return [
            'group' => $this->stripItems($group),
            'items' => $group->items,
            'totals' => [
                'nota_count' => $group->nota_count,
                'tonase' => $group->total_tonase,
                'dpp' => $group->total_dpp,
                'pph' => $group->total_pph,
            ],
            'files' => $group->files,
            'has_legacy' => $group->has_legacy,
            'has_header_only_pph' => $group->has_header_only_pph,
            'out_of_filter_count' => $group->out_of_filter_count,
        ];
    }

    /**
     * Hitung KPI summary cards dari koleksi grup terfilter.
     *
     * @param  Collection<int, object>  $groups
     * @return array<string, int|float>
     */
    public function computeStats(Collection $groups, string $tab): array
    {
        $withFile = $groups->where('has_file', true)->count();
        $groupCount = $groups->count();

        $stats = [
            'group_count' => $groupCount,
            'item_count' => (int) $groups->sum('nota_count'),
            'total_tonase' => round((float) $groups->sum('total_tonase'), 2),
            'total_dpp' => round((float) $groups->sum('total_dpp'), 2),
            'with_file_count' => $withFile,
            'without_file_count' => $groupCount - $withFile,
        ];

        if ($tab !== 'faktur') {
            $stats['total_pph'] = round((float) $groups->sum('total_pph'), 2);
        }

        return $stats;
    }

    /**
     * @param  array{fleetCompanyCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    private function buildFakturData(array $filters, ?string $onlyKey = null): Collection
    {
        $latestPaymentSub = $this->latestPaymentSubquery();

        $query = VendorPayment::query()
            ->select([
                'vendor_payment.id',
                DB::raw(VendorTaxController::NOTA_DATE_EXPR.' as notaDate'),
                DB::raw(VendorTaxController::NOTA_NUMBER_EXPR.' as notaNumber'),
                'fleet_company.code as fleetCompanyCode',
                'fleet_company.npwp',
                'fleet_company.name as vendorName',
                'fleet_company.address as vendorAddress',
                'order.orderDate',
                'material.name as materialName',
                DB::raw('COALESCE(order.qty, 0) as tonase'),
                DB::raw(VendorTaxController::OA_EXPR.' as oa'),
                DB::raw('COALESCE(vendor_payment.amount, 0) as dpp'),
                'vendor_payment.tax_invoice_number',
                'vendor_payment.tax_invoice_file_name',
                'vph.lastPaymentDate',
            ])
            ->leftJoin('order', function (JoinClause $join): void {
                $join->on('order.code', '=', 'vendor_payment.orderCode')
                    ->whereNull('order.deleted_at');
            })
            ->leftJoin('fleet', function (JoinClause $join): void {
                $join->on('fleet.code', '=', 'order.fleetCode')
                    ->whereNull('fleet.deleted_at');
            })
            ->leftJoin('fleet_company', function (JoinClause $join): void {
                $join->on('fleet_company.code', '=', 'fleet.fleetCompanyCode')
                    ->whereNull('fleet_company.deleted_at');
            })
            ->leftJoin('material', function (JoinClause $join): void {
                $join->on('material.code', '=', 'order.materialCode')
                    ->whereNull('material.deleted_at');
            })
            ->leftJoinSub($latestPaymentSub, 'vph', function (JoinClause $join): void {
                $join->on(
                    DB::raw('vph.vendor_payment_id COLLATE utf8mb4_unicode_ci'),
                    '=',
                    DB::raw('vendor_payment.id COLLATE utf8mb4_unicode_ci')
                );
            })
            ->whereNull('vendor_payment.deleted_at')
            ->whereRaw("TRIM(COALESCE(vendor_payment.tax_invoice_number, '')) <> ''");

        if ($onlyKey !== null) {
            $query->whereRaw('LOWER(TRIM(vendor_payment.tax_invoice_number)) = ?', [$onlyKey]);
        }
        if (! empty($filters['fleetCompanyCode'])) {
            $query->where('fleet_company.code', $filters['fleetCompanyCode']);
        }
        if (! empty($filters['startDate'])) {
            $query->whereRaw('DATE('.VendorTaxController::NOTA_DATE_EXPR.') >= ?', [$filters['startDate']]);
        }
        if (! empty($filters['endDate'])) {
            $query->whereRaw('DATE('.VendorTaxController::NOTA_DATE_EXPR.') <= ?', [$filters['endDate']]);
        }

        $rows = $query
            ->orderByDesc('notaDate')
            ->orderBy('notaNumber')
            ->toBase()
            ->get();

        if ($rows->isEmpty()) {
            return collect();
        }

        $grouped = [];
        foreach ($rows as $row) {
            $number = trim((string) $row->tax_invoice_number);
            $key = $this->normalizeNumberKey($number);
            if ($key === '') {
                continue;
            }

            $dpp = (float) $row->dpp;
            $tonase = (float) $row->tonase;
            $oa = (float) $row->oa;
            $notaDate = $row->notaDate ? Carbon::parse($row->notaDate)->format('Y-m-d') : null;
            $notaNumber = $row->notaNumber ?: ($row->id ?: '-');
            $vendorName = $row->vendorName ?: '-';
            $vendorKey = $row->fleetCompanyCode ?: $vendorName;
            $npwp = trim((string) ($row->npwp ?? ''));
            $hasRowFile = filled($row->tax_invoice_file_name);
            $fileUrl = $hasRowFile ? route('report.vendor-tax.faktur-file', $row->id) : null;

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'group_key' => $key,
                    'tax_invoice_number' => $number,
                    'number' => $number,
                    'vendor_keys' => [],
                    'vendors' => [],
                    'npwps' => [],
                    'min_date' => null,
                    'max_date' => null,
                    'nota_count' => 0,
                    'total_tonase' => 0.0,
                    'total_dpp' => 0.0,
                    'files_map' => [],
                    'nota_numbers' => [],
                    'items' => [],
                ];
            }

            $grouped[$key]['vendor_keys'][$vendorKey] = true;
            $grouped[$key]['vendors'][$vendorName] = true;
            if ($npwp !== '') {
                $grouped[$key]['npwps'][$npwp] = true;
            }

            if ($notaDate !== null) {
                if ($grouped[$key]['min_date'] === null || $notaDate < $grouped[$key]['min_date']) {
                    $grouped[$key]['min_date'] = $notaDate;
                }
                if ($grouped[$key]['max_date'] === null || $notaDate > $grouped[$key]['max_date']) {
                    $grouped[$key]['max_date'] = $notaDate;
                }
            }

            $grouped[$key]['nota_count']++;
            $grouped[$key]['total_tonase'] += $tonase;
            $grouped[$key]['total_dpp'] += $dpp;
            $grouped[$key]['nota_numbers'][] = $notaNumber;

            if ($hasRowFile) {
                $fileName = (string) $row->tax_invoice_file_name;
                if (! isset($grouped[$key]['files_map'][$fileName])) {
                    $grouped[$key]['files_map'][$fileName] = [
                        'file_name' => $fileName,
                        'url' => $fileUrl,
                        'label' => $notaNumber,
                    ];
                }
            }

            $grouped[$key]['items'][] = [
                'vendor_payment_id' => $row->id,
                'nota_number' => $notaNumber,
                'nota_date' => $notaDate ? Carbon::parse($notaDate)->format('d-m-Y') : '-',
                'nota_date_raw' => $notaDate,
                'vendor_name' => $vendorName,
                'npwp' => $npwp !== '' ? $npwp : '-',
                'vendor_address' => $row->vendorAddress ?: '-',
                'order_date' => $row->orderDate ? Carbon::parse($row->orderDate)->format('d-m-Y') : '-',
                'material_name' => $row->materialName ?: '-',
                'tonase' => round($tonase, 2),
                'oa' => round($oa, 2),
                'dpp' => round($dpp, 2),
                'last_payment_date' => $row->lastPaymentDate ? Carbon::parse($row->lastPaymentDate)->format('d-m-Y') : '-',
                'file_name' => $hasRowFile ? (string) $row->tax_invoice_file_name : null,
                'file_url' => $fileUrl,
            ];
        }

        $allCounts = $this->hasPreGroupFilters($filters)
            ? $this->fakturTotalCountsByKey(array_keys($grouped))
            : [];

        $result = collect();
        foreach ($grouped as $key => $g) {
            $vendorList = array_keys($g['vendors']);
            $npwpList = array_keys($g['npwps']);
            $files = array_values($g['files_map']);
            $fileCount = count($files);
            $hasFile = $fileCount > 0;
            $totalInDb = $allCounts[$key] ?? $g['nota_count'];
            $dateRange = $this->formatDateRange($g['min_date'], $g['max_date']);

            $result->push((object) [
                'group_key' => $g['group_key'],
                'tax_invoice_number' => $g['tax_invoice_number'],
                'number' => $g['number'],
                'vendors' => $vendorList,
                'vendor_names' => implode(', ', $vendorList),
                'is_multi_party' => count($g['vendor_keys']) > 1,
                'npwps' => $npwpList !== [] ? implode(', ', $npwpList) : '-',
                'min_date' => $g['min_date'],
                'max_date' => $g['max_date'],
                'nota_date_range' => $dateRange,
                'date_range' => $dateRange,
                'nota_count' => $g['nota_count'],
                'total_tonase' => round($g['total_tonase'], 2),
                'total_dpp' => round($g['total_dpp'], 2),
                'files' => $files,
                'file_count' => $fileCount,
                'has_file' => $hasFile,
                'is_multi_file' => $fileCount > 1,
                'file_status_label' => $hasFile ? 'Ada File' : 'Belum Upload',
                'nota_numbers' => array_values(array_unique($g['nota_numbers'])),
                'out_of_filter_count' => max(0, $totalInDb - $g['nota_count']),
                'items' => $g['items'],
            ]);
        }

        return $this->sortGroups($result);
    }

    /**
     * @param  array{fleetCompanyCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    private function buildBupotData(array $filters, ?string $onlyKey = null): Collection
    {
        $latestPaymentSub = $this->latestPaymentSubquery();

        // 1. Sumber terstruktur: header vendor_tax_deduction
        $headerQuery = DB::table('vendor_tax_deduction as vtd')
            ->leftJoin('fleet_company as fc', function (JoinClause $join): void {
                $join->on('fc.code', '=', 'vtd.fleetCompanyCode')
                    ->whereNull('fc.deleted_at');
            })
            ->whereNull('vtd.deleted_at')
            ->whereRaw("TRIM(COALESCE(vtd.withholding_tax_number, '')) <> ''")
            ->select([
                'vtd.id',
                'vtd.code',
                'vtd.fleetCompanyCode',
                'fc.name as headerVendorName',
                'fc.npwp as headerNpwp',
                'vtd.withholding_tax_number',
                'vtd.withholding_tax_amount',
                'vtd.withholding_tax_date',
                'vtd.file_name',
            ]);

        if ($onlyKey !== null) {
            $headerQuery->whereRaw('LOWER(TRIM(vtd.withholding_tax_number)) = ?', [$onlyKey]);
        }
        if (! empty($filters['startDate'])) {
            $headerQuery->whereDate('vtd.withholding_tax_date', '>=', $filters['startDate']);
        }
        if (! empty($filters['endDate'])) {
            $headerQuery->whereDate('vtd.withholding_tax_date', '<=', $filters['endDate']);
        }

        $headers = $headerQuery->get();
        $headerCodes = $headers->pluck('code')->all();

        // Batch ambil seluruh detail aktif milik header (anti N+1 + deteksi header-only PPh).
        $allDetailsByHeader = collect();
        if ($headerCodes !== []) {
            $allDetailsByHeader = DB::table('vendor_tax_deduction_detail as vtdd')
                ->leftJoin('vendor_payment', function (JoinClause $join): void {
                    $join->on('vendor_payment.id', '=', 'vtdd.vendorPaymentId')
                        ->whereNull('vendor_payment.deleted_at');
                })
                ->leftJoin('order', function (JoinClause $join): void {
                    $join->on('order.code', '=', 'vendor_payment.orderCode')
                        ->whereNull('order.deleted_at');
                })
                ->leftJoin('fleet', function (JoinClause $join): void {
                    $join->on('fleet.code', '=', 'order.fleetCode')
                        ->whereNull('fleet.deleted_at');
                })
                ->leftJoin('fleet_company', function (JoinClause $join): void {
                    $join->on('fleet_company.code', '=', 'fleet.fleetCompanyCode')
                        ->whereNull('fleet_company.deleted_at');
                })
                ->leftJoin('material', function (JoinClause $join): void {
                    $join->on('material.code', '=', 'order.materialCode')
                        ->whereNull('material.deleted_at');
                })
                ->leftJoinSub($latestPaymentSub, 'vph', function (JoinClause $join): void {
                    $join->on(
                        DB::raw('vph.vendor_payment_id COLLATE utf8mb4_unicode_ci'),
                        '=',
                        DB::raw('vendor_payment.id COLLATE utf8mb4_unicode_ci')
                    );
                })
                ->whereNull('vtdd.deleted_at')
                ->whereIn('vtdd.vendorTaxDeductionCode', $headerCodes)
                ->select([
                    'vtdd.id as detail_id',
                    'vtdd.vendorTaxDeductionCode',
                    'vtdd.vendorPaymentId',
                    'vtdd.pph_amount as detail_pph_amount',
                    'vendor_payment.id as vp_id',
                    DB::raw(VendorTaxController::NOTA_NUMBER_EXPR.' as notaNumber'),
                    DB::raw(VendorTaxController::NOTA_DATE_EXPR.' as notaDate'),
                    'vendor_payment.tax_invoice_number',
                    'vendor_payment.tax_invoice_file_name',
                    'fleet_company.code as fleetCompanyCode',
                    'fleet_company.name as vendorName',
                    'fleet_company.npwp',
                    'order.orderDate',
                    'material.name as materialName',
                    DB::raw('COALESCE(order.qty, 0) as tonase'),
                    DB::raw('COALESCE(vendor_payment.amount, 0) as dpp'),
                    'vph.lastPaymentDate',
                ])
                ->orderByDesc('notaDate')
                ->orderBy('notaNumber')
                ->get()
                ->groupBy('vendorTaxDeductionCode');
        }

        $grouped = [];
        $ensureGroup = function (string $key, string $number) use (&$grouped): void {
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'group_key' => $key,
                    'withholding_tax_number' => $number,
                    'number' => $number,
                    'vendor_keys' => [],
                    'vendors' => [],
                    'npwps' => [],
                    'min_date' => null,
                    'max_date' => null,
                    'nota_seen' => [],
                    'nota_count' => 0,
                    'total_tonase' => 0.0,
                    'total_dpp' => 0.0,
                    'total_pph' => 0.0,
                    'files_map' => [],
                    'nota_numbers' => [],
                    'has_legacy' => false,
                    'has_header_only_pph' => false,
                    'items' => [],
                ];
            }
        };

        $updateDateRange = function (string $key, ?string $date) use (&$grouped): void {
            if ($date === null) {
                return;
            }
            if ($grouped[$key]['min_date'] === null || $date < $grouped[$key]['min_date']) {
                $grouped[$key]['min_date'] = $date;
            }
            if ($grouped[$key]['max_date'] === null || $date > $grouped[$key]['max_date']) {
                $grouped[$key]['max_date'] = $date;
            }
        };

        foreach ($headers as $vtd) {
            $number = trim((string) $vtd->withholding_tax_number);
            $key = $this->normalizeNumberKey($number);
            if ($key === '') {
                continue;
            }

            $allDetails = $allDetailsByHeader->get($vtd->code, collect());
            $activeDetails = $allDetails->filter(fn ($d) => $d->vp_id !== null)->values();
            $hasAnyDetailPph = $allDetails->contains(fn ($d) => $d->detail_pph_amount !== null);
            $isHeaderOnlyPph = ! $hasAnyDetailPph;

            $vendorFilter = $filters['fleetCompanyCode'] ?? null;
            if ($activeDetails->isNotEmpty()) {
                $matchedDetails = $vendorFilter
                    ? $activeDetails->filter(fn ($d) => ($d->fleetCompanyCode ?: $vtd->fleetCompanyCode) === $vendorFilter)->values()
                    : $activeDetails;

                if ($matchedDetails->isEmpty()) {
                    continue;
                }
            } else {
                if ($vendorFilter && $vtd->fleetCompanyCode !== $vendorFilter) {
                    continue;
                }
                $matchedDetails = collect();
            }

            $ensureGroup($key, $number);
            $bupotDate = $vtd->withholding_tax_date ? Carbon::parse($vtd->withholding_tax_date)->format('Y-m-d') : null;
            $updateDateRange($key, $bupotDate);

            $hasHeaderFile = filled($vtd->file_name);
            $headerFileUrl = $hasHeaderFile ? route('report.vendor-tax-deduction.file', $vtd->id) : null;
            if ($hasHeaderFile) {
                $fileName = (string) $vtd->file_name;
                if (! isset($grouped[$key]['files_map'][$fileName])) {
                    $grouped[$key]['files_map'][$fileName] = [
                        'file_name' => $fileName,
                        'url' => $headerFileUrl,
                        'label' => $vtd->code,
                    ];
                }
            }

            // Anti-double-counting: bila semua detail NULL, tambahkan nominal header TEPAT 1 kali.
            if ($isHeaderOnlyPph) {
                $grouped[$key]['total_pph'] += (float) ($vtd->withholding_tax_amount ?? 0);
                if ($matchedDetails->isNotEmpty()) {
                    $grouped[$key]['has_header_only_pph'] = true;
                }
            }

            if ($matchedDetails->isEmpty()) {
                $vendorName = $vtd->headerVendorName ?: '-';
                $vendorKey = $vtd->fleetCompanyCode ?: $vendorName;
                $npwp = trim((string) ($vtd->headerNpwp ?? ''));

                $grouped[$key]['vendor_keys'][$vendorKey] = true;
                $grouped[$key]['vendors'][$vendorName] = true;
                if ($npwp !== '') {
                    $grouped[$key]['npwps'][$npwp] = true;
                }

                continue;
            }

            foreach ($matchedDetails as $d) {
                $vpId = (string) $d->vp_id;
                $notaNumber = $d->notaNumber ?: $vpId;
                $vendorName = $d->vendorName ?: ($vtd->headerVendorName ?: '-');
                $vendorKey = $d->fleetCompanyCode ?: ($vtd->fleetCompanyCode ?: $vendorName);
                $npwp = trim((string) ($d->npwp ?? ''));
                $dpp = (float) $d->dpp;
                $tonase = (float) $d->tonase;
                $detailPph = $isHeaderOnlyPph ? null : (float) ($d->detail_pph_amount ?? 0);
                $notaDate = $d->notaDate ? Carbon::parse($d->notaDate)->format('Y-m-d') : null;
                $hasFakturFile = filled($d->tax_invoice_file_name);

                $grouped[$key]['vendor_keys'][$vendorKey] = true;
                $grouped[$key]['vendors'][$vendorName] = true;
                if ($npwp !== '') {
                    $grouped[$key]['npwps'][$npwp] = true;
                }

                if (! isset($grouped[$key]['nota_seen'][$vpId])) {
                    $grouped[$key]['nota_seen'][$vpId] = true;
                    $grouped[$key]['nota_count']++;
                    $grouped[$key]['total_tonase'] += $tonase;
                    $grouped[$key]['total_dpp'] += $dpp;
                    $grouped[$key]['nota_numbers'][] = $notaNumber;
                }

                if (! $isHeaderOnlyPph) {
                    $grouped[$key]['total_pph'] += $detailPph;
                }

                $grouped[$key]['items'][] = [
                    'source' => 'deduction',
                    'deduction_code' => $vtd->code,
                    'vendor_payment_id' => $vpId,
                    'nota_number' => $notaNumber,
                    'nota_date' => $notaDate ? Carbon::parse($notaDate)->format('d-m-Y') : '-',
                    'withholding_tax_date' => $bupotDate ? Carbon::parse($bupotDate)->format('d-m-Y') : '-',
                    'vendor_name' => $vendorName,
                    'npwp' => $npwp !== '' ? $npwp : '-',
                    'order_date' => $d->orderDate ? Carbon::parse($d->orderDate)->format('d-m-Y') : '-',
                    'material_name' => $d->materialName ?: '-',
                    'tax_invoice_number' => $d->tax_invoice_number ?: '-',
                    'tax_invoice_file_url' => $hasFakturFile ? route('report.vendor-tax.faktur-file', $vpId) : null,
                    'tonase' => round($tonase, 2),
                    'dpp' => round($dpp, 2),
                    'pph_amount' => $detailPph !== null ? round($detailPph, 2) : null,
                    'pph_from_header' => $isHeaderOnlyPph,
                    'last_payment_date' => $d->lastPaymentDate ? Carbon::parse($d->lastPaymentDate)->format('d-m-Y') : '-',
                    'file_name' => $hasHeaderFile ? (string) $vtd->file_name : null,
                    'file_url' => $headerFileUrl,
                ];
            }
        }

        // 2. Sumber legacy: kolom withholding_tax_* di vendor_payment tanpa detail aktif di vendor_tax_deduction_detail
        $legacyQuery = VendorPayment::query()
            ->select([
                'vendor_payment.id',
                DB::raw(VendorTaxController::NOTA_DATE_EXPR.' as notaDate'),
                DB::raw(VendorTaxController::NOTA_NUMBER_EXPR.' as notaNumber'),
                'vendor_payment.tax_invoice_number',
                'vendor_payment.tax_invoice_file_name',
                'vendor_payment.withholding_tax_number',
                'vendor_payment.withholding_tax_amount',
                'vendor_payment.withholding_tax_date',
                'fleet_company.code as fleetCompanyCode',
                'fleet_company.name as vendorName',
                'fleet_company.npwp',
                'order.orderDate',
                'material.name as materialName',
                DB::raw('COALESCE(order.qty, 0) as tonase'),
                DB::raw('COALESCE(vendor_payment.amount, 0) as dpp'),
                'vph.lastPaymentDate',
            ])
            ->leftJoin('order', function (JoinClause $join): void {
                $join->on('order.code', '=', 'vendor_payment.orderCode')
                    ->whereNull('order.deleted_at');
            })
            ->leftJoin('fleet', function (JoinClause $join): void {
                $join->on('fleet.code', '=', 'order.fleetCode')
                    ->whereNull('fleet.deleted_at');
            })
            ->leftJoin('fleet_company', function (JoinClause $join): void {
                $join->on('fleet_company.code', '=', 'fleet.fleetCompanyCode')
                    ->whereNull('fleet_company.deleted_at');
            })
            ->leftJoin('material', function (JoinClause $join): void {
                $join->on('material.code', '=', 'order.materialCode')
                    ->whereNull('material.deleted_at');
            })
            ->leftJoinSub($latestPaymentSub, 'vph', function (JoinClause $join): void {
                $join->on(
                    DB::raw('vph.vendor_payment_id COLLATE utf8mb4_unicode_ci'),
                    '=',
                    DB::raw('vendor_payment.id COLLATE utf8mb4_unicode_ci')
                );
            })
            ->whereNull('vendor_payment.deleted_at')
            ->whereRaw("TRIM(COALESCE(vendor_payment.withholding_tax_number, '')) <> ''")
            ->whereNotExists(function (QueryBuilder $sub): void {
                $sub->select(DB::raw(1))
                    ->from('vendor_tax_deduction_detail as vtdd_chk')
                    ->join('vendor_tax_deduction as vtd_chk', function (JoinClause $join): void {
                        $join->on('vtd_chk.code', '=', 'vtdd_chk.vendorTaxDeductionCode')
                            ->whereNull('vtd_chk.deleted_at');
                    })
                    ->whereColumn('vtdd_chk.vendorPaymentId', 'vendor_payment.id')
                    ->whereNull('vtdd_chk.deleted_at');
            });

        if ($onlyKey !== null) {
            $legacyQuery->whereRaw('LOWER(TRIM(vendor_payment.withholding_tax_number)) = ?', [$onlyKey]);
        }
        if (! empty($filters['fleetCompanyCode'])) {
            $legacyQuery->where('fleet_company.code', $filters['fleetCompanyCode']);
        }
        if (! empty($filters['startDate'])) {
            $legacyQuery->whereDate('vendor_payment.withholding_tax_date', '>=', $filters['startDate']);
        }
        if (! empty($filters['endDate'])) {
            $legacyQuery->whereDate('vendor_payment.withholding_tax_date', '<=', $filters['endDate']);
        }

        $legacyRows = $legacyQuery
            ->orderByDesc('vendor_payment.withholding_tax_date')
            ->orderBy('notaNumber')
            ->toBase()
            ->get();

        foreach ($legacyRows as $row) {
            $number = trim((string) $row->withholding_tax_number);
            $key = $this->normalizeNumberKey($number);
            if ($key === '') {
                continue;
            }

            $ensureGroup($key, $number);
            $bupotDate = $row->withholding_tax_date ? Carbon::parse($row->withholding_tax_date)->format('Y-m-d') : null;
            $updateDateRange($key, $bupotDate);

            $vpId = (string) $row->id;
            $notaNumber = $row->notaNumber ?: $vpId;
            $vendorName = $row->vendorName ?: '-';
            $vendorKey = $row->fleetCompanyCode ?: $vendorName;
            $npwp = trim((string) ($row->npwp ?? ''));
            $dpp = (float) $row->dpp;
            $tonase = (float) $row->tonase;
            $pph = (float) ($row->withholding_tax_amount ?? 0);
            $notaDate = $row->notaDate ? Carbon::parse($row->notaDate)->format('Y-m-d') : null;
            $hasFakturFile = filled($row->tax_invoice_file_name);

            $grouped[$key]['has_legacy'] = true;
            $grouped[$key]['vendor_keys'][$vendorKey] = true;
            $grouped[$key]['vendors'][$vendorName] = true;
            if ($npwp !== '') {
                $grouped[$key]['npwps'][$npwp] = true;
            }

            if (! isset($grouped[$key]['nota_seen'][$vpId])) {
                $grouped[$key]['nota_seen'][$vpId] = true;
                $grouped[$key]['nota_count']++;
                $grouped[$key]['total_tonase'] += $tonase;
                $grouped[$key]['total_dpp'] += $dpp;
                $grouped[$key]['nota_numbers'][] = $notaNumber;
            }

            $grouped[$key]['total_pph'] += $pph;

            $grouped[$key]['items'][] = [
                'source' => 'legacy',
                'deduction_code' => null,
                'vendor_payment_id' => $vpId,
                'nota_number' => $notaNumber,
                'nota_date' => $notaDate ? Carbon::parse($notaDate)->format('d-m-Y') : '-',
                'withholding_tax_date' => $bupotDate ? Carbon::parse($bupotDate)->format('d-m-Y') : '-',
                'vendor_name' => $vendorName,
                'npwp' => $npwp !== '' ? $npwp : '-',
                'order_date' => $row->orderDate ? Carbon::parse($row->orderDate)->format('d-m-Y') : '-',
                'material_name' => $row->materialName ?: '-',
                'tax_invoice_number' => $row->tax_invoice_number ?: '-',
                'tax_invoice_file_url' => $hasFakturFile ? route('report.vendor-tax.faktur-file', $vpId) : null,
                'tonase' => round($tonase, 2),
                'dpp' => round($dpp, 2),
                'pph_amount' => round($pph, 2),
                'pph_from_header' => false,
                'last_payment_date' => $row->lastPaymentDate ? Carbon::parse($row->lastPaymentDate)->format('d-m-Y') : '-',
                'file_name' => null,
                'file_url' => null,
            ];
        }

        if ($grouped === []) {
            return collect();
        }

        $allCounts = $this->hasPreGroupFilters($filters)
            ? $this->bupotTotalCountsByKey(array_keys($grouped))
            : [];

        $result = collect();
        foreach ($grouped as $key => $g) {
            $vendorList = array_keys($g['vendors']);
            $npwpList = array_keys($g['npwps']);
            $files = array_values($g['files_map']);
            $fileCount = count($files);
            $hasFile = $fileCount > 0;
            $totalInDb = $allCounts[$key] ?? $g['nota_count'];
            $dateRange = $this->formatDateRange($g['min_date'], $g['max_date']);

            $result->push((object) [
                'group_key' => $g['group_key'],
                'withholding_tax_number' => $g['withholding_tax_number'],
                'number' => $g['number'],
                'vendors' => $vendorList,
                'vendor_names' => implode(', ', $vendorList),
                'is_multi_party' => count($g['vendor_keys']) > 1,
                'npwps' => $npwpList !== [] ? implode(', ', $npwpList) : '-',
                'min_date' => $g['min_date'],
                'max_date' => $g['max_date'],
                'withholding_tax_date' => $dateRange,
                'date_range' => $dateRange,
                'nota_count' => $g['nota_count'],
                'total_tonase' => round($g['total_tonase'], 2),
                'total_dpp' => round($g['total_dpp'], 2),
                'total_pph' => round($g['total_pph'], 2),
                'files' => $files,
                'file_count' => $fileCount,
                'has_file' => $hasFile,
                'is_multi_file' => $fileCount > 1,
                'file_status_label' => $hasFile ? 'Ada File' : 'Belum Upload',
                'has_legacy' => $g['has_legacy'],
                'has_header_only_pph' => $g['has_header_only_pph'],
                'nota_numbers' => array_values(array_unique($g['nota_numbers'])),
                'out_of_filter_count' => max(0, $totalInDb - $g['nota_count']),
                'items' => $g['items'],
            ]);
        }

        return $this->sortGroups($result);
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<string, int>
     */
    private function fakturTotalCountsByKey(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return DB::table('vendor_payment')
            ->whereNull('deleted_at')
            ->whereRaw("TRIM(COALESCE(tax_invoice_number, '')) <> ''")
            ->whereIn(DB::raw('LOWER(TRIM(tax_invoice_number))'), $keys)
            ->selectRaw('LOWER(TRIM(tax_invoice_number)) as grp_key, COUNT(*) as total_cnt')
            ->groupBy(DB::raw('LOWER(TRIM(tax_invoice_number))'))
            ->pluck('total_cnt', 'grp_key')
            ->map(fn ($v): int => (int) $v)
            ->all();
    }

    /**
     * @param  array<int, string>  $keys
     * @return array<string, int>
     */
    private function bupotTotalCountsByKey(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $counts = [];

        $structured = DB::table('vendor_tax_deduction_detail as vtdd')
            ->join('vendor_tax_deduction as vtd', function (JoinClause $join): void {
                $join->on('vtd.code', '=', 'vtdd.vendorTaxDeductionCode')
                    ->whereNull('vtd.deleted_at');
            })
            ->join('vendor_payment as vp', function (JoinClause $join): void {
                $join->on('vp.id', '=', 'vtdd.vendorPaymentId')
                    ->whereNull('vp.deleted_at');
            })
            ->whereNull('vtdd.deleted_at')
            ->whereRaw("TRIM(COALESCE(vtd.withholding_tax_number, '')) <> ''")
            ->whereIn(DB::raw('LOWER(TRIM(vtd.withholding_tax_number))'), $keys)
            ->selectRaw('LOWER(TRIM(vtd.withholding_tax_number)) as grp_key, vp.id as vp_id')
            ->get();

        foreach ($structured as $row) {
            $counts[$row->grp_key][$row->vp_id] = true;
        }

        $legacy = DB::table('vendor_payment as vp')
            ->whereNull('vp.deleted_at')
            ->whereRaw("TRIM(COALESCE(vp.withholding_tax_number, '')) <> ''")
            ->whereIn(DB::raw('LOWER(TRIM(vp.withholding_tax_number))'), $keys)
            ->whereNotExists(function (QueryBuilder $sub): void {
                $sub->select(DB::raw(1))
                    ->from('vendor_tax_deduction_detail as vtdd_chk')
                    ->join('vendor_tax_deduction as vtd_chk', function (JoinClause $join): void {
                        $join->on('vtd_chk.code', '=', 'vtdd_chk.vendorTaxDeductionCode')
                            ->whereNull('vtd_chk.deleted_at');
                    })
                    ->whereColumn('vtdd_chk.vendorPaymentId', 'vp.id')
                    ->whereNull('vtdd_chk.deleted_at');
            })
            ->selectRaw('LOWER(TRIM(vp.withholding_tax_number)) as grp_key, vp.id as vp_id')
            ->get();

        foreach ($legacy as $row) {
            $counts[$row->grp_key][$row->vp_id] = true;
        }

        return array_map(fn (array $set): int => count($set), $counts);
    }

    /**
     * @param  Collection<int, object>  $groups
     * @return Collection<int, object>
     */
    private function applyFileStatusFilter(Collection $groups, ?string $fileStatus): Collection
    {
        return match ($fileStatus) {
            'has_file' => $groups->where('has_file', true)->values(),
            'no_file' => $groups->where('has_file', false)->values(),
            default => $groups,
        };
    }

    /**
     * Pencarian global multi-term (AND antar kata) yang aman untuk semua kolom & nomor nota di dalam grup.
     *
     * @param  Collection<int, object>  $groups
     * @return Collection<int, object>
     */
    private function applySearch(Collection $groups, ?string $search, string $tab): Collection
    {
        $search = trim((string) $search);
        if ($search === '') {
            return $groups;
        }

        $tokens = preg_split('/\s+/', mb_strtolower($search)) ?: [];
        $tokens = array_values(array_filter($tokens, fn (string $t): bool => $t !== ''));
        if ($tokens === []) {
            return $groups;
        }

        return $groups->filter(function (object $group) use ($tokens, $tab): bool {
            $parts = [
                $group->number,
                $group->vendor_names,
                $group->npwps,
                $group->date_range,
                (string) $group->nota_count,
                implode(' ', $group->nota_numbers),
                // Label status terpisah ketat: "ada file" hanya untuk has_file=true, "belum upload" hanya untuk has_file=false.
                $group->file_status_label,
                number_format((float) $group->total_tonase, 2, ',', '.'),
                number_format((float) $group->total_dpp, 0, ',', '.'),
                'rp '.number_format((float) $group->total_dpp, 0, ',', '.'),
            ];

            $rawNumbers = [
                (string) $group->nota_count,
                (string) (int) round((float) $group->total_dpp),
                number_format((float) $group->total_tonase, 2, '.', ''),
            ];

            if ($tab !== 'faktur') {
                $parts[] = number_format((float) $group->total_pph, 0, ',', '.');
                $rawNumbers[] = (string) (int) round((float) $group->total_pph);
                if (! empty($group->has_legacy)) {
                    $parts[] = 'legacy';
                }
            }

            if ($group->is_multi_party) {
                $parts[] = 'multi vendor';
            }
            if ($group->is_multi_file) {
                $parts[] = 'multi file';
            }

            foreach ($group->files as $file) {
                $parts[] = $file['file_name'];
            }

            $haystack = mb_strtolower(implode(' ', $parts));
            $numberHaystack = implode(' ', $rawNumbers);

            foreach ($tokens as $token) {
                if (str_contains($haystack, $token)) {
                    continue;
                }

                if (preg_match('/^[\d.,]+$/', $token) === 1) {
                    $digits = preg_replace('/\D/', '', $token) ?? '';
                    if ($digits !== '' && str_contains($numberHaystack, $digits)) {
                        continue;
                    }
                }

                return false;
            }

            return true;
        })->values();
    }

    /**
     * @param  Collection<int, object>  $groups
     * @return Collection<int, object>
     */
    private function sortGroups(Collection $groups): Collection
    {
        return $groups->sort(function (object $a, object $b): int {
            $dateA = $a->max_date ?? '';
            $dateB = $b->max_date ?? '';
            if ($dateA !== $dateB) {
                return strcmp($dateB, $dateA);
            }

            return strcmp((string) $a->number, (string) $b->number);
        })->values();
    }

    private function latestPaymentSubquery(): QueryBuilder
    {
        return DB::table('vendor_payment_history')
            ->select([
                'vendor_payment_id',
                DB::raw('MAX(payment_date) as lastPaymentDate'),
            ])
            ->whereNull('deleted_at')
            ->groupBy('vendor_payment_id');
    }

    /**
     * @param  array{fleetCompanyCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     */
    private function hasPreGroupFilters(array $filters): bool
    {
        return ! empty($filters['fleetCompanyCode'])
            || ! empty($filters['startDate'])
            || ! empty($filters['endDate']);
    }

    private function normalizeNumberKey(string $number): string
    {
        return mb_strtolower(trim($number));
    }

    private function formatDateRange(?string $minDate, ?string $maxDate): string
    {
        if (! $minDate && ! $maxDate) {
            return '-';
        }

        $min = $minDate ? Carbon::parse($minDate)->format('d-m-Y') : null;
        $max = $maxDate ? Carbon::parse($maxDate)->format('d-m-Y') : null;

        if ($min && $max && $min !== $max) {
            return $min.' s/d '.$max;
        }

        return $min ?: ($max ?: '-');
    }

    private function stripItems(object $group): object
    {
        $clone = clone $group;
        unset($clone->items);

        return $clone;
    }
}
