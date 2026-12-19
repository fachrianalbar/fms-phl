<?php

namespace App\Services\Report;

use App\Http\Controllers\Report\FactoryTaxController;
use App\Models\Finance\Invoice;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class FactoryTaxReportService
{
    /**
     * Daftar grup tab Faktur Pajak (tanpa array detail item di payload DataTables).
     *
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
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
     * Daftar grup tab Faktur Pajak lengkap dengan rincian invoice untuk Export Excel/PDF.
     *
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    public function fakturGroupsWithDetails(array $filters): Collection
    {
        $groups = $this->buildFakturData($filters);

        return $this->applyFileStatusFilter($groups, $filters['fileStatus'] ?? null)->values();
    }

    /**
     * Rincian satu grup Faktur Pajak untuk expandable child row.
     *
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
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
                'invoice_count' => $group->invoice_count,
                'tonase' => $group->total_tonase,
                'dpp' => $group->total_dpp,
                'dpp_lain' => $group->total_dpp_lain,
                'ppn' => $group->total_ppn,
            ],
            'files' => $group->files,
            'out_of_filter_count' => $group->out_of_filter_count,
        ];
    }

    /**
     * Daftar grup tab Bukti Potong (tanpa array detail item di payload DataTables).
     *
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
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
     * Daftar grup tab Bukti Potong lengkap dengan rincian invoice untuk Export Excel/PDF.
     *
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    public function bupotGroupsWithDetails(array $filters): Collection
    {
        $groups = $this->buildBupotData($filters);

        return $this->applyFileStatusFilter($groups, $filters['fileStatus'] ?? null)->values();
    }

    /**
     * Rincian satu grup Bukti Potong untuk expandable child row.
     *
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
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
                'invoice_count' => $group->invoice_count,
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
            'item_count' => (int) $groups->sum('invoice_count'),
            'total_tonase' => round((float) $groups->sum('total_tonase'), 2),
            'total_dpp' => round((float) $groups->sum('total_dpp'), 2),
            'with_file_count' => $withFile,
            'without_file_count' => $groupCount - $withFile,
        ];

        if ($tab === 'faktur') {
            $stats['total_dpp_lain'] = round((float) $groups->sum('total_dpp_lain'), 2);
            $stats['total_ppn'] = round((float) $groups->sum('total_ppn'), 2);
        } else {
            $stats['total_pph'] = round((float) $groups->sum('total_pph'), 2);
        }

        return $stats;
    }

    /**
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    private function buildFakturData(array $filters, ?string $onlyKey = null): Collection
    {
        $orderAggSub = $this->orderAggSubquery();
        $paymentAggSub = $this->paymentAggSubquery();

        $query = Invoice::query()
            ->select([
                'invoice.id',
                'invoice.code',
                'invoice.invoiceDate',
                'invoice.customerCode',
                'customer.npwp',
                'customer.name as customerName',
                'inv_ord.minOrderDate',
                'inv_ord.maxOrderDate',
                'inv_ord.materials',
                DB::raw(FactoryTaxController::ADDRESS_EXPR.' as customerAddress'),
                'invoice.invoiceNumber',
                DB::raw('COALESCE(inv_ord.tonase, 0) as tonase'),
                DB::raw('COALESCE(inv_ord.oa, 0) as oa'),
                DB::raw(FactoryTaxController::DPP_EXPR.' as dpp'),
                'invoice.tax_invoice_number',
                'invoice.tax_invoice_file_name',
                'inv_pay.lastPaymentDate',
            ])
            ->leftJoin('customer', function (JoinClause $join): void {
                $join->on('customer.code', '=', 'invoice.customerCode')
                    ->whereNull('customer.deleted_at');
            })
            ->leftJoinSub($orderAggSub, 'inv_ord', 'inv_ord.invoiceCode', '=', 'invoice.code')
            ->leftJoinSub($paymentAggSub, 'inv_pay', 'inv_pay.invoiceCode', '=', 'invoice.code')
            ->whereNull('invoice.deleted_at')
            ->whereRaw("TRIM(COALESCE(invoice.tax_invoice_number, '')) <> ''");

        if ($onlyKey !== null) {
            $query->whereRaw('LOWER(TRIM(invoice.tax_invoice_number)) = ?', [$onlyKey]);
        }

        if (! empty($filters['customerCode'])) {
            $query->where('invoice.customerCode', $filters['customerCode']);
        }
        if (! empty($filters['startDate'])) {
            $query->whereDate('invoice.invoiceDate', '>=', $filters['startDate']);
        }
        if (! empty($filters['endDate'])) {
            $query->whereDate('invoice.invoiceDate', '<=', $filters['endDate']);
        }

        $rows = $query
            ->orderByDesc('invoice.invoiceDate')
            ->orderBy('invoice.invoiceNumber')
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
            $dppLain = round($dpp * 11 / 12, 2);
            $ppn = round($dppLain * 0.12, 2);
            $tonase = (float) $row->tonase;
            $oa = (float) $row->oa;
            $invoiceDate = $row->invoiceDate ? Carbon::parse($row->invoiceDate)->format('Y-m-d') : null;
            $invoiceNumber = $row->invoiceNumber ?: ($row->code ?: '-');
            $customerName = $row->customerName ?: '-';
            $customerKey = $row->customerCode ?: $customerName;
            $npwp = trim((string) ($row->npwp ?? ''));
            $hasRowFile = filled($row->tax_invoice_file_name);
            $fileUrl = $hasRowFile ? route('report.factory-tax.faktur-file', $row->id) : null;

            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'group_key' => $key,
                    'tax_invoice_number' => $number,
                    'number' => $number,
                    'customer_keys' => [],
                    'customers' => [],
                    'npwps' => [],
                    'min_date' => null,
                    'max_date' => null,
                    'invoice_count' => 0,
                    'total_tonase' => 0.0,
                    'total_dpp' => 0.0,
                    'total_dpp_lain' => 0.0,
                    'total_ppn' => 0.0,
                    'files_map' => [],
                    'invoice_numbers' => [],
                    'items' => [],
                ];
            }

            $grouped[$key]['customer_keys'][$customerKey] = true;
            $grouped[$key]['customers'][$customerName] = true;
            if ($npwp !== '') {
                $grouped[$key]['npwps'][$npwp] = true;
            }

            if ($invoiceDate !== null) {
                if ($grouped[$key]['min_date'] === null || $invoiceDate < $grouped[$key]['min_date']) {
                    $grouped[$key]['min_date'] = $invoiceDate;
                }
                if ($grouped[$key]['max_date'] === null || $invoiceDate > $grouped[$key]['max_date']) {
                    $grouped[$key]['max_date'] = $invoiceDate;
                }
            }

            $grouped[$key]['invoice_count']++;
            $grouped[$key]['total_tonase'] += $tonase;
            $grouped[$key]['total_dpp'] += $dpp;
            $grouped[$key]['total_dpp_lain'] += $dppLain;
            $grouped[$key]['total_ppn'] += $ppn;
            $grouped[$key]['invoice_numbers'][] = $invoiceNumber;

            if ($hasRowFile) {
                $fileName = (string) $row->tax_invoice_file_name;
                if (! isset($grouped[$key]['files_map'][$fileName])) {
                    $grouped[$key]['files_map'][$fileName] = [
                        'file_name' => $fileName,
                        'url' => $fileUrl,
                        'label' => $invoiceNumber,
                    ];
                }
            }

            $grouped[$key]['items'][] = [
                'invoice_id' => $row->id,
                'invoice_code' => $row->code,
                'invoice_number' => $invoiceNumber,
                'invoice_date' => $invoiceDate ? Carbon::parse($invoiceDate)->format('d-m-Y') : '-',
                'invoice_date_raw' => $invoiceDate,
                'customer_name' => $customerName,
                'npwp' => $npwp !== '' ? $npwp : '-',
                'customer_address' => $row->customerAddress ?: '-',
                'order_date_range' => FactoryTaxController::formatOrderDateRange($row->minOrderDate, $row->maxOrderDate),
                'materials' => $row->materials ?: '-',
                'tonase' => round($tonase, 2),
                'oa' => round($oa, 2),
                'dpp' => round($dpp, 2),
                'dpp_lain' => $dppLain,
                'ppn' => $ppn,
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
            $customerList = array_keys($g['customers']);
            $npwpList = array_keys($g['npwps']);
            $files = array_values($g['files_map']);
            $fileCount = count($files);
            $hasFile = $fileCount > 0;
            $totalInDb = $allCounts[$key] ?? $g['invoice_count'];
            $dateRange = $this->formatDateRange($g['min_date'], $g['max_date']);

            $result->push((object) [
                'group_key' => $g['group_key'],
                'tax_invoice_number' => $g['tax_invoice_number'],
                'number' => $g['number'],
                'customers' => $customerList,
                'customer_names' => implode(', ', $customerList),
                'is_multi_party' => count($g['customer_keys']) > 1,
                'npwps' => $npwpList !== [] ? implode(', ', $npwpList) : '-',
                'min_date' => $g['min_date'],
                'max_date' => $g['max_date'],
                'invoice_date_range' => $dateRange,
                'date_range' => $dateRange,
                'invoice_count' => $g['invoice_count'],
                'total_tonase' => round($g['total_tonase'], 2),
                'total_dpp' => round($g['total_dpp'], 2),
                'total_dpp_lain' => round($g['total_dpp_lain'], 2),
                'total_ppn' => round($g['total_ppn'], 2),
                'files' => $files,
                'file_count' => $fileCount,
                'has_file' => $hasFile,
                'is_multi_file' => $fileCount > 1,
                'file_status_label' => $hasFile ? 'Ada File' : 'Belum Upload',
                'invoice_numbers' => array_values(array_unique($g['invoice_numbers'])),
                'out_of_filter_count' => max(0, $totalInDb - $g['invoice_count']),
                'items' => $g['items'],
            ]);
        }

        return $this->sortGroups($result);
    }

    /**
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     * @return Collection<int, object>
     */
    private function buildBupotData(array $filters, ?string $onlyKey = null): Collection
    {
        $orderAggSub = $this->orderAggSubquery();
        $paymentAggSub = $this->paymentAggSubquery();

        // 1. Sumber terstruktur: header tax_deduction
        $headerQuery = DB::table('tax_deduction as td')
            ->leftJoin('customer as c', function (JoinClause $join): void {
                $join->on('c.code', '=', 'td.customerCode')
                    ->whereNull('c.deleted_at');
            })
            ->whereNull('td.deleted_at')
            ->whereRaw("TRIM(COALESCE(td.withholding_tax_number, '')) <> ''")
            ->select([
                'td.id',
                'td.code',
                'td.customerCode',
                'c.name as headerCustomerName',
                'c.npwp as headerNpwp',
                'td.withholding_tax_number',
                'td.withholding_tax_amount',
                'td.withholding_tax_date',
                'td.file_name',
            ]);

        if ($onlyKey !== null) {
            $headerQuery->whereRaw('LOWER(TRIM(td.withholding_tax_number)) = ?', [$onlyKey]);
        }
        if (! empty($filters['startDate'])) {
            $headerQuery->whereDate('td.withholding_tax_date', '>=', $filters['startDate']);
        }
        if (! empty($filters['endDate'])) {
            $headerQuery->whereDate('td.withholding_tax_date', '<=', $filters['endDate']);
        }

        $headers = $headerQuery->get();
        $headerCodes = $headers->pluck('code')->all();

        // Batch ambil seluruh detail aktif milik header (untuk mendeteksi header-only PPh tanpa N+1).
        $allDetailsByHeader = collect();
        if ($headerCodes !== []) {
            $allDetailsByHeader = DB::table('tax_deduction_detail as tdd')
                ->leftJoin('invoice', function (JoinClause $join): void {
                    $join->on('invoice.code', '=', 'tdd.invoiceCode')
                        ->whereNull('invoice.deleted_at');
                })
                ->leftJoin('customer', function (JoinClause $join): void {
                    $join->on('customer.code', '=', 'invoice.customerCode')
                        ->whereNull('customer.deleted_at');
                })
                ->leftJoinSub($orderAggSub, 'inv_ord', 'inv_ord.invoiceCode', '=', 'invoice.code')
                ->leftJoinSub($paymentAggSub, 'inv_pay', 'inv_pay.invoiceCode', '=', 'invoice.code')
                ->whereNull('tdd.deleted_at')
                ->whereIn('tdd.taxDeductionCode', $headerCodes)
                ->select([
                    'tdd.id as detail_id',
                    'tdd.taxDeductionCode',
                    'tdd.invoiceCode',
                    'tdd.pph_amount as detail_pph_amount',
                    'invoice.id as invoice_id',
                    'invoice.code as invoice_code',
                    'invoice.invoiceNumber',
                    'invoice.invoiceDate',
                    'invoice.customerCode',
                    'invoice.tax_invoice_number',
                    'invoice.tax_invoice_file_name',
                    'customer.name as customerName',
                    'customer.npwp',
                    'inv_ord.minOrderDate',
                    'inv_ord.maxOrderDate',
                    'inv_ord.materials',
                    DB::raw('COALESCE(inv_ord.tonase, 0) as tonase'),
                    DB::raw('COALESCE(inv_ord.oa, 0) as oa'),
                    DB::raw(FactoryTaxController::DPP_EXPR.' as dpp'),
                    'inv_pay.lastPaymentDate',
                ])
                ->orderByDesc('invoice.invoiceDate')
                ->orderBy('invoice.invoiceNumber')
                ->get()
                ->groupBy('taxDeductionCode');
        }

        $grouped = [];
        $ensureGroup = function (string $key, string $number) use (&$grouped): void {
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'group_key' => $key,
                    'withholding_tax_number' => $number,
                    'number' => $number,
                    'customer_keys' => [],
                    'customers' => [],
                    'npwps' => [],
                    'min_date' => null,
                    'max_date' => null,
                    'invoice_seen' => [],
                    'invoice_count' => 0,
                    'total_tonase' => 0.0,
                    'total_dpp' => 0.0,
                    'total_pph' => 0.0,
                    'files_map' => [],
                    'invoice_numbers' => [],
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

        foreach ($headers as $td) {
            $number = trim((string) $td->withholding_tax_number);
            $key = $this->normalizeNumberKey($number);
            if ($key === '') {
                continue;
            }

            $allDetails = $allDetailsByHeader->get($td->code, collect());
            $activeDetails = $allDetails->filter(fn ($d) => $d->invoice_id !== null)->values();
            $hasAnyDetailPph = $allDetails->contains(fn ($d) => $d->detail_pph_amount !== null);
            $isHeaderOnlyPph = ! $hasAnyDetailPph;

            $customerFilter = $filters['customerCode'] ?? null;
            if ($activeDetails->isNotEmpty()) {
                $matchedDetails = $customerFilter
                    ? $activeDetails->filter(fn ($d) => ($d->customerCode ?: $td->customerCode) === $customerFilter)->values()
                    : $activeDetails;

                if ($matchedDetails->isEmpty()) {
                    continue;
                }
            } else {
                if ($customerFilter && $td->customerCode !== $customerFilter) {
                    continue;
                }
                $matchedDetails = collect();
            }

            $ensureGroup($key, $number);
            $bupotDate = $td->withholding_tax_date ? Carbon::parse($td->withholding_tax_date)->format('Y-m-d') : null;
            $updateDateRange($key, $bupotDate);

            $hasHeaderFile = filled($td->file_name);
            $headerFileUrl = $hasHeaderFile ? route('report.tax-deduction.file', $td->id) : null;
            if ($hasHeaderFile) {
                $fileName = (string) $td->file_name;
                if (! isset($grouped[$key]['files_map'][$fileName])) {
                    $grouped[$key]['files_map'][$fileName] = [
                        'file_name' => $fileName,
                        'url' => $headerFileUrl,
                        'label' => $td->code,
                    ];
                }
            }

            // Anti-double-counting: bila semua detail NULL, tambahkan nominal header TEPAT 1 kali.
            if ($isHeaderOnlyPph) {
                $grouped[$key]['total_pph'] += (float) ($td->withholding_tax_amount ?? 0);
                if ($matchedDetails->isNotEmpty()) {
                    $grouped[$key]['has_header_only_pph'] = true;
                }
            }

            if ($matchedDetails->isEmpty()) {
                $customerName = $td->headerCustomerName ?: '-';
                $customerKey = $td->customerCode ?: $customerName;
                $npwp = trim((string) ($td->headerNpwp ?? ''));

                $grouped[$key]['customer_keys'][$customerKey] = true;
                $grouped[$key]['customers'][$customerName] = true;
                if ($npwp !== '') {
                    $grouped[$key]['npwps'][$npwp] = true;
                }

                continue;
            }

            foreach ($matchedDetails as $d) {
                $invoiceCode = (string) $d->invoice_code;
                $invoiceNumber = $d->invoiceNumber ?: $invoiceCode;
                $customerName = $d->customerName ?: ($td->headerCustomerName ?: '-');
                $customerKey = $d->customerCode ?: ($td->customerCode ?: $customerName);
                $npwp = trim((string) ($d->npwp ?? ''));
                $dpp = (float) $d->dpp;
                $tonase = (float) $d->tonase;
                $detailPph = $isHeaderOnlyPph ? null : (float) ($d->detail_pph_amount ?? 0);
                $invoiceDate = $d->invoiceDate ? Carbon::parse($d->invoiceDate)->format('Y-m-d') : null;
                $hasFakturFile = filled($d->tax_invoice_file_name);

                $grouped[$key]['customer_keys'][$customerKey] = true;
                $grouped[$key]['customers'][$customerName] = true;
                if ($npwp !== '') {
                    $grouped[$key]['npwps'][$npwp] = true;
                }

                if (! isset($grouped[$key]['invoice_seen'][$invoiceCode])) {
                    $grouped[$key]['invoice_seen'][$invoiceCode] = true;
                    $grouped[$key]['invoice_count']++;
                    $grouped[$key]['total_tonase'] += $tonase;
                    $grouped[$key]['total_dpp'] += $dpp;
                    $grouped[$key]['invoice_numbers'][] = $invoiceNumber;
                }

                if (! $isHeaderOnlyPph) {
                    $grouped[$key]['total_pph'] += $detailPph;
                }

                $grouped[$key]['items'][] = [
                    'source' => 'deduction',
                    'deduction_code' => $td->code,
                    'invoice_id' => $d->invoice_id,
                    'invoice_code' => $invoiceCode,
                    'invoice_number' => $invoiceNumber,
                    'invoice_date' => $invoiceDate ? Carbon::parse($invoiceDate)->format('d-m-Y') : '-',
                    'withholding_tax_date' => $bupotDate ? Carbon::parse($bupotDate)->format('d-m-Y') : '-',
                    'customer_name' => $customerName,
                    'npwp' => $npwp !== '' ? $npwp : '-',
                    'order_date_range' => FactoryTaxController::formatOrderDateRange($d->minOrderDate, $d->maxOrderDate),
                    'materials' => $d->materials ?: '-',
                    'tax_invoice_number' => $d->tax_invoice_number ?: '-',
                    'tax_invoice_file_url' => $hasFakturFile ? route('report.factory-tax.faktur-file', $d->invoice_id) : null,
                    'tonase' => round($tonase, 2),
                    'dpp' => round($dpp, 2),
                    'pph_amount' => $detailPph !== null ? round($detailPph, 2) : null,
                    'pph_from_header' => $isHeaderOnlyPph,
                    'last_payment_date' => $d->lastPaymentDate ? Carbon::parse($d->lastPaymentDate)->format('d-m-Y') : '-',
                    'file_name' => $hasHeaderFile ? (string) $td->file_name : null,
                    'file_url' => $headerFileUrl,
                ];
            }
        }

        // 2. Sumber legacy: kolom withholding_tax_* di invoice tanpa detail aktif di tax_deduction_detail
        $legacyQuery = Invoice::query()
            ->select([
                'invoice.id',
                'invoice.code',
                'invoice.invoiceDate',
                'invoice.customerCode',
                'invoice.invoiceNumber',
                'invoice.tax_invoice_number',
                'invoice.tax_invoice_file_name',
                'invoice.withholding_tax_number',
                'invoice.withholding_tax_amount',
                'invoice.withholding_tax_date',
                'customer.name as customerName',
                'customer.npwp',
                'inv_ord.minOrderDate',
                'inv_ord.maxOrderDate',
                'inv_ord.materials',
                DB::raw('COALESCE(inv_ord.tonase, 0) as tonase'),
                DB::raw(FactoryTaxController::DPP_EXPR.' as dpp'),
                'inv_pay.lastPaymentDate',
            ])
            ->leftJoin('customer', function (JoinClause $join): void {
                $join->on('customer.code', '=', 'invoice.customerCode')
                    ->whereNull('customer.deleted_at');
            })
            ->leftJoinSub($orderAggSub, 'inv_ord', 'inv_ord.invoiceCode', '=', 'invoice.code')
            ->leftJoinSub($paymentAggSub, 'inv_pay', 'inv_pay.invoiceCode', '=', 'invoice.code')
            ->whereNull('invoice.deleted_at')
            ->whereRaw("TRIM(COALESCE(invoice.withholding_tax_number, '')) <> ''")
            ->whereNotExists(function (QueryBuilder $sub): void {
                $sub->select(DB::raw(1))
                    ->from('tax_deduction_detail as tdd_chk')
                    ->join('tax_deduction as td_chk', function (JoinClause $join): void {
                        $join->on('td_chk.code', '=', 'tdd_chk.taxDeductionCode')
                            ->whereNull('td_chk.deleted_at');
                    })
                    ->whereColumn('tdd_chk.invoiceCode', 'invoice.code')
                    ->whereNull('tdd_chk.deleted_at');
            });

        if ($onlyKey !== null) {
            $legacyQuery->whereRaw('LOWER(TRIM(invoice.withholding_tax_number)) = ?', [$onlyKey]);
        }
        if (! empty($filters['customerCode'])) {
            $legacyQuery->where('invoice.customerCode', $filters['customerCode']);
        }
        if (! empty($filters['startDate'])) {
            $legacyQuery->whereDate('invoice.withholding_tax_date', '>=', $filters['startDate']);
        }
        if (! empty($filters['endDate'])) {
            $legacyQuery->whereDate('invoice.withholding_tax_date', '<=', $filters['endDate']);
        }

        $legacyRows = $legacyQuery
            ->orderByDesc('invoice.withholding_tax_date')
            ->orderBy('invoice.invoiceNumber')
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

            $invoiceCode = (string) $row->code;
            $invoiceNumber = $row->invoiceNumber ?: $invoiceCode;
            $customerName = $row->customerName ?: '-';
            $customerKey = $row->customerCode ?: $customerName;
            $npwp = trim((string) ($row->npwp ?? ''));
            $dpp = (float) $row->dpp;
            $tonase = (float) $row->tonase;
            $pph = (float) ($row->withholding_tax_amount ?? 0);
            $invoiceDate = $row->invoiceDate ? Carbon::parse($row->invoiceDate)->format('Y-m-d') : null;
            $hasFakturFile = filled($row->tax_invoice_file_name);

            $grouped[$key]['has_legacy'] = true;
            $grouped[$key]['customer_keys'][$customerKey] = true;
            $grouped[$key]['customers'][$customerName] = true;
            if ($npwp !== '') {
                $grouped[$key]['npwps'][$npwp] = true;
            }

            if (! isset($grouped[$key]['invoice_seen'][$invoiceCode])) {
                $grouped[$key]['invoice_seen'][$invoiceCode] = true;
                $grouped[$key]['invoice_count']++;
                $grouped[$key]['total_tonase'] += $tonase;
                $grouped[$key]['total_dpp'] += $dpp;
                $grouped[$key]['invoice_numbers'][] = $invoiceNumber;
            }

            $grouped[$key]['total_pph'] += $pph;

            $grouped[$key]['items'][] = [
                'source' => 'legacy',
                'deduction_code' => null,
                'invoice_id' => $row->id,
                'invoice_code' => $invoiceCode,
                'invoice_number' => $invoiceNumber,
                'invoice_date' => $invoiceDate ? Carbon::parse($invoiceDate)->format('d-m-Y') : '-',
                'withholding_tax_date' => $bupotDate ? Carbon::parse($bupotDate)->format('d-m-Y') : '-',
                'customer_name' => $customerName,
                'npwp' => $npwp !== '' ? $npwp : '-',
                'order_date_range' => FactoryTaxController::formatOrderDateRange($row->minOrderDate, $row->maxOrderDate),
                'materials' => $row->materials ?: '-',
                'tax_invoice_number' => $row->tax_invoice_number ?: '-',
                'tax_invoice_file_url' => $hasFakturFile ? route('report.factory-tax.faktur-file', $row->id) : null,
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
            $customerList = array_keys($g['customers']);
            $npwpList = array_keys($g['npwps']);
            $files = array_values($g['files_map']);
            $fileCount = count($files);
            $hasFile = $fileCount > 0;
            $totalInDb = $allCounts[$key] ?? $g['invoice_count'];
            $dateRange = $this->formatDateRange($g['min_date'], $g['max_date']);

            $result->push((object) [
                'group_key' => $g['group_key'],
                'withholding_tax_number' => $g['withholding_tax_number'],
                'number' => $g['number'],
                'customers' => $customerList,
                'customer_names' => implode(', ', $customerList),
                'is_multi_party' => count($g['customer_keys']) > 1,
                'npwps' => $npwpList !== [] ? implode(', ', $npwpList) : '-',
                'min_date' => $g['min_date'],
                'max_date' => $g['max_date'],
                'withholding_tax_date' => $dateRange,
                'date_range' => $dateRange,
                'invoice_count' => $g['invoice_count'],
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
                'invoice_numbers' => array_values(array_unique($g['invoice_numbers'])),
                'out_of_filter_count' => max(0, $totalInDb - $g['invoice_count']),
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

        return DB::table('invoice')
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

        $structured = DB::table('tax_deduction_detail as tdd')
            ->join('tax_deduction as td', function (JoinClause $join): void {
                $join->on('td.code', '=', 'tdd.taxDeductionCode')
                    ->whereNull('td.deleted_at');
            })
            ->join('invoice as i', function (JoinClause $join): void {
                $join->on('i.code', '=', 'tdd.invoiceCode')
                    ->whereNull('i.deleted_at');
            })
            ->whereNull('tdd.deleted_at')
            ->whereRaw("TRIM(COALESCE(td.withholding_tax_number, '')) <> ''")
            ->whereIn(DB::raw('LOWER(TRIM(td.withholding_tax_number))'), $keys)
            ->selectRaw('LOWER(TRIM(td.withholding_tax_number)) as grp_key, i.code as invoice_code')
            ->get();

        foreach ($structured as $row) {
            $counts[$row->grp_key][$row->invoice_code] = true;
        }

        $legacy = DB::table('invoice as i')
            ->whereNull('i.deleted_at')
            ->whereRaw("TRIM(COALESCE(i.withholding_tax_number, '')) <> ''")
            ->whereIn(DB::raw('LOWER(TRIM(i.withholding_tax_number))'), $keys)
            ->whereNotExists(function (QueryBuilder $sub): void {
                $sub->select(DB::raw(1))
                    ->from('tax_deduction_detail as tdd_chk')
                    ->join('tax_deduction as td_chk', function (JoinClause $join): void {
                        $join->on('td_chk.code', '=', 'tdd_chk.taxDeductionCode')
                            ->whereNull('td_chk.deleted_at');
                    })
                    ->whereColumn('tdd_chk.invoiceCode', 'i.code')
                    ->whereNull('tdd_chk.deleted_at');
            })
            ->selectRaw('LOWER(TRIM(i.withholding_tax_number)) as grp_key, i.code as invoice_code')
            ->get();

        foreach ($legacy as $row) {
            $counts[$row->grp_key][$row->invoice_code] = true;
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
     * Pencarian global multi-term (AND antar kata) yang aman untuk semua kolom & nomor invoice di dalam grup.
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
                $group->customer_names,
                $group->npwps,
                $group->date_range,
                (string) $group->invoice_count,
                implode(' ', $group->invoice_numbers),
                // Label status terpisah ketat: "ada file" hanya untuk has_file=true, "belum upload" hanya untuk has_file=false.
                $group->file_status_label,
                number_format((float) $group->total_tonase, 2, ',', '.'),
                number_format((float) $group->total_dpp, 0, ',', '.'),
                'rp '.number_format((float) $group->total_dpp, 0, ',', '.'),
            ];

            $rawNumbers = [
                (string) $group->invoice_count,
                (string) (int) round((float) $group->total_dpp),
                number_format((float) $group->total_tonase, 2, '.', ''),
            ];

            if ($tab === 'faktur') {
                $parts[] = number_format((float) $group->total_dpp_lain, 0, ',', '.');
                $parts[] = number_format((float) $group->total_ppn, 0, ',', '.');
                $parts[] = number_format((float) $group->total_dpp_lain, 2, ',', '.');
                $parts[] = number_format((float) $group->total_ppn, 2, ',', '.');
                $rawNumbers[] = (string) (int) round((float) $group->total_dpp_lain);
                $rawNumbers[] = (string) (int) round((float) $group->total_ppn);
            } else {
                $parts[] = number_format((float) $group->total_pph, 0, ',', '.');
                $rawNumbers[] = (string) (int) round((float) $group->total_pph);
                if (! empty($group->has_legacy)) {
                    $parts[] = 'legacy';
                }
            }

            if ($group->is_multi_party) {
                $parts[] = 'multi pabrik';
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

                // Dukungan pencarian nominal dengan/tanpa pemisah ribuan (mis. "1.500.000" atau "1500000").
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

    private function orderAggSubquery(): QueryBuilder
    {
        return DB::table('invoice_detail as idet')
            ->join('order as o', function (JoinClause $join): void {
                $join->on('o.code', '=', 'idet.orderCode')
                    ->whereNull('o.deleted_at');
            })
            ->leftJoin('material as m', function (JoinClause $join): void {
                $join->on('m.code', '=', 'o.materialCode')
                    ->whereNull('m.deleted_at');
            })
            ->whereNull('idet.deleted_at')
            ->groupBy('idet.invoiceCode')
            ->select([
                'idet.invoiceCode',
                DB::raw('MIN(o.orderDate) as minOrderDate'),
                DB::raw('MAX(o.orderDate) as maxOrderDate'),
                DB::raw("GROUP_CONCAT(DISTINCT m.name ORDER BY m.name SEPARATOR ', ') as materials"),
                DB::raw('COALESCE(SUM(o.qty), 0) as tonase'),
                DB::raw('COALESCE(AVG(NULLIF(o.price, 0)), 0) as oa'),
            ]);
    }

    private function paymentAggSubquery(): QueryBuilder
    {
        return DB::table('invoice_payment')
            ->select([
                'invoiceCode',
                DB::raw('MAX(paymentDate) as lastPaymentDate'),
            ])
            ->whereNull('deleted_at')
            ->groupBy('invoiceCode');
    }

    /**
     * @param  array{customerCode: ?string, fileStatus: ?string, startDate: ?string, endDate: ?string}  $filters
     */
    private function hasPreGroupFilters(array $filters): bool
    {
        return ! empty($filters['customerCode'])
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
