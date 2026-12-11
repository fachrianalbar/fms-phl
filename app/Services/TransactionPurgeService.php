<?php

namespace App\Services;

use App\Models\Finance\Invoice;
use App\Services\Finance\InvoicePaymentTransactionService;
use App\Services\Finance\InvoiceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class TransactionPurgeService
{
    public const DEFAULT_CUTOFF_DATE = '2026-09-01';

    public const MUTATION_TYPE_PURCHASE_OR_LEGACY_INVOICE = 'FTT250306114138';

    public const MUTATION_TYPE_INVOICE_TRANSACTION = 'FTT250306113138';

    public const MUTATION_TYPE_ORDER_PAYMENT = 'FTT250306114178';

    public const MUTATION_TYPE_VENDOR_PAYMENT = 'FTT251208001130';

    public const MUTATION_TYPE_TRANSFER_FUND = 'FTT250405160111';

    public const MUTATION_TYPE_NEW_BALANCE = 'FTT250306114179';

    public const MUTATION_TYPES_EXPENSE = [
        'FTT250403152955',
        'FTT250403153003',
    ];

    /**
     * Modul Pembelian, Maintenance, dan Stok yang DILINDUNGI 100%.
     *
     * @var array<int, string>
     */
    public const PROTECTED_TABLES = [
        'purchase',
        'purchase_detail',
        'purchase_payment_histories',
        'supplier_payment_batch',
        'maintenance',
        'maintenance_detail',
        'maintenance_fifo',
        'maintenance_purchase',
        'stock',
        'stock_transaction',
    ];

    /**
     * Subject type activity_log milik transaksi operasional & finance yang ikut dibersihkan.
     * Log Purchase*, Maintenance*, Stock*, dan Master Data/Konfigurasi tetap dipertahankan.
     *
     * @var array<int, string>
     */
    public const PURGEABLE_ACTIVITY_SUBJECT_TYPES = [
        'App\\Models\\Operational\\Order',
        'App\\Models\\Operational\\OrderCost',
        'App\\Models\\Operational\\OrderMaterial',
        'App\\Models\\Operational\\OrderDriver',
        'App\\Models\\Operational\\OrderDriverSalary',
        'App\\Models\\Operational\\OrderCommission',
        'App\\Models\\Operational\\OrderTracking',
        'App\\Models\\Operational\\CustomerDetailOrder',
        'App\\Models\\Operational\\BonUjt',
        'App\\Models\\Operational\\BonUjtDetail',
        'App\\Models\\OrderDetail',
        'App\\Models\\Finance\\Invoice',
        'App\\Models\\Finance\\InvoiceDetail',
        'App\\Models\\Finance\\InvoicePayment',
        'App\\Models\\Finance\\InvoicePaymentClaim',
        'App\\Models\\Finance\\InvoicePaymentTransaction',
        'App\\Models\\Finance\\OrderPayment',
        'App\\Models\\Finance\\OrderPaymentBatch',
        'App\\Models\\Finance\\OrderPaymentHistory',
        'App\\Models\\Finance\\VendorPayment',
        'App\\Models\\Finance\\VendorPaymentBatch',
        'App\\Models\\Finance\\VendorPaymentHistory',
        'App\\Models\\Finance\\TaxDeduction',
        'App\\Models\\Finance\\TaxDeductionDetail',
        'App\\Models\\Finance\\VendorTaxDeduction',
        'App\\Models\\Finance\\VendorTaxDeductionDetail',
        'App\\Models\\Report\\DriverSalary',
        'App\\Models\\Report\\DriverSalaryDetail',
        'App\\Models\\Report\\CommissionReport',
        'App\\Models\\Report\\CommissionReportDetail',
        'App\\Models\\Bank\\Expense',
        'App\\Models\\Bank\\TransferFund',
        'App\\Models\\Mutation',
    ];

    private const CHUNK_SIZE = 500;

    public function __construct(
        private InvoiceService $invoiceService,
        private InvoicePaymentTransactionService $invoicePaymentTransactionService,
    ) {}

    /**
     * Validasi format tanggal cutoff (YYYY-MM-DD).
     */
    public function normalizeCutoffDate(string $cutoffDate): string
    {
        $cutoffDate = trim($cutoffDate);

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $cutoffDate)) {
            throw new \InvalidArgumentException("Format tanggal batas tidak valid: '{$cutoffDate}'. Gunakan format YYYY-MM-DD.");
        }

        $parsed = Carbon::createFromFormat('Y-m-d', $cutoffDate);
        if (! $parsed || $parsed->format('Y-m-d') !== $cutoffDate) {
            throw new \InvalidArgumentException("Tanggal batas tidak valid: '{$cutoffDate}'.");
        }

        return $cutoffDate;
    }

    /**
     * Snapshot jumlah baris & total nominal modul yang dilindungi (Pembelian, Maintenance, Stok).
     *
     * @return array<string, mixed>
     */
    public function captureProtectedSnapshot(): array
    {
        $tables = [];

        foreach (self::PROTECTED_TABLES as $table) {
            $tables[$table] = Schema::hasTable($table)
                ? DB::table($table)->count()
                : 0;
        }

        $purchaseMutations = DB::table('mutation')
            ->where('transactionTypeCode', self::MUTATION_TYPE_PURCHASE_OR_LEGACY_INVOICE)
            ->where('type', 'Out')
            ->selectRaw('COUNT(*) as total_rows, COALESCE(SUM(nominal), 0) as total_nominal')
            ->first();

        return [
            'tables' => $tables,
            'purchase_mutations_count' => (int) ($purchaseMutations->total_rows ?? 0),
            'purchase_mutations_nominal' => round((float) ($purchaseMutations->total_nominal ?? 0), 2),
        ];
    }

    /**
     * Analisis read-only untuk memetakan seluruh baris yang akan dihapus, direkalkulasi, dan dilindungi.
     *
     * @return array<string, mixed>
     */
    public function analyze(string $cutoffDate = self::DEFAULT_CUTOFF_DATE): array
    {
        $cutoffDate = $this->normalizeCutoffDate($cutoffDate);
        $cutoffDateTime = $cutoffDate.' 00:00:00';

        // 1. Order target (< cutoff) vs surviving (>= cutoff)
        $allOrders = DB::table('order')->get(['id', 'code', 'orderDate']);
        $deleteOrderIds = [];
        $deleteOrderCodes = [];
        $survivingOrderCodeSet = [];

        foreach ($allOrders as $ord) {
            if ($ord->orderDate !== null && (string) $ord->orderDate < $cutoffDate) {
                $deleteOrderIds[] = $ord->id;
                if ($ord->code !== null) {
                    $deleteOrderCodes[] = $ord->code;
                }
            } elseif ($ord->code !== null) {
                $survivingOrderCodeSet[$ord->code] = true;
            }
        }

        $deleteOrderIds = array_values(array_unique($deleteOrderIds));
        $deleteOrderCodes = array_values(array_unique($deleteOrderCodes));
        $deleteOrderCodeSet = array_fill_keys($deleteOrderCodes, true);

        // 2. Anak langsung order
        $deleteOrderCostIds = $this->pluckInChunks('order_cost', 'orderCode', $deleteOrderCodes, 'id');
        $deleteOrderMaterialIds = $this->pluckInChunks('order_material', 'orderCode', $deleteOrderCodes, 'id');
        $deleteOrderDriverIds = $this->pluckInChunks('order_driver', 'orderCode', $deleteOrderCodes, 'id');
        $deleteCustomerDetailOrderIds = $this->pluckInChunks('customer_detail_order', 'orderCode', $deleteOrderCodes, 'id');
        $deleteOrderDetailIds = $this->pluckInChunks('order_detail', 'order_id', $deleteOrderIds, 'id');
        $deleteOrderLogIds = $this->pluckByColumnIfTableExists('order_log', 'created_at', '<', $cutoffDateTime, 'id');
        $deleteOrderTaxIds = $this->pluckInChunks('order_tax', 'orderCode', $deleteOrderCodes, 'id');
        $deleteOrderTrackingIds = $this->pluckInChunks('order_tracking', 'orderCode', $deleteOrderCodes, 'id');
        $deleteOrderTrackingBackupIds = $this->pluckInChunks('order_tracking_backup', 'orderCode', $deleteOrderCodes, 'id');

        // 3. Bon UJT
        $deleteBonUjtIds = DB::table('bon_ujt')
            ->where('date', '<', $cutoffDate)
            ->pluck('id')
            ->all();
        $deleteBonUjtCodes = DB::table('bon_ujt')
            ->where('date', '<', $cutoffDate)
            ->pluck('code')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $bonDetailByOrderIds = $this->pluckInChunks('bon_ujt_detail', 'orderCode', $deleteOrderCodes, 'id');
        $bonDetailByParentIds = $this->pluckInChunks('bon_ujt_detail', 'bonUjtCode', $deleteBonUjtCodes, 'id');
        $deleteBonUjtDetailIds = array_values(array_unique(array_merge($bonDetailByOrderIds, $bonDetailByParentIds)));

        $affectedBonCodes = $this->pluckInChunks('bon_ujt_detail', 'id', $deleteBonUjtDetailIds, 'bonUjtCode');
        $deleteBonDetailSet = array_fill_keys($deleteBonUjtDetailIds, true);
        foreach (array_diff($affectedBonCodes, $deleteBonUjtCodes) as $bonCode) {
            $remaining = DB::table('bon_ujt_detail')
                ->where('bonUjtCode', $bonCode)
                ->pluck('id')
                ->filter(fn ($id) => ! isset($deleteBonDetailSet[$id]))
                ->count();
            if ($remaining === 0) {
                $deleteBonUjtCodes[] = $bonCode;
                $extraIds = DB::table('bon_ujt')->where('code', $bonCode)->pluck('id')->all();
                $deleteBonUjtIds = array_values(array_unique(array_merge($deleteBonUjtIds, $extraIds)));
            }
        }

        // 4. Driver Salary & Order Driver Salary
        $driverSalariesToDelete = DB::table('driver_salary')
            ->where('endDate', '<', $cutoffDate)
            ->get(['id', 'code']);

        $deleteDriverSalaryIds = $driverSalariesToDelete->pluck('id')->filter()->unique()->values()->all();
        $deleteDriverSalaryCodes = $driverSalariesToDelete->pluck('code')->filter()->unique()->values()->all();

        $odsByOrder = $this->pluckInChunks('order_driver_salary', 'order_id', $deleteOrderIds, 'id');
        $odsBySalary = $this->pluckInChunks('order_driver_salary', 'driver_salary_id', $deleteDriverSalaryIds, 'id');
        $deleteOrderDriverSalaryIds = array_values(array_unique(array_merge($odsByOrder, $odsBySalary)));
        $deleteDriverSalaryDetailIds = $this->pluckInChunks('driver_salary_detail', 'driverSalaryCode', $deleteDriverSalaryCodes, 'id');

        // 5. Commission & Commission Report
        $deleteOrderCommissionIds = $this->pluckInChunks('order_commission', 'order_id', $deleteOrderIds, 'id');
        $commReportsToDelete = DB::table('commission_report')
            ->where('endDate', '<', $cutoffDate)
            ->get(['id', 'code']);
        $deleteCommissionReportIds = $commReportsToDelete->pluck('id')->filter()->unique()->values()->all();
        $deleteCommissionReportCodes = $commReportsToDelete->pluck('code')->filter()->unique()->values()->all();

        $affectedCommReportIds = $this->pluckInChunks('order_commission', 'id', $deleteOrderCommissionIds, 'commission_report_id');
        $deleteOrderCommSet = array_fill_keys($deleteOrderCommissionIds, true);
        foreach (array_diff(array_filter($affectedCommReportIds), $deleteCommissionReportIds) as $reportId) {
            $remaining = DB::table('order_commission')
                ->where('commission_report_id', $reportId)
                ->pluck('id')
                ->filter(fn ($id) => ! isset($deleteOrderCommSet[$id]))
                ->count();
            if ($remaining === 0) {
                $deleteCommissionReportIds[] = $reportId;
                $code = DB::table('commission_report')->where('id', $reportId)->value('code');
                if ($code) {
                    $deleteCommissionReportCodes[] = $code;
                }
            }
        }
        $deleteCommissionReportCodes = array_values(array_unique($deleteCommissionReportCodes));
        $deleteCommissionReportDetailIds = $this->pluckInChunks('commission_report_detail', 'commissionReportCode', $deleteCommissionReportCodes, 'id');

        // 6. Invoice & Invoice Detail (termasuk deteksi invoice >= cutoff yang 100% order lama vs campuran)
        $allInvoices = DB::table('invoice')->get(['id', 'code', 'invoiceNumber', 'invoiceDate']);
        $deleteInvoiceCodes = [];
        $survivingInvoiceCodeSet = [];

        foreach ($allInvoices as $inv) {
            if ($inv->invoiceDate !== null && (string) $inv->invoiceDate < $cutoffDate) {
                $deleteInvoiceCodes[] = $inv->code;
            } else {
                $survivingInvoiceCodeSet[$inv->code] = true;
            }
        }

        $deleteInvoiceCodes = array_values(array_unique(array_filter($deleteInvoiceCodes)));
        $deleteInvoiceCodeSet = array_fill_keys($deleteInvoiceCodes, true);

        $detailsOfOldOrders = $this->getRowsInChunks('invoice_detail', 'orderCode', $deleteOrderCodes, ['id', 'invoiceCode', 'orderCode']);
        $candidatePostCutoffInvoiceCodes = collect($detailsOfOldOrders)
            ->pluck('invoiceCode')
            ->filter(fn ($code) => $code && ! isset($deleteInvoiceCodeSet[$code]))
            ->unique()
            ->values()
            ->all();

        $mixedInvoiceCodes = [];
        $emptyPostCutoffInvoiceCodes = [];

        if (! empty($candidatePostCutoffInvoiceCodes)) {
            $allDetailsOfCandidates = $this->getRowsInChunks(
                'invoice_detail',
                'invoiceCode',
                $candidatePostCutoffInvoiceCodes,
                ['id', 'invoiceCode', 'orderCode', 'deleted_at']
            );

            $detailsByInvoice = collect($allDetailsOfCandidates)->groupBy('invoiceCode');

            foreach ($candidatePostCutoffInvoiceCodes as $invCode) {
                $rows = $detailsByInvoice->get($invCode, collect());
                $hasSurvivingOrder = $rows->contains(
                    fn ($row) => $row->deleted_at === null && ! isset($deleteOrderCodeSet[$row->orderCode])
                );

                if ($hasSurvivingOrder) {
                    $mixedInvoiceCodes[] = $invCode;
                } else {
                    $emptyPostCutoffInvoiceCodes[] = $invCode;
                    $deleteInvoiceCodes[] = $invCode;
                    $deleteInvoiceCodeSet[$invCode] = true;
                    unset($survivingInvoiceCodeSet[$invCode]);
                }
            }
        }

        $deleteInvoiceCodes = array_values(array_unique($deleteInvoiceCodes));
        $deleteInvoiceIds = $this->pluckInChunks('invoice', 'code', $deleteInvoiceCodes, 'id');

        $detailIdsByDeletedInvoices = $this->pluckInChunks('invoice_detail', 'invoiceCode', $deleteInvoiceCodes, 'id');
        $detailIdsByOldOrders = collect($detailsOfOldOrders)->pluck('id')->filter()->unique()->values()->all();
        $deleteInvoiceDetailIds = array_values(array_unique(array_merge($detailIdsByDeletedInvoices, $detailIdsByOldOrders)));

        // 7. Invoice Payment, Claim & Invoice Payment Transaction
        $paymentsOfDeletedInvoices = $this->getRowsInChunks(
            'invoice_payment',
            'invoiceCode',
            $deleteInvoiceCodes,
            ['id', 'code', 'invoiceCode', 'transactionCode', 'amount', 'userBankCode', 'paymentDate', 'deleted_at']
        );
        // Hanya hapus payment < cutoff yang orphan (tidak terikat ke invoice >= cutoff yang bertahan)
        $orphanOldPayments = DB::table('invoice_payment')
            ->where('paymentDate', '<', $cutoffDate)
            ->get(['id', 'code', 'invoiceCode', 'transactionCode', 'amount', 'userBankCode', 'paymentDate', 'deleted_at'])
            ->filter(fn ($row) => ! isset($survivingInvoiceCodeSet[$row->invoiceCode]))
            ->all();

        $deleteInvoicePaymentRows = collect($paymentsOfDeletedInvoices)
            ->merge($orphanOldPayments)
            ->unique('id')
            ->values();

        $deleteInvoicePaymentIds = $deleteInvoicePaymentRows->pluck('id')->all();
        $deleteInvoicePaymentIdSet = array_fill_keys($deleteInvoicePaymentIds, true);

        $claimsOfDeletedInvoices = $this->getRowsInChunks(
            'invoice_payment_claim',
            'invoiceCode',
            $deleteInvoiceCodes,
            ['id', 'code', 'invoiceCode', 'transactionCode', 'amount']
        );
        $deleteInvoiceClaimIds = collect($claimsOfDeletedInvoices)->pluck('id')->unique()->values()->all();
        $deleteInvoiceClaimIdSet = array_fill_keys($deleteInvoiceClaimIds, true);

        $mixedInvoicePaymentRows = $this->getRowsInChunks(
            'invoice_payment',
            'invoiceCode',
            $mixedInvoiceCodes,
            ['id', 'code', 'invoiceCode', 'transactionCode', 'amount', 'userBankCode', 'paymentDate', 'deleted_at']
        );
        $mixedInvoiceClaimRows = $this->getRowsInChunks(
            'invoice_payment_claim',
            'invoiceCode',
            $mixedInvoiceCodes,
            ['id', 'code', 'invoiceCode', 'transactionCode', 'amount']
        );

        $txCodesFromDeleted = $deleteInvoicePaymentRows->pluck('transactionCode')
            ->merge(collect($claimsOfDeletedInvoices)->pluck('transactionCode'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $txCodesFromMixedInvoices = collect($mixedInvoicePaymentRows)->pluck('transactionCode')
            ->merge(collect($mixedInvoiceClaimRows)->pluck('transactionCode'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $oldTxCodes = DB::table('invoice_payment_transaction')
            ->where('paymentDate', '<', $cutoffDate)
            ->pluck('code')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $allImpactedTxCodes = array_values(array_unique(array_merge($txCodesFromDeleted, $txCodesFromMixedInvoices, $oldTxCodes)));
        $deleteInvoiceTxCodes = [];
        $recalcInvoiceTxCodes = [];

        if (! empty($allImpactedTxCodes)) {
            $allPaymentsInImpactedTx = collect($this->getRowsInChunks(
                'invoice_payment',
                'transactionCode',
                $allImpactedTxCodes,
                ['id', 'transactionCode', 'invoiceCode', 'deleted_at']
            ))->groupBy('transactionCode');

            $allClaimsInImpactedTx = collect($this->getRowsInChunks(
                'invoice_payment_claim',
                'transactionCode',
                $allImpactedTxCodes,
                ['id', 'transactionCode', 'invoiceCode', 'deleted_at']
            ))->groupBy('transactionCode');

            foreach ($allImpactedTxCodes as $txCode) {
                $survivingPayments = $allPaymentsInImpactedTx->get($txCode, collect())
                    ->filter(fn ($row) => $row->deleted_at === null && ! isset($deleteInvoicePaymentIdSet[$row->id]));
                $survivingClaims = $allClaimsInImpactedTx->get($txCode, collect())
                    ->filter(fn ($row) => $row->deleted_at === null && ! isset($deleteInvoiceClaimIdSet[$row->id]));

                if ($survivingPayments->isEmpty() && $survivingClaims->isEmpty()) {
                    $deleteInvoiceTxCodes[] = $txCode;
                } else {
                    $recalcInvoiceTxCodes[] = $txCode;
                }
            }
        }

        $deleteInvoiceTxIds = $this->pluckInChunks('invoice_payment_transaction', 'code', $deleteInvoiceTxCodes, 'id');

        // 8. Tax Deduction (Customer PPh)
        $deleteTaxDeductionDetailIds = $this->pluckInChunks('tax_deduction_detail', 'invoiceCode', $deleteInvoiceCodes, 'id');
        $deleteTaxDeductionCodes = DB::table('tax_deduction')
            ->where('withholding_tax_date', '<', $cutoffDate)
            ->pluck('code')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $extraTaxDetails = $this->pluckInChunks('tax_deduction_detail', 'taxDeductionCode', $deleteTaxDeductionCodes, 'id');
        $deleteTaxDeductionDetailIds = array_values(array_unique(array_merge($deleteTaxDeductionDetailIds, $extraTaxDetails)));

        $affectedTaxCodes = $this->pluckInChunks('tax_deduction_detail', 'id', $deleteTaxDeductionDetailIds, 'taxDeductionCode');
        $deleteTaxDetailSet = array_fill_keys($deleteTaxDeductionDetailIds, true);
        $recalcTaxDeductionCodes = [];
        foreach (array_diff(array_filter($affectedTaxCodes), $deleteTaxDeductionCodes) as $taxCode) {
            $remaining = DB::table('tax_deduction_detail')
                ->where('taxDeductionCode', $taxCode)
                ->pluck('id')
                ->filter(fn ($id) => ! isset($deleteTaxDetailSet[$id]))
                ->count();
            if ($remaining === 0) {
                $deleteTaxDeductionCodes[] = $taxCode;
            } else {
                $recalcTaxDeductionCodes[] = $taxCode;
            }
        }
        $deleteTaxDeductionIds = $this->pluckInChunks('tax_deduction', 'code', $deleteTaxDeductionCodes, 'id');

        // 9. Direct Payment (order_payment, order_payment_history, order_payment_batch)
        $deleteOrderPaymentIds = $this->pluckInChunks('order_payment', 'orderCode', $deleteOrderCodes, 'id');
        $ophByOrder = $this->getRowsInChunks('order_payment_history', 'orderCode', $deleteOrderCodes, ['id', 'code', 'orderCode', 'batch_code']);
        // Hanya hapus history < cutoff bila tidak terikat ke order >= cutoff yang bertahan
        $ophByDateOrphan = DB::table('order_payment_history')
            ->where('date', '<', $cutoffDate)
            ->get(['id', 'code', 'orderCode', 'batch_code'])
            ->filter(fn ($row) => ! isset($survivingOrderCodeSet[$row->orderCode]))
            ->all();

        $deleteOphRows = collect($ophByOrder)->merge($ophByDateOrphan)->unique('id')->values();
        $deleteOrderPaymentHistoryIds = $deleteOphRows->pluck('id')->all();
        $deleteOrderPaymentHistoryCodes = $deleteOphRows->pluck('code')->filter()->unique()->values()->all();
        $deleteOphIdSet = array_fill_keys($deleteOrderPaymentHistoryIds, true);

        $oldOpBatchCodes = DB::table('order_payment_batch')
            ->where('payment_date', '<', $cutoffDate)
            ->pluck('code')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $impactedOpBatchCodes = array_values(array_unique(array_merge(
            $deleteOphRows->pluck('batch_code')->filter()->unique()->values()->all(),
            $oldOpBatchCodes
        )));

        $deleteOrderPaymentBatchCodes = [];
        $recalcOrderPaymentBatchCodes = [];

        if (! empty($impactedOpBatchCodes)) {
            $allOphInBatches = collect($this->getRowsInChunks(
                'order_payment_history',
                'batch_code',
                $impactedOpBatchCodes,
                ['id', 'batch_code']
            ))->groupBy('batch_code');

            foreach ($impactedOpBatchCodes as $batchCode) {
                $remaining = $allOphInBatches->get($batchCode, collect())
                    ->filter(fn ($row) => ! isset($deleteOphIdSet[$row->id]))
                    ->count();
                if ($remaining === 0) {
                    $deleteOrderPaymentBatchCodes[] = $batchCode;
                } else {
                    $recalcOrderPaymentBatchCodes[] = $batchCode;
                }
            }
        }
        $deleteOrderPaymentBatchIds = $this->pluckInChunks('order_payment_batch', 'code', $deleteOrderPaymentBatchCodes, 'id');

        // 10. Vendor Payment (hanya hapus milik order < cutoff atau orphan < cutoff; lindungi typo tanggal pada order >= cutoff)
        $vpByOrder = $this->getRowsInChunks('vendor_payment', 'orderCode', $deleteOrderCodes, ['id', 'code', 'orderCode']);
        $vpByDateOrphan = DB::table('vendor_payment')
            ->where('date', '<', $cutoffDate)
            ->get(['id', 'code', 'orderCode'])
            ->filter(fn ($row) => ! isset($survivingOrderCodeSet[$row->orderCode]))
            ->all();
        $deleteVpRows = collect($vpByOrder)->merge($vpByDateOrphan)->unique('id')->values();
        $deleteVendorPaymentIds = $deleteVpRows->pluck('id')->all();

        $survivingVpIds = array_fill_keys(
            array_diff(DB::table('vendor_payment')->pluck('id')->all(), $deleteVendorPaymentIds),
            true
        );

        $vphByVp = $this->getRowsInChunks('vendor_payment_history', 'vendor_payment_id', $deleteVendorPaymentIds, ['id', 'vendor_payment_id', 'batch_code']);
        $vphByDateOrphan = DB::table('vendor_payment_history')
            ->where('payment_date', '<', $cutoffDate)
            ->get(['id', 'vendor_payment_id', 'batch_code'])
            ->filter(fn ($row) => ! isset($survivingVpIds[$row->vendor_payment_id]))
            ->all();
        $deleteVphRows = collect($vphByVp)->merge($vphByDateOrphan)->unique('id')->values();
        $deleteVendorPaymentHistoryIds = $deleteVphRows->pluck('id')->all();
        $deleteVphIdSet = array_fill_keys($deleteVendorPaymentHistoryIds, true);

        $oldVpBatchCodes = DB::table('vendor_payment_batch')
            ->where('payment_date', '<', $cutoffDate)
            ->pluck('code')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $impactedVpBatchCodes = array_values(array_unique(array_merge(
            $deleteVphRows->pluck('batch_code')->filter()->unique()->values()->all(),
            $oldVpBatchCodes
        )));

        $deleteVendorPaymentBatchCodes = [];
        $recalcVendorPaymentBatchCodes = [];

        if (! empty($impactedVpBatchCodes)) {
            $allVphInBatches = collect($this->getRowsInChunks(
                'vendor_payment_history',
                'batch_code',
                $impactedVpBatchCodes,
                ['id', 'batch_code', 'deleted_at']
            ))->groupBy('batch_code');

            foreach ($impactedVpBatchCodes as $batchCode) {
                $batchRows = $allVphInBatches->get($batchCode, collect());
                $remaining = $batchRows
                    ->filter(fn ($row) => $row->deleted_at === null && ! isset($deleteVphIdSet[$row->id]))
                    ->count();
                if ($remaining === 0) {
                    $deleteVendorPaymentBatchCodes[] = $batchCode;
                } elseif ($batchRows->contains(fn ($row) => isset($deleteVphIdSet[$row->id]))) {
                    $recalcVendorPaymentBatchCodes[] = $batchCode;
                }
            }
        }
        $deleteVendorPaymentBatchIds = $this->pluckInChunks('vendor_payment_batch', 'code', $deleteVendorPaymentBatchCodes, 'id');

        // Vendor Tax Deduction
        $deleteVendorTaxDetailIds = $this->pluckInChunks('vendor_tax_deduction_detail', 'vendorPaymentId', $deleteVendorPaymentIds, 'id');
        $deleteVendorTaxCodes = DB::table('vendor_tax_deduction')
            ->where('withholding_tax_date', '<', $cutoffDate)
            ->pluck('code')
            ->filter()
            ->unique()
            ->values()
            ->all();
        $extraVendorTaxDetails = $this->pluckInChunks('vendor_tax_deduction_detail', 'vendorTaxDeductionCode', $deleteVendorTaxCodes, 'id');
        $deleteVendorTaxDetailIds = array_values(array_unique(array_merge($deleteVendorTaxDetailIds, $extraVendorTaxDetails)));

        $affectedVendorTaxCodes = $this->pluckInChunks('vendor_tax_deduction_detail', 'id', $deleteVendorTaxDetailIds, 'vendorTaxDeductionCode');
        $deleteVendorTaxDetailSet = array_fill_keys($deleteVendorTaxDetailIds, true);
        $recalcVendorTaxCodes = [];
        foreach (array_diff(array_filter($affectedVendorTaxCodes), $deleteVendorTaxCodes) as $vTaxCode) {
            $remaining = DB::table('vendor_tax_deduction_detail')
                ->where('vendorTaxDeductionCode', $vTaxCode)
                ->pluck('id')
                ->filter(fn ($id) => ! isset($deleteVendorTaxDetailSet[$id]))
                ->count();
            if ($remaining === 0) {
                $deleteVendorTaxCodes[] = $vTaxCode;
            } else {
                $recalcVendorTaxCodes[] = $vTaxCode;
            }
        }
        $deleteVendorTaxIds = $this->pluckInChunks('vendor_tax_deduction', 'code', $deleteVendorTaxCodes, 'id');

        // 11. Bank Mutation, Expense, Transfer Fund, Cash Old
        $mutationAnalysis = $this->analyzeMutations(
            cutoffDateTime: $cutoffDateTime,
            deleteOrderCodeSet: $deleteOrderCodeSet,
            survivingOrderCodeSet: $survivingOrderCodeSet,
            deleteInvoiceCodes: $deleteInvoiceCodes,
            mixedInvoiceCodes: $mixedInvoiceCodes,
            deleteInvoicePaymentIdSet: $deleteInvoicePaymentIdSet,
            deleteInvoiceTxCodes: $deleteInvoiceTxCodes,
            recalcInvoiceTxCodes: $recalcInvoiceTxCodes,
            deleteOrderPaymentHistoryCodes: $deleteOrderPaymentHistoryCodes,
            deleteOrderPaymentBatchCodes: $deleteOrderPaymentBatchCodes,
            deleteVendorPaymentBatchCodes: $deleteVendorPaymentBatchCodes,
        );

        $deleteMutationIds = $mutationAnalysis['delete_ids'];
        $deleteMutationCodes = $mutationAnalysis['delete_codes'];

        $expenseByMut = $this->pluckInChunks('expense', 'mutationCode', $deleteMutationCodes, 'id');
        $expenseByDate = DB::table('expense')->where('created_at', '<', $cutoffDateTime)->pluck('id')->all();
        $deleteExpenseIds = array_values(array_unique(array_merge($expenseByMut, $expenseByDate)));

        $transferByMut = $this->pluckInChunks('transfer_fund', 'mutationCode', $deleteMutationCodes, 'id');
        $transferByDate = DB::table('transfer_fund')->where('created_at', '<', $cutoffDateTime)->pluck('id')->all();
        $deleteTransferFundIds = array_values(array_unique(array_merge($transferByMut, $transferByDate)));

        $deleteCashOldIds = Schema::hasTable('cash_old')
            ? DB::table('cash_old')->where('date', '<', $cutoffDate)->pluck('id')->all()
            : [];

        // 12. Activity Log (< cutoff, hanya subject_type transaksi yang dihapus)
        $deleteActivityLogCount = DB::table('activity_log')
            ->where('created_at', '<', $cutoffDateTime)
            ->whereIn('subject_type', self::PURGEABLE_ACTIVITY_SUBJECT_TYPES)
            ->count();

        $mixedInvoiceDetails = ! empty($mixedInvoiceCodes)
            ? DB::table('invoice')
                ->whereIn('code', $mixedInvoiceCodes)
                ->orderBy('invoiceDate')
                ->get(['code', 'invoiceNumber', 'invoiceDate', 'status', 'invoiceAmount', 'ppnAmount', 'pphAmount'])
                ->map(fn ($row) => (array) $row)
                ->all()
            : [];

        return [
            'cutoff_date' => $cutoffDate,
            'protected_snapshot' => $this->captureProtectedSnapshot(),
            'deletes' => [
                'order' => $deleteOrderIds,
                'order_codes' => $deleteOrderCodes,
                'order_cost' => $deleteOrderCostIds,
                'order_material' => $deleteOrderMaterialIds,
                'order_driver' => $deleteOrderDriverIds,
                'customer_detail_order' => $deleteCustomerDetailOrderIds,
                'order_detail' => $deleteOrderDetailIds,
                'order_log' => $deleteOrderLogIds,
                'order_tax' => $deleteOrderTaxIds,
                'order_tracking' => $deleteOrderTrackingIds,
                'order_tracking_backup' => $deleteOrderTrackingBackupIds,
                'bon_ujt' => $deleteBonUjtIds,
                'bon_ujt_detail' => $deleteBonUjtDetailIds,
                'order_driver_salary' => $deleteOrderDriverSalaryIds,
                'driver_salary' => $deleteDriverSalaryIds,
                'driver_salary_detail' => $deleteDriverSalaryDetailIds,
                'order_commission' => $deleteOrderCommissionIds,
                'commission_report' => $deleteCommissionReportIds,
                'commission_report_detail' => $deleteCommissionReportDetailIds,
                'invoice' => $deleteInvoiceIds,
                'invoice_codes' => $deleteInvoiceCodes,
                'invoice_empty_post_cutoff_codes' => $emptyPostCutoffInvoiceCodes,
                'invoice_detail' => $deleteInvoiceDetailIds,
                'invoice_payment' => $deleteInvoicePaymentIds,
                'invoice_payment_claim' => $deleteInvoiceClaimIds,
                'invoice_payment_transaction' => $deleteInvoiceTxIds,
                'invoice_payment_transaction_codes' => $deleteInvoiceTxCodes,
                'tax_deduction' => $deleteTaxDeductionIds,
                'tax_deduction_detail' => $deleteTaxDeductionDetailIds,
                'order_payment' => $deleteOrderPaymentIds,
                'order_payment_history' => $deleteOrderPaymentHistoryIds,
                'order_payment_batch' => $deleteOrderPaymentBatchIds,
                'vendor_payment' => $deleteVendorPaymentIds,
                'vendor_payment_history' => $deleteVendorPaymentHistoryIds,
                'vendor_payment_batch' => $deleteVendorPaymentBatchIds,
                'vendor_tax_deduction' => $deleteVendorTaxIds,
                'vendor_tax_deduction_detail' => $deleteVendorTaxDetailIds,
                'expense' => $deleteExpenseIds,
                'transfer_fund' => $deleteTransferFundIds,
                'mutation' => $deleteMutationIds,
                'cash_old' => $deleteCashOldIds,
                'activity_log_count' => $deleteActivityLogCount,
            ],
            'recalculations' => [
                'mixed_invoice_codes' => $mixedInvoiceCodes,
                'mixed_invoice_details' => $mixedInvoiceDetails,
                'invoice_payment_transaction_codes' => $recalcInvoiceTxCodes,
                'order_payment_batch_codes' => $recalcOrderPaymentBatchCodes,
                'vendor_payment_batch_codes' => $recalcVendorPaymentBatchCodes,
                'tax_deduction_codes' => $recalcTaxDeductionCodes,
                'vendor_tax_deduction_codes' => $recalcVendorTaxCodes,
                'mutation_map_by_tx_code' => $mutationAnalysis['recalc_tx_mutation_map'],
                'legacy_mutation_map_by_payment_id' => $mutationAnalysis['recalc_legacy_mutation_map'],
                'live_mutation_count' => DB::table('live_mutation')->whereNull('deleted_at')->count(),
            ],
            'summary_counts' => [
                'order' => count($deleteOrderIds),
                'order_cost' => count($deleteOrderCostIds),
                'order_material' => count($deleteOrderMaterialIds),
                'order_driver' => count($deleteOrderDriverIds),
                'customer_detail_order' => count($deleteCustomerDetailOrderIds),
                'order_detail' => count($deleteOrderDetailIds),
                'order_log' => count($deleteOrderLogIds),
                'order_tax' => count($deleteOrderTaxIds),
                'order_tracking' => count($deleteOrderTrackingIds),
                'order_tracking_backup' => count($deleteOrderTrackingBackupIds),
                'bon_ujt' => count($deleteBonUjtIds),
                'bon_ujt_detail' => count($deleteBonUjtDetailIds),
                'order_driver_salary' => count($deleteOrderDriverSalaryIds),
                'driver_salary' => count($deleteDriverSalaryIds),
                'driver_salary_detail' => count($deleteDriverSalaryDetailIds),
                'order_commission' => count($deleteOrderCommissionIds),
                'commission_report' => count($deleteCommissionReportIds),
                'commission_report_detail' => count($deleteCommissionReportDetailIds),
                'invoice' => count($deleteInvoiceIds),
                'invoice_detail' => count($deleteInvoiceDetailIds),
                'invoice_payment' => count($deleteInvoicePaymentIds),
                'invoice_payment_claim' => count($deleteInvoiceClaimIds),
                'invoice_payment_transaction' => count($deleteInvoiceTxIds),
                'tax_deduction' => count($deleteTaxDeductionIds),
                'tax_deduction_detail' => count($deleteTaxDeductionDetailIds),
                'order_payment' => count($deleteOrderPaymentIds),
                'order_payment_history' => count($deleteOrderPaymentHistoryIds),
                'order_payment_batch' => count($deleteOrderPaymentBatchIds),
                'vendor_payment' => count($deleteVendorPaymentIds),
                'vendor_payment_history' => count($deleteVendorPaymentHistoryIds),
                'vendor_payment_batch' => count($deleteVendorPaymentBatchIds),
                'vendor_tax_deduction' => count($deleteVendorTaxIds),
                'vendor_tax_deduction_detail' => count($deleteVendorTaxDetailIds),
                'expense' => count($deleteExpenseIds),
                'transfer_fund' => count($deleteTransferFundIds),
                'mutation' => count($deleteMutationIds),
                'cash_old' => count($deleteCashOldIds),
                'activity_log' => $deleteActivityLogCount,
            ],
        ];
    }

    /**
     * Eksekusi hard delete permanen, rekalkulasi transaksi campuran, sinkronisasi live_mutation,
     * dan invariant guard di dalam satu DB::transaction atomik.
     *
     * @return array<string, mixed>
     */
    public function execute(string $cutoffDate = self::DEFAULT_CUTOFF_DATE): array
    {
        $cutoffDate = $this->normalizeCutoffDate($cutoffDate);
        $cutoffDateTime = $cutoffDate.' 00:00:00';
        $startedAt = microtime(true);

        return DB::transaction(function () use ($cutoffDate, $cutoffDateTime, $startedAt) {
            $beforeProtected = $this->captureProtectedSnapshot();
            $plan = $this->analyze($cutoffDate);
            $d = $plan['deletes'];
            $r = $plan['recalculations'];

            $deletedCounts = [];

            // 1. Gaji Supir & Komisi (child sebelum parent)
            $deletedCounts['order_driver_salary'] = $this->deleteByColumnInChunks('order_driver_salary', 'id', $d['order_driver_salary']);
            $deletedCounts['driver_salary_detail'] = $this->deleteByColumnInChunks('driver_salary_detail', 'id', $d['driver_salary_detail']);
            $deletedCounts['driver_salary'] = $this->deleteByColumnInChunks('driver_salary', 'id', $d['driver_salary']);
            $deletedCounts['order_commission'] = $this->deleteByColumnInChunks('order_commission', 'id', $d['order_commission']);
            $deletedCounts['commission_report_detail'] = $this->deleteByColumnInChunks('commission_report_detail', 'id', $d['commission_report_detail']);
            $deletedCounts['commission_report'] = $this->deleteByColumnInChunks('commission_report', 'id', $d['commission_report']);

            // 2. Bukti Potong Pajak
            $deletedCounts['tax_deduction_detail'] = $this->deleteByColumnInChunks('tax_deduction_detail', 'id', $d['tax_deduction_detail']);
            $deletedCounts['tax_deduction'] = $this->deleteByColumnInChunks('tax_deduction', 'id', $d['tax_deduction']);
            $deletedCounts['vendor_tax_deduction_detail'] = $this->deleteByColumnInChunks('vendor_tax_deduction_detail', 'id', $d['vendor_tax_deduction_detail']);
            $deletedCounts['vendor_tax_deduction'] = $this->deleteByColumnInChunks('vendor_tax_deduction', 'id', $d['vendor_tax_deduction']);

            // 3. Invoice & Pembayaran Piutang
            $deletedCounts['invoice_payment_claim'] = $this->deleteByColumnInChunks('invoice_payment_claim', 'id', $d['invoice_payment_claim']);
            $deletedCounts['invoice_payment'] = $this->deleteByColumnInChunks('invoice_payment', 'id', $d['invoice_payment']);
            $deletedCounts['invoice_detail'] = $this->deleteByColumnInChunks('invoice_detail', 'id', $d['invoice_detail']);
            $deletedCounts['invoice'] = $this->deleteByColumnInChunks('invoice', 'id', $d['invoice']);
            $deletedCounts['invoice_payment_transaction'] = $this->deleteByColumnInChunks('invoice_payment_transaction', 'id', $d['invoice_payment_transaction']);

            // 4. Direct Payment
            $deletedCounts['order_payment_history'] = $this->deleteByColumnInChunks('order_payment_history', 'id', $d['order_payment_history']);
            $deletedCounts['order_payment'] = $this->deleteByColumnInChunks('order_payment', 'id', $d['order_payment']);
            $deletedCounts['order_payment_batch'] = $this->deleteByColumnInChunks('order_payment_batch', 'id', $d['order_payment_batch']);

            // 5. Vendor Payment
            $deletedCounts['vendor_payment_history'] = $this->deleteByColumnInChunks('vendor_payment_history', 'id', $d['vendor_payment_history']);
            $deletedCounts['vendor_payment'] = $this->deleteByColumnInChunks('vendor_payment', 'id', $d['vendor_payment']);
            $deletedCounts['vendor_payment_batch'] = $this->deleteByColumnInChunks('vendor_payment_batch', 'id', $d['vendor_payment_batch']);

            // 6. Anak Order, Bon UJT & Order Utama
            $deletedCounts['order_cost'] = $this->deleteByColumnInChunks('order_cost', 'id', $d['order_cost']);
            $deletedCounts['order_material'] = $this->deleteByColumnInChunks('order_material', 'id', $d['order_material']);
            $deletedCounts['order_driver'] = $this->deleteByColumnInChunks('order_driver', 'id', $d['order_driver']);
            $deletedCounts['customer_detail_order'] = $this->deleteByColumnInChunks('customer_detail_order', 'id', $d['customer_detail_order']);
            $deletedCounts['order_detail'] = $this->deleteByColumnInChunks('order_detail', 'id', $d['order_detail']);
            $deletedCounts['order_log'] = $this->deleteByColumnInChunks('order_log', 'id', $d['order_log']);
            $deletedCounts['order_tax'] = $this->deleteByColumnInChunks('order_tax', 'id', $d['order_tax']);
            $deletedCounts['order_tracking'] = $this->deleteByColumnInChunks('order_tracking', 'id', $d['order_tracking']);
            $deletedCounts['order_tracking_backup'] = $this->deleteByColumnInChunks('order_tracking_backup', 'id', $d['order_tracking_backup']);
            $deletedCounts['bon_ujt_detail'] = $this->deleteByColumnInChunks('bon_ujt_detail', 'id', $d['bon_ujt_detail']);
            $deletedCounts['bon_ujt'] = $this->deleteByColumnInChunks('bon_ujt', 'id', $d['bon_ujt']);
            $deletedCounts['order'] = $this->deleteByColumnInChunks('order', 'id', $d['order']);

            // 7. Bank, Mutasi non-Pembelian, Cash Old & Activity Log
            $deletedCounts['expense'] = $this->deleteByColumnInChunks('expense', 'id', $d['expense']);
            $deletedCounts['transfer_fund'] = $this->deleteByColumnInChunks('transfer_fund', 'id', $d['transfer_fund']);
            $deletedCounts['mutation'] = $this->deleteByColumnInChunks('mutation', 'id', $d['mutation']);
            $deletedCounts['cash_old'] = $this->deleteByColumnInChunks('cash_old', 'id', $d['cash_old']);

            $deletedActivityLogs = 0;
            do {
                $chunkIds = DB::table('activity_log')
                    ->where('created_at', '<', $cutoffDateTime)
                    ->whereIn('subject_type', self::PURGEABLE_ACTIVITY_SUBJECT_TYPES)
                    ->limit(2000)
                    ->pluck('id')
                    ->all();
                if (! empty($chunkIds)) {
                    $deletedActivityLogs += DB::table('activity_log')->whereIn('id', $chunkIds)->delete();
                }
            } while (! empty($chunkIds));
            $deletedCounts['activity_log'] = $deletedActivityLogs;

            // 8. Rekalkulasi Transaksi Campuran >= cutoff
            $mixedInvoiceResult = $this->recalculateMixedInvoices(
                $r['mixed_invoice_codes'],
                $r['legacy_mutation_map_by_payment_id']
            );
            $deletedCounts['invoice_payment'] += $mixedInvoiceResult['deleted_payments'];
            $deletedCounts['invoice_payment_claim'] += $mixedInvoiceResult['deleted_claims'];
            $deletedCounts['mutation'] += $mixedInvoiceResult['deleted_legacy_mutations'];

            $allRecalcTxCodes = array_values(array_unique(array_merge(
                $r['invoice_payment_transaction_codes'],
                $mixedInvoiceResult['extra_recalc_tx_codes']
            )));

            $txRecalcResult = $this->recalculateInvoicePaymentTransactions(
                $allRecalcTxCodes,
                $r['mutation_map_by_tx_code']
            );
            $deletedCounts['invoice_payment_transaction'] += $txRecalcResult['deleted_transactions'];
            $deletedCounts['mutation'] += $txRecalcResult['deleted_mutations'];

            $opBatchResult = $this->recalculateOrderPaymentBatches($r['order_payment_batch_codes']);
            $deletedCounts['order_payment_batch'] += $opBatchResult['deleted'];

            $vpBatchResult = $this->recalculateVendorPaymentBatches($r['vendor_payment_batch_codes']);
            $deletedCounts['vendor_payment_batch'] += $vpBatchResult['deleted'];

            $taxRecalcCount = $this->recalculateTaxDeductions($r['tax_deduction_codes']);
            $vendorTaxRecalcCount = $this->recalculateVendorTaxDeductions($r['vendor_tax_deduction_codes']);

            // 9. Sinkronisasi Ulang live_mutation Seluruh Rekening Bank
            $syncedLiveMutations = $this->recalculateLiveMutations();

            // 10. Post-Condition Invariant Guard (otomatis rollback jika melanggar)
            $afterProtected = $this->captureProtectedSnapshot();
            $this->assertPostPurgeInvariants($beforeProtected, $afterProtected, $r['mixed_invoice_codes']);

            $durationSeconds = round(microtime(true) - $startedAt, 2);

            $result = [
                'cutoff_date' => $cutoffDate,
                'duration_seconds' => $durationSeconds,
                'deleted_counts' => $deletedCounts,
                'recalculated' => [
                    'mixed_invoices' => $mixedInvoiceResult['recalculated_invoices'],
                    'adjusted_payments' => $mixedInvoiceResult['adjusted_payments'],
                    'invoice_payment_transactions' => $txRecalcResult['recalculated_transactions'],
                    'updated_mutations' => $txRecalcResult['updated_mutations'] + $mixedInvoiceResult['updated_legacy_mutations'],
                    'order_payment_batches' => $opBatchResult['recalculated'],
                    'vendor_payment_batches' => $vpBatchResult['recalculated'],
                    'tax_deductions' => $taxRecalcCount,
                    'vendor_tax_deductions' => $vendorTaxRecalcCount,
                    'live_mutations' => $syncedLiveMutations,
                ],
                'protected_snapshot_before' => $beforeProtected,
                'protected_snapshot_after' => $afterProtected,
                'invariants_passed' => true,
            ];

            Log::info('[purge-transactions] Penghapusan transaksi selesai dengan sukses.', [
                'cutoff_date' => $cutoffDate,
                'duration_seconds' => $durationSeconds,
                'deleted_counts' => array_filter($deletedCounts, fn ($count) => $count > 0),
                'recalculated' => $result['recalculated'],
            ]);

            return $result;
        });
    }

    /**
     * Rekalkulasi invoice campuran (>= cutoff yang sebelumnya memuat order < cutoff).
     * Menyesuaikan invoice_payment & claim jika melebihi tagihan baru agar tidak terjadi overpayment.
     *
     * @param  array<int, string>  $mixedInvoiceCodes
     * @param  array<string, string>  $legacyMutationMap
     * @return array<string, mixed>
     */
    private function recalculateMixedInvoices(array $mixedInvoiceCodes, array $legacyMutationMap): array
    {
        $recalculated = 0;
        $adjustedPayments = 0;
        $deletedPayments = 0;
        $deletedClaims = 0;
        $deletedLegacyMutations = 0;
        $updatedLegacyMutations = 0;
        $extraRecalcTxCodes = [];

        foreach ($mixedInvoiceCodes as $invCode) {
            $invoice = Invoice::with(['details.order.cost', 'customer'])
                ->where('code', $invCode)
                ->first();

            if (! $invoice) {
                continue;
            }

            $totals = $this->invoiceService->calculateInvoiceAmount($invoice);
            if (! is_array($totals)) {
                continue;
            }

            DB::table('invoice')
                ->where('id', $invoice->id)
                ->update([
                    'invoiceAmount' => $totals['subtotal'],
                    'routeAmount' => $totals['routeTotal'],
                    'onChargeAmount' => $totals['onChargeTotal'],
                    'ppnAmount' => $totals['ppn'],
                    'pphAmount' => $totals['pph'],
                    'pphBaseAmount' => $totals['pphBaseAmount'],
                ]);

            $newBilling = max(0, (int) round((float) $totals['total']));

            // Periksa claim terlebih dahulu
            $claims = DB::table('invoice_payment_claim')
                ->where('invoiceCode', $invCode)
                ->whereNull('deleted_at')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(['id', 'transactionCode', 'amount']);

            $totalClaim = (int) round((float) $claims->sum('amount'));
            if ($totalClaim > $newBilling) {
                $claimExcess = $totalClaim - $newBilling;
                foreach ($claims as $cl) {
                    if ($claimExcess <= 0) {
                        break;
                    }
                    $clAmount = (int) round((float) $cl->amount);
                    if (! empty($cl->transactionCode)) {
                        $extraRecalcTxCodes[] = $cl->transactionCode;
                    }
                    if ($clAmount <= $claimExcess) {
                        DB::table('invoice_payment_claim')->where('id', $cl->id)->delete();
                        $deletedClaims++;
                        $claimExcess -= $clAmount;
                    } else {
                        DB::table('invoice_payment_claim')->where('id', $cl->id)->update([
                            'amount' => $clAmount - $claimExcess,
                        ]);
                        $claimExcess = 0;
                    }
                }
                $totalClaim = $newBilling;
            }

            $maxAllowedPaid = max(0, $newBilling - $totalClaim);

            $payments = DB::table('invoice_payment')
                ->where('invoiceCode', $invCode)
                ->whereNull('deleted_at')
                ->orderByDesc('paymentDate')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(['id', 'transactionCode', 'amount']);

            $totalPaid = (int) round((float) $payments->sum('amount'));
            $excess = max(0, $totalPaid - $maxAllowedPaid);

            foreach ($payments as $ip) {
                $ipAmount = (int) round((float) $ip->amount);
                $legacyMutId = $legacyMutationMap[$ip->id] ?? null;

                if ($excess > 0) {
                    if (! empty($ip->transactionCode)) {
                        $extraRecalcTxCodes[] = $ip->transactionCode;
                    }

                    if ($ipAmount <= $excess) {
                        DB::table('invoice_payment')->where('id', $ip->id)->delete();
                        $deletedPayments++;
                        $excess -= $ipAmount;

                        if ($legacyMutId !== null) {
                            DB::table('mutation')->where('id', $legacyMutId)->delete();
                            $deletedLegacyMutations++;
                        }

                        continue;
                    }

                    $newIpAmount = $ipAmount - $excess;
                    DB::table('invoice_payment')->where('id', $ip->id)->update([
                        'amount' => $newIpAmount,
                        'ppnAmount' => $totals['ppn'],
                        'pphAmount' => $totals['pph'],
                    ]);
                    $adjustedPayments++;
                    $excess = 0;

                    if ($legacyMutId !== null) {
                        $invLabel = $invoice->invoiceNumber ?: $invoice->code;
                        DB::table('mutation')->where('id', $legacyMutId)->update([
                            'nominal' => $newIpAmount,
                            'description' => 'Invoice Payment '.$invLabel.' with amount '.number_format($newIpAmount, 0, '.', ','),
                        ]);
                        $updatedLegacyMutations++;
                    }
                } else {
                    DB::table('invoice_payment')->where('id', $ip->id)->update([
                        'ppnAmount' => $totals['ppn'],
                        'pphAmount' => $totals['pph'],
                    ]);
                }
            }

            $this->invoicePaymentTransactionService->recalculateInvoiceStatus($invCode);
            $recalculated++;
        }

        return [
            'recalculated_invoices' => $recalculated,
            'adjusted_payments' => $adjustedPayments,
            'deleted_payments' => $deletedPayments,
            'deleted_claims' => $deletedClaims,
            'deleted_legacy_mutations' => $deletedLegacyMutations,
            'updated_legacy_mutations' => $updatedLegacyMutations,
            'extra_recalc_tx_codes' => array_values(array_unique($extraRecalcTxCodes)),
        ];
    }

    /**
     * Rekalkulasi invoice_payment_transaction gabungan dan sinkronkan mutasi FTT250306113138 terkait.
     *
     * @param  array<int, string>  $txCodes
     * @param  array<string, string>  $mutationMapByTxCode
     * @return array<string, int>
     */
    private function recalculateInvoicePaymentTransactions(array $txCodes, array $mutationMapByTxCode): array
    {
        $recalculated = 0;
        $deletedTx = 0;
        $updatedMutations = 0;
        $deletedMutations = 0;

        foreach (array_values(array_unique($txCodes)) as $txCode) {
            $tx = DB::table('invoice_payment_transaction')->where('code', $txCode)->first();
            if (! $tx) {
                continue;
            }

            $remainingPayments = DB::table('invoice_payment')
                ->where('transactionCode', $txCode)
                ->whereNull('deleted_at')
                ->get(['id', 'invoiceCode', 'amount']);

            $remainingClaims = DB::table('invoice_payment_claim')
                ->where('transactionCode', $txCode)
                ->whereNull('deleted_at')
                ->get(['id', 'invoiceCode', 'amount']);

            $newAmount = (int) round((float) $remainingPayments->sum('amount'));
            $newClaim = (int) round((float) $remainingClaims->sum('amount'));
            $mutationId = $mutationMapByTxCode[$txCode] ?? null;

            if ($remainingPayments->isEmpty() && $remainingClaims->isEmpty()) {
                DB::table('invoice_payment_transaction')->where('id', $tx->id)->delete();
                $deletedTx++;

                if ($mutationId !== null) {
                    $deletedMutations += DB::table('mutation')->where('id', $mutationId)->delete();
                }

                continue;
            }

            DB::table('invoice_payment_transaction')
                ->where('id', $tx->id)
                ->update([
                    'amount' => $newAmount,
                    'totalClaim' => $newClaim,
                ]);
            $recalculated++;

            if ($mutationId !== null) {
                if ($newAmount <= 0) {
                    $deletedMutations += DB::table('mutation')->where('id', $mutationId)->delete();
                } else {
                    $invCodes = $remainingPayments->pluck('invoiceCode')->filter()->unique()->values()->all();
                    $invNumbers = DB::table('invoice')
                        ->whereIn('code', $invCodes)
                        ->get(['code', 'invoiceNumber'])
                        ->map(fn ($inv) => $inv->invoiceNumber ?: $inv->code)
                        ->values()
                        ->all();

                    $description = 'Pembayaran Invoice ('.count($invNumbers).' faktur): '
                        .implode(', ', $invNumbers)
                        .' dengan jumlah '.number_format($newAmount, 0, '.', ',');

                    DB::table('mutation')
                        ->where('id', $mutationId)
                        ->update([
                            'nominal' => $newAmount,
                            'description' => $description,
                        ]);
                    $updatedMutations++;
                }
            }
        }

        return [
            'recalculated_transactions' => $recalculated,
            'deleted_transactions' => $deletedTx,
            'updated_mutations' => $updatedMutations,
            'deleted_mutations' => $deletedMutations,
        ];
    }

    /**
     * Rekalkulasi order_payment_batch gabungan setelah history order < cutoff dihapus.
     *
     * @param  array<int, string>  $batchCodes
     * @return array<string, int>
     */
    private function recalculateOrderPaymentBatches(array $batchCodes): array
    {
        $recalculated = 0;
        $deleted = 0;

        foreach (array_values(array_unique($batchCodes)) as $batchCode) {
            $histories = DB::table('order_payment_history')
                ->where('batch_code', $batchCode)
                ->get(['id', 'orderCode', 'paymentType', 'total']);

            if ($histories->isEmpty()) {
                $deleted += DB::table('order_payment_batch')->where('code', $batchCode)->delete();

                continue;
            }

            $orderCodes = $histories->pluck('orderCode')->filter()->unique()->values()->all();
            $opByOrder = collect($this->getRowsInChunks('order_payment', 'orderCode', $orderCodes, ['orderCode', 'nota_number', 'status']))
                ->keyBy('orderCode');

            $notaStatuses = [];
            foreach ($histories as $h) {
                $op = $opByOrder->get($h->orderCode);
                $notaKey = ($op && ! empty($op->nota_number)) ? $op->nota_number : $h->orderCode;
                $isFull = strtolower((string) $h->paymentType) === 'full' || ($op && (int) $op->status === 1);
                if (! isset($notaStatuses[$notaKey])) {
                    $notaStatuses[$notaKey] = true;
                }
                if (! $isFull) {
                    $notaStatuses[$notaKey] = false;
                }
            }

            $fullyPaidCount = count(array_filter($notaStatuses, fn (bool $isFull) => $isFull));
            $notaCount = count($notaStatuses);

            DB::table('order_payment_batch')
                ->where('code', $batchCode)
                ->update([
                    'amount' => (int) round((float) $histories->sum('total')),
                    'order_count' => count($orderCodes),
                    'nota_count' => $notaCount,
                    'fully_paid_count' => $fullyPaidCount,
                    'partial_count' => max(0, $notaCount - $fullyPaidCount),
                ]);
            $recalculated++;
        }

        return ['recalculated' => $recalculated, 'deleted' => $deleted];
    }

    /**
     * Rekalkulasi vendor_payment_batch gabungan setelah history order < cutoff dihapus.
     *
     * @param  array<int, string>  $batchCodes
     * @return array<string, int>
     */
    private function recalculateVendorPaymentBatches(array $batchCodes): array
    {
        $recalculated = 0;
        $deleted = 0;

        foreach (array_values(array_unique($batchCodes)) as $batchCode) {
            $histories = DB::table('vendor_payment_history')
                ->where('batch_code', $batchCode)
                ->whereNull('deleted_at')
                ->get(['id', 'vendor_payment_id', 'amount']);

            if ($histories->isEmpty()) {
                $deleted += DB::table('vendor_payment_batch')->where('code', $batchCode)->delete();

                continue;
            }

            $vpIds = $histories->pluck('vendor_payment_id')->filter()->unique()->values()->all();
            $vpById = collect($this->getRowsInChunks('vendor_payment', 'id', $vpIds, ['id', 'orderCode', 'nota_number', 'payment_status']))
                ->keyBy('id');

            $orderCodes = [];
            $notaStatuses = [];
            foreach ($histories as $h) {
                $vp = $vpById->get($h->vendor_payment_id);
                if ($vp && ! empty($vp->orderCode)) {
                    $orderCodes[$vp->orderCode] = true;
                }
                $notaKey = ($vp && ! empty($vp->nota_number))
                    ? $vp->nota_number
                    : ($vp?->orderCode ?: $h->vendor_payment_id);
                $isFull = $vp && strtolower((string) $vp->payment_status) === 'paid';
                if (! isset($notaStatuses[$notaKey])) {
                    $notaStatuses[$notaKey] = true;
                }
                if (! $isFull) {
                    $notaStatuses[$notaKey] = false;
                }
            }

            $fullyPaidCount = count(array_filter($notaStatuses, fn (bool $isFull) => $isFull));
            $notaCount = count($notaStatuses);

            DB::table('vendor_payment_batch')
                ->where('code', $batchCode)
                ->update([
                    'amount' => (int) round((float) $histories->sum('amount')),
                    'order_count' => count($orderCodes) ?: $histories->count(),
                    'nota_count' => $notaCount,
                    'fully_paid_count' => $fullyPaidCount,
                    'partial_count' => max(0, $notaCount - $fullyPaidCount),
                ]);
            $recalculated++;
        }

        return ['recalculated' => $recalculated, 'deleted' => $deleted];
    }

    /**
     * Rekalkulasi header tax_deduction bila sebagian detail invoice terhapus.
     *
     * @param  array<int, string>  $taxCodes
     */
    private function recalculateTaxDeductions(array $taxCodes): int
    {
        $recalculated = 0;

        foreach (array_values(array_unique($taxCodes)) as $code) {
            $sum = DB::table('tax_deduction_detail')
                ->where('taxDeductionCode', $code)
                ->whereNull('deleted_at')
                ->sum('pph_amount');
            $count = DB::table('tax_deduction_detail')
                ->where('taxDeductionCode', $code)
                ->whereNull('deleted_at')
                ->count();

            if ($count === 0) {
                DB::table('tax_deduction')->where('code', $code)->delete();
            } else {
                DB::table('tax_deduction')->where('code', $code)->update([
                    'withholding_tax_amount' => (int) round((float) $sum),
                ]);
                $recalculated++;
            }
        }

        return $recalculated;
    }

    /**
     * Rekalkulasi header vendor_tax_deduction bila sebagian detail vendor_payment terhapus.
     *
     * @param  array<int, string>  $vendorTaxCodes
     */
    private function recalculateVendorTaxDeductions(array $vendorTaxCodes): int
    {
        $recalculated = 0;

        foreach (array_values(array_unique($vendorTaxCodes)) as $code) {
            $sum = DB::table('vendor_tax_deduction_detail')
                ->where('vendorTaxDeductionCode', $code)
                ->whereNull('deleted_at')
                ->sum('pph_amount');
            $count = DB::table('vendor_tax_deduction_detail')
                ->where('vendorTaxDeductionCode', $code)
                ->whereNull('deleted_at')
                ->count();

            if ($count === 0) {
                DB::table('vendor_tax_deduction')->where('code', $code)->delete();
            } else {
                DB::table('vendor_tax_deduction')->where('code', $code)->update([
                    'withholding_tax_amount' => (int) round((float) $sum),
                ]);
                $recalculated++;
            }
        }

        return $recalculated;
    }

    /**
     * Hitung ulang debit, credit, dan balance seluruh rekening di live_mutation dari tabel mutation aktif.
     */
    private function recalculateLiveMutations(): int
    {
        $aggregates = DB::table('mutation')
            ->whereNull('deleted_at')
            ->selectRaw("
                userBankCode,
                COALESCE(SUM(CASE WHEN type = 'In' THEN nominal ELSE 0 END), 0) as total_in,
                COALESCE(SUM(CASE WHEN type = 'Out' THEN nominal ELSE 0 END), 0) as total_out
            ")
            ->groupBy('userBankCode')
            ->get()
            ->keyBy('userBankCode');

        $liveMutations = DB::table('live_mutation')
            ->whereNull('deleted_at')
            ->get(['id', 'userBankCode']);

        foreach ($liveMutations as $lm) {
            $agg = $aggregates->get($lm->userBankCode);
            $debit = round((float) ($agg->total_in ?? 0), 2);
            $credit = round((float) ($agg->total_out ?? 0), 2);
            $balance = round($debit - $credit, 2);

            DB::table('live_mutation')
                ->where('id', $lm->id)
                ->update([
                    'debit' => $debit,
                    'credit' => $credit,
                    'balance' => $balance,
                ]);
        }

        return $liveMutations->count();
    }

    /**
     * Invariant Guard sebelum COMMIT: pastikan modul terlindungi 100% utuh, 0 orphan record,
     * mixed invoice tidak overpayment, dan live_mutation 100% sinkron dengan mutation.
     *
     * @param  array<string, mixed>  $beforeProtected
     * @param  array<string, mixed>  $afterProtected
     * @param  array<int, string>  $recalculatedInvoiceCodes
     */
    private function assertPostPurgeInvariants(
        array $beforeProtected,
        array $afterProtected,
        array $recalculatedInvoiceCodes = [],
    ): void {
        foreach (self::PROTECTED_TABLES as $table) {
            if (($beforeProtected['tables'][$table] ?? null) !== ($afterProtected['tables'][$table] ?? null)) {
                throw new \RuntimeException(
                    "Invariant gagal: jumlah baris tabel terlindungi '{$table}' berubah "
                    ."({$beforeProtected['tables'][$table]} -> {$afterProtected['tables'][$table]}). Transaksi dibatalkan."
                );
            }
        }

        if ($beforeProtected['purchase_mutations_count'] !== $afterProtected['purchase_mutations_count']
            || abs($beforeProtected['purchase_mutations_nominal'] - $afterProtected['purchase_mutations_nominal']) > 0.01) {
            throw new \RuntimeException(
                'Invariant gagal: mutasi pembayaran pembelian (FTT250306114138 Out) berubah. Transaksi dibatalkan.'
            );
        }

        // Cek 0 orphan referensi utama (pakai PHP set agar bebas collation mismatch)
        $orderCodeSet = array_fill_keys(DB::table('order')->pluck('code')->all(), true);
        $invoiceCodeSet = array_fill_keys(DB::table('invoice')->pluck('code')->all(), true);
        $vpIdSet = array_fill_keys(DB::table('vendor_payment')->pluck('id')->all(), true);

        foreach (DB::table('invoice_detail')->whereNull('deleted_at')->get(['invoiceCode', 'orderCode']) as $row) {
            if (! isset($invoiceCodeSet[$row->invoiceCode]) || ! isset($orderCodeSet[$row->orderCode])) {
                throw new \RuntimeException("Invariant gagal: ditemukan orphan invoice_detail ({$row->invoiceCode} / {$row->orderCode}).");
            }
        }

        foreach (DB::table('invoice_payment')->whereNull('deleted_at')->pluck('invoiceCode') as $invCode) {
            if (! isset($invoiceCodeSet[$invCode])) {
                throw new \RuntimeException("Invariant gagal: ditemukan orphan invoice_payment untuk invoice '{$invCode}'.");
            }
        }

        foreach (DB::table('order_cost')->pluck('orderCode') as $ordCode) {
            if (! isset($orderCodeSet[$ordCode])) {
                throw new \RuntimeException("Invariant gagal: ditemukan orphan order_cost untuk order '{$ordCode}'.");
            }
        }

        foreach (DB::table('order_payment_history')->pluck('orderCode') as $ordCode) {
            if (! isset($orderCodeSet[$ordCode])) {
                throw new \RuntimeException("Invariant gagal: ditemukan orphan order_payment_history untuk order '{$ordCode}'.");
            }
        }

        foreach (DB::table('vendor_payment_history')->whereNull('deleted_at')->pluck('vendor_payment_id') as $vpId) {
            if (! isset($vpIdSet[$vpId])) {
                throw new \RuntimeException("Invariant gagal: ditemukan orphan vendor_payment_history untuk vendor_payment_id '{$vpId}'.");
            }
        }

        // Cek tidak ada mixed invoice yang direkalkulasi menjadi kelebihan bayar
        if (! empty($recalculatedInvoiceCodes)) {
            $paidByInvoice = DB::table('invoice_payment')
                ->whereIn('invoiceCode', $recalculatedInvoiceCodes)
                ->whereNull('deleted_at')
                ->selectRaw('invoiceCode, COALESCE(SUM(amount), 0) as total')
                ->groupBy('invoiceCode')
                ->pluck('total', 'invoiceCode');

            $claimByInvoice = DB::table('invoice_payment_claim')
                ->whereIn('invoiceCode', $recalculatedInvoiceCodes)
                ->whereNull('deleted_at')
                ->selectRaw('invoiceCode, COALESCE(SUM(amount), 0) as total')
                ->groupBy('invoiceCode')
                ->pluck('total', 'invoiceCode');

            foreach (DB::table('invoice')->whereIn('code', $recalculatedInvoiceCodes)->whereNull('deleted_at')->get(['code', 'invoiceAmount', 'ppnAmount', 'pphAmount']) as $inv) {
                $billing = (float) (($inv->invoiceAmount ?? 0) + ($inv->ppnAmount ?? 0) - ($inv->pphAmount ?? 0));
                $settled = (float) ($paidByInvoice[$inv->code] ?? 0) + (float) ($claimByInvoice[$inv->code] ?? 0);
                if ($settled > $billing + 1.0) {
                    throw new \RuntimeException(
                        "Invariant gagal: mixed invoice '{$inv->code}' kelebihan bayar setelah rekalkulasi (settled={$settled}, billing={$billing})."
                    );
                }
            }
        }

        // Cek sinkronisasi live_mutation dengan SUM(mutation) aktif
        $aggregates = DB::table('mutation')
            ->whereNull('deleted_at')
            ->selectRaw("
                userBankCode,
                COALESCE(SUM(CASE WHEN type = 'In' THEN nominal ELSE 0 END), 0) as total_in,
                COALESCE(SUM(CASE WHEN type = 'Out' THEN nominal ELSE 0 END), 0) as total_out
            ")
            ->groupBy('userBankCode')
            ->get()
            ->keyBy('userBankCode');

        foreach (DB::table('live_mutation')->whereNull('deleted_at')->get(['userBankCode', 'debit', 'credit', 'balance']) as $lm) {
            $agg = $aggregates->get($lm->userBankCode);
            $expectedIn = round((float) ($agg->total_in ?? 0), 2);
            $expectedOut = round((float) ($agg->total_out ?? 0), 2);
            $expectedBal = round($expectedIn - $expectedOut, 2);

            if (abs((float) $lm->debit - $expectedIn) > 0.01
                || abs((float) $lm->credit - $expectedOut) > 0.01
                || abs((float) $lm->balance - $expectedBal) > 0.01) {
                throw new \RuntimeException(
                    "Invariant gagal: saldo live_mutation rekening '{$lm->userBankCode}' tidak sinkron dengan mutation."
                );
            }
        }
    }

    /**
     * Petakan mutasi bank yang harus dihapus vs diperbarui, dengan proteksi mutlak terhadap mutasi pembelian.
     *
     * @param  array<string, bool>  $deleteOrderCodeSet
     * @param  array<string, bool>  $survivingOrderCodeSet
     * @param  array<int, string>  $deleteInvoiceCodes
     * @param  array<int, string>  $mixedInvoiceCodes
     * @param  array<string, bool>  $deleteInvoicePaymentIdSet
     * @param  array<int, string>  $deleteInvoiceTxCodes
     * @param  array<int, string>  $recalcInvoiceTxCodes
     * @param  array<int, string>  $deleteOrderPaymentHistoryCodes
     * @param  array<int, string>  $deleteOrderPaymentBatchCodes
     * @param  array<int, string>  $deleteVendorPaymentBatchCodes
     * @return array<string, mixed>
     */
    private function analyzeMutations(
        string $cutoffDateTime,
        array $deleteOrderCodeSet,
        array $survivingOrderCodeSet,
        array $deleteInvoiceCodes,
        array $mixedInvoiceCodes,
        array $deleteInvoicePaymentIdSet,
        array $deleteInvoiceTxCodes,
        array $recalcInvoiceTxCodes,
        array $deleteOrderPaymentHistoryCodes,
        array $deleteOrderPaymentBatchCodes,
        array $deleteVendorPaymentBatchCodes,
    ): array {
        $protectedPurchaseCodes = array_fill_keys(
            DB::table('purchase')->pluck('code')->filter()->all(),
            true
        );
        $protectedSupplierBatchCodes = array_fill_keys(
            DB::table('supplier_payment_batch')->pluck('code')->filter()->all(),
            true
        );

        $deleteInvoiceCodeSet = array_fill_keys($deleteInvoiceCodes, true);
        $mixedInvoiceCodeSet = array_fill_keys($mixedInvoiceCodes, true);
        $deleteInvoiceTxCodeSet = array_fill_keys($deleteInvoiceTxCodes, true);
        $recalcInvoiceTxCodeSet = array_fill_keys($recalcInvoiceTxCodes, true);
        $deleteOphCodeSet = array_fill_keys($deleteOrderPaymentHistoryCodes, true);
        $deleteOpBatchCodeSet = array_fill_keys($deleteOrderPaymentBatchCodes, true);
        $deleteVpBatchCodeSet = array_fill_keys($deleteVendorPaymentBatchCodes, true);

        $invoicesByRef = [];
        foreach (DB::table('invoice')->get(['code', 'invoiceNumber']) as $inv) {
            $invoicesByRef[$inv->code][] = $inv->code;
            if (! empty($inv->invoiceNumber)) {
                $invoicesByRef[$inv->invoiceNumber][] = $inv->code;
            }
        }

        $allTransactions = DB::table('invoice_payment_transaction')
            ->get(['id', 'code', 'userBankCode', 'amount', 'paymentDate', 'created_at']);
        $txByBankAmount = [];
        foreach ($allTransactions as $tx) {
            $key = $tx->userBankCode.'|'.((int) round((float) $tx->amount));
            $txByBankAmount[$key][] = $tx;
        }
        $matchedTxCodes = [];

        $allInvoicePayments = DB::table('invoice_payment')
            ->get(['id', 'code', 'invoiceCode', 'userBankCode', 'amount', 'paymentDate', 'created_at', 'deleted_at']);
        $paymentsByInvoiceBankAmount = [];
        foreach ($allInvoicePayments as $ip) {
            $key = $ip->invoiceCode.'|'.$ip->userBankCode.'|'.((int) round((float) $ip->amount));
            $paymentsByInvoiceBankAmount[$key][] = $ip;
        }
        $matchedPaymentIds = [];

        $deleteMutationIds = [];
        $deleteMutationCodes = [];
        $recalcTxMutationMap = [];
        $recalcLegacyMutationMap = [];

        $mutations = DB::table('mutation')
            ->orderBy('date')
            ->orderBy('id')
            ->get(['id', 'code', 'userBankCode', 'date', 'description', 'nominal', 'type', 'transactionTypeCode', 'transactionCode', 'created_at', 'deleted_at']);

        foreach ($mutations as $m) {
            if ($this->isProtectedPurchaseMutation($m, $protectedPurchaseCodes, $protectedSupplierBatchCodes)) {
                continue;
            }

            $txType = (string) ($m->transactionTypeCode ?? '');
            $txCode = (string) ($m->transactionCode ?? '');
            $desc = (string) ($m->description ?? '');
            $isBeforeCutoff = $m->date !== null && (string) $m->date < $cutoffDateTime;

            // A. Modern Invoice Payment Transaction (FTT250306113138)
            if ($txType === self::MUTATION_TYPE_INVOICE_TRANSACTION) {
                $matchedTx = $this->matchInvoiceTransactionMutation($m, $txByBankAmount, $matchedTxCodes);

                if ($matchedTx !== null) {
                    $matchedTxCodes[$matchedTx->code] = true;
                    if (isset($deleteInvoiceTxCodeSet[$matchedTx->code])) {
                        $deleteMutationIds[] = $m->id;
                        $deleteMutationCodes[] = $m->code;
                    } elseif (isset($recalcInvoiceTxCodeSet[$matchedTx->code])) {
                        $recalcTxMutationMap[$matchedTx->code] = $m->id;
                    }

                    continue;
                }

                if ($isBeforeCutoff || $m->deleted_at !== null) {
                    $deleteMutationIds[] = $m->id;
                    $deleteMutationCodes[] = $m->code;
                }

                continue;
            }

            // B. Legacy Invoice Payment (FTT250306114138, type = 'In')
            if ($txType === self::MUTATION_TYPE_PURCHASE_OR_LEGACY_INVOICE && $m->type === 'In') {
                if ($m->deleted_at !== null) {
                    if ($isBeforeCutoff) {
                        $deleteMutationIds[] = $m->id;
                        $deleteMutationCodes[] = $m->code;
                    }

                    continue;
                }

                $matchedPayment = $this->matchLegacyInvoiceMutation($m, $invoicesByRef, $paymentsByInvoiceBankAmount, $matchedPaymentIds);

                if ($matchedPayment !== null) {
                    $matchedPaymentIds[$matchedPayment->id] = true;

                    if (isset($deleteInvoicePaymentIdSet[$matchedPayment->id]) || isset($deleteInvoiceCodeSet[$matchedPayment->invoiceCode])) {
                        $deleteMutationIds[] = $m->id;
                        $deleteMutationCodes[] = $m->code;
                    } elseif (isset($mixedInvoiceCodeSet[$matchedPayment->invoiceCode])) {
                        $recalcLegacyMutationMap[$matchedPayment->id] = $m->id;
                    }

                    continue;
                }

                if ($isBeforeCutoff) {
                    $deleteMutationIds[] = $m->id;
                    $deleteMutationCodes[] = $m->code;
                }

                continue;
            }

            // C. Direct Order Payment (FTT250306114178)
            if ($txType === self::MUTATION_TYPE_ORDER_PAYMENT) {
                $shouldDelete = false;

                if ($txCode !== '' && str_starts_with($txCode, 'FOPH')) {
                    if (isset($deleteOphCodeSet[$txCode]) || $isBeforeCutoff) {
                        $shouldDelete = true;
                    }
                } elseif ($txCode !== '' && str_starts_with($txCode, 'DPB')) {
                    if (preg_match('/for Order (\S+) with amount/', $desc, $match)) {
                        $refOrderCode = $match[1];
                        if (isset($deleteOrderCodeSet[$refOrderCode])) {
                            $shouldDelete = true;
                        } elseif (! isset($survivingOrderCodeSet[$refOrderCode]) && $isBeforeCutoff) {
                            $shouldDelete = true;
                        }
                    } elseif (isset($deleteOpBatchCodeSet[$txCode]) || $isBeforeCutoff) {
                        $shouldDelete = true;
                    }
                } elseif ($isBeforeCutoff) {
                    $shouldDelete = true;
                }

                if ($shouldDelete) {
                    $deleteMutationIds[] = $m->id;
                    $deleteMutationCodes[] = $m->code;
                }

                continue;
            }

            // D. Vendor Payment (FTT251208001130)
            if ($txType === self::MUTATION_TYPE_VENDOR_PAYMENT) {
                $shouldDelete = false;

                if (preg_match('/for Order (\S+) with amount/', $desc, $match)) {
                    $refOrderCode = $match[1];
                    if (isset($deleteOrderCodeSet[$refOrderCode])) {
                        $shouldDelete = true;
                    } elseif (! isset($survivingOrderCodeSet[$refOrderCode]) && $isBeforeCutoff) {
                        $shouldDelete = true;
                    }
                } elseif (($txCode !== '' && isset($deleteVpBatchCodeSet[$txCode])) || $isBeforeCutoff) {
                    $shouldDelete = true;
                }

                if ($shouldDelete) {
                    $deleteMutationIds[] = $m->id;
                    $deleteMutationCodes[] = $m->code;
                }

                continue;
            }

            // E. Expense, Transfer Fund, New Balance, dan mutasi non-pembelian lain < cutoff
            if ($isBeforeCutoff) {
                $deleteMutationIds[] = $m->id;
                $deleteMutationCodes[] = $m->code;
            }
        }

        return [
            'delete_ids' => array_values(array_unique($deleteMutationIds)),
            'delete_codes' => array_values(array_unique(array_filter($deleteMutationCodes))),
            'recalc_tx_mutation_map' => $recalcTxMutationMap,
            'recalc_legacy_mutation_map' => $recalcLegacyMutationMap,
        ];
    }

    /**
     * Cek apakah baris mutasi adalah transaksi pembelian/pembayaran supplier yang wajib dilindungi.
     *
     * @param  array<string, bool>  $protectedPurchaseCodes
     * @param  array<string, bool>  $protectedSupplierBatchCodes
     */
    private function isProtectedPurchaseMutation(
        object $mutation,
        array $protectedPurchaseCodes,
        array $protectedSupplierBatchCodes,
    ): bool {
        $txType = (string) ($mutation->transactionTypeCode ?? '');
        $txCode = (string) ($mutation->transactionCode ?? '');
        $type = (string) ($mutation->type ?? '');

        if ($txType === self::MUTATION_TYPE_PURCHASE_OR_LEGACY_INVOICE && $type === 'Out') {
            return true;
        }

        if ($txCode !== '') {
            if (str_starts_with($txCode, 'FSP')) {
                return true;
            }
            if (isset($protectedPurchaseCodes[$txCode]) || isset($protectedSupplierBatchCodes[$txCode])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Petakan mutasi modern FTT250306113138 ke invoice_payment_transaction pasangannya.
     *
     * @param  array<string, array<int, object>>  $txByBankAmount
     * @param  array<string, bool>  $matchedTxCodes
     */
    private function matchInvoiceTransactionMutation(object $mutation, array $txByBankAmount, array $matchedTxCodes): ?object
    {
        $key = $mutation->userBankCode.'|'.((int) round((float) $mutation->nominal));
        $candidates = $txByBankAmount[$key] ?? [];

        if (empty($candidates)) {
            return null;
        }

        $mutCreated = $mutation->created_at ? Carbon::parse($mutation->created_at)->timestamp : null;
        $best = null;
        $bestDiff = PHP_INT_MAX;

        foreach ($candidates as $tx) {
            if (isset($matchedTxCodes[$tx->code])) {
                continue;
            }

            if ($mutCreated !== null && $tx->created_at) {
                $diff = abs($mutCreated - Carbon::parse($tx->created_at)->timestamp);
                if ($diff <= 10 && $diff < $bestDiff) {
                    $best = $tx;
                    $bestDiff = $diff;
                }
            }
        }

        return $best;
    }

    /**
     * Petakan mutasi legacy FTT250306114138 (In) ke invoice_payment pasangannya.
     *
     * @param  array<string, array<int, string>>  $invoicesByRef
     * @param  array<string, array<int, object>>  $paymentsByInvoiceBankAmount
     * @param  array<string, bool>  $matchedPaymentIds
     */
    private function matchLegacyInvoiceMutation(
        object $mutation,
        array $invoicesByRef,
        array $paymentsByInvoiceBankAmount,
        array $matchedPaymentIds,
    ): ?object {
        if (! preg_match('/^Invoice Payment (\S+) with amount/', (string) $mutation->description, $match)) {
            return null;
        }

        $invoiceRef = $match[1];
        $invoiceCodes = $invoicesByRef[$invoiceRef] ?? [];
        if (empty($invoiceCodes)) {
            return null;
        }

        $mutAmount = (int) round((float) $mutation->nominal);
        $mutCreated = $mutation->created_at ? Carbon::parse($mutation->created_at)->timestamp : null;
        $best = null;
        $bestDiff = PHP_INT_MAX;

        foreach ($invoiceCodes as $invCode) {
            $key = $invCode.'|'.$mutation->userBankCode.'|'.$mutAmount;
            foreach ($paymentsByInvoiceBankAmount[$key] ?? [] as $ip) {
                if (isset($matchedPaymentIds[$ip->id])) {
                    continue;
                }

                $diff = ($mutCreated !== null && $ip->created_at)
                    ? abs($mutCreated - Carbon::parse($ip->created_at)->timestamp)
                    : 0;

                if ($diff < $bestDiff) {
                    $best = $ip;
                    $bestDiff = $diff;
                }
            }
        }

        return $best;
    }

    /**
     * Hapus baris secara permanen dalam potongan kecil (bebas TRUNCATE/DDL, aman di dalam transaksi).
     *
     * @param  array<int, mixed>  $values
     */
    private function deleteByColumnInChunks(string $table, string $column, array $values): int
    {
        if (empty($values) || ! Schema::hasTable($table)) {
            return 0;
        }

        $deleted = 0;
        foreach (array_chunk(array_values(array_unique($values)), self::CHUNK_SIZE) as $chunk) {
            $deleted += DB::table($table)->whereIn($column, $chunk)->delete();
        }

        return $deleted;
    }

    /**
     * Ambil daftar nilai satu kolom menggunakan chunked whereIn (bebas error collation).
     *
     * @param  array<int, mixed>  $values
     * @return array<int, mixed>
     */
    private function pluckInChunks(string $table, string $filterColumn, array $values, string $selectColumn): array
    {
        if (empty($values) || ! Schema::hasTable($table)) {
            return [];
        }

        $results = [];
        foreach (array_chunk(array_values(array_unique($values)), self::CHUNK_SIZE) as $chunk) {
            $rows = DB::table($table)->whereIn($filterColumn, $chunk)->pluck($selectColumn)->all();
            foreach ($rows as $val) {
                if ($val !== null) {
                    $results[] = $val;
                }
            }
        }

        return array_values(array_unique($results));
    }

    /**
     * Ambil baris data menggunakan chunked whereIn (bebas error collation).
     *
     * @param  array<int, mixed>  $values
     * @param  array<int, string>  $columns
     * @return array<int, object>
     */
    private function getRowsInChunks(string $table, string $filterColumn, array $values, array $columns): array
    {
        if (empty($values) || ! Schema::hasTable($table)) {
            return [];
        }

        $results = [];
        foreach (array_chunk(array_values(array_unique($values)), self::CHUNK_SIZE) as $chunk) {
            $rows = DB::table($table)->whereIn($filterColumn, $chunk)->get($columns);
            foreach ($rows as $row) {
                $results[] = $row;
            }
        }

        return $results;
    }

    /**
     * Helper pluck dengan operator tanggal bila tabel ada.
     *
     * @return array<int, mixed>
     */
    private function pluckByColumnIfTableExists(string $table, string $column, string $operator, mixed $value, string $selectColumn): array
    {
        if (! Schema::hasTable($table)) {
            return [];
        }

        return DB::table($table)->where($column, $operator, $value)->pluck($selectColumn)->all();
    }
}
