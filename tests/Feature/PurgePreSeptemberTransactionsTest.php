<?php

namespace Tests\Feature;

use App\Models\Finance\Invoice;
use App\Services\Finance\InvoiceService;
use App\Services\TransactionPurgeService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurgePreSeptemberTransactionsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_dry_run_command_does_not_modify_any_data(): void
    {
        $beforeOrders = DB::table('order')->count();
        $beforeInvoices = DB::table('invoice')->count();
        $beforeMutations = DB::table('mutation')->count();
        $beforePurchases = DB::table('purchase')->count();
        $beforeMaintenances = DB::table('maintenance')->count();

        $this->artisan('data:purge-transactions', [
            '--before' => '2026-09-01',
            '--dry-run' => true,
        ])
            ->expectsOutputToContain('DRY-RUN SELESAI')
            ->assertExitCode(0);

        $this->assertSame($beforeOrders, DB::table('order')->count());
        $this->assertSame($beforeInvoices, DB::table('invoice')->count());
        $this->assertSame($beforeMutations, DB::table('mutation')->count());
        $this->assertSame($beforePurchases, DB::table('purchase')->count());
        $this->assertSame($beforeMaintenances, DB::table('maintenance')->count());
    }

    public function test_command_rejects_invalid_date_format(): void
    {
        $this->artisan('data:purge-transactions', [
            '--before' => '09-2026',
            '--dry-run' => true,
        ])->assertExitCode(2);
    }

    public function test_command_cancels_when_confirmation_phrase_does_not_match(): void
    {
        $beforeOrders = DB::table('order')->count();

        $this->artisan('data:purge-transactions', [
            '--before' => '2026-09-01',
            '--skip-backup' => true,
        ])
            ->expectsQuestion("Ketik persis 'HAPUS SEBELUM 2026-09-01' untuk melanjutkan", 'BATAL')
            ->expectsOutputToContain('Operasi dibatalkan')
            ->assertExitCode(1);

        $this->assertSame($beforeOrders, DB::table('order')->count());
    }

    public function test_execute_purge_on_live_dataset_preserves_purchasing_and_maintenance_and_recalculates_mixed_records(): void
    {
        /** @var TransactionPurgeService $service */
        $service = app(TransactionPurgeService::class);
        /** @var InvoiceService $invoiceService */
        $invoiceService = app(InvoiceService::class);

        $plan = $service->analyze('2026-09-01');
        $mixedInvoiceCodes = $plan['recalculations']['mixed_invoice_codes'];

        $beforeProtected = $service->captureProtectedSnapshot();
        $beforeOrdersGte = DB::table('order')->where('orderDate', '>=', '2026-09-01')->count();
        $beforePurchaseActivityLogs = DB::table('activity_log')
            ->where('created_at', '<', '2026-09-01 00:00:00')
            ->where('subject_type', 'App\\Models\\Purchasing\\Purchase')
            ->count();
        $beforeMaintenanceActivityLogs = DB::table('activity_log')
            ->where('created_at', '<', '2026-09-01 00:00:00')
            ->where('subject_type', 'App\\Models\\Warehouse\\Maintenance')
            ->count();

        // Eksekusi penuh di dalam DatabaseTransactions (otomatis rollback setelah test selesai)
        $result = $service->execute('2026-09-01');

        $this->assertTrue($result['invariants_passed']);
        $this->assertSame($beforeProtected, $service->captureProtectedSnapshot());

        // 1. Transaksi < 2026-09-01 habis, transaksi >= 2026-09-01 utuh
        $this->assertSame(0, DB::table('order')->where('orderDate', '<', '2026-09-01')->count());
        $this->assertSame($beforeOrdersGte, DB::table('order')->where('orderDate', '>=', '2026-09-01')->count());
        $this->assertSame(0, DB::table('invoice')->where('invoiceDate', '<', '2026-09-01')->count());
        $this->assertSame(0, DB::table('driver_salary')->where('endDate', '<', '2026-09-01')->count());
        $this->assertSame(0, DB::table('driver_salary_detail')->count());
        $this->assertSame(0, DB::table('cash_old')->where('date', '<', '2026-09-01')->count());

        // 2. Activity log Purchase & Maintenance < 2026-09-01 tetap 100% utuh, sedangkan Order/Invoice = 0
        $this->assertSame(
            $beforePurchaseActivityLogs,
            DB::table('activity_log')
                ->where('created_at', '<', '2026-09-01 00:00:00')
                ->where('subject_type', 'App\\Models\\Purchasing\\Purchase')
                ->count()
        );
        $this->assertSame(
            $beforeMaintenanceActivityLogs,
            DB::table('activity_log')
                ->where('created_at', '<', '2026-09-01 00:00:00')
                ->where('subject_type', 'App\\Models\\Warehouse\\Maintenance')
                ->count()
        );
        $this->assertSame(
            0,
            DB::table('activity_log')
                ->where('created_at', '<', '2026-09-01 00:00:00')
                ->whereIn('subject_type', [
                    'App\\Models\\Operational\\Order',
                    'App\\Models\\Finance\\Invoice',
                    'App\\Models\\Mutation',
                ])
                ->count()
        );

        // 3. Mixed invoices ter-rekalkulasi akurat dan tidak overpayment
        foreach ($mixedInvoiceCodes as $invCode) {
            $invoice = Invoice::with(['details.order.cost', 'customer'])->where('code', $invCode)->first();
            $this->assertNotNull($invoice, "Mixed invoice {$invCode} seharusnya tetap ada.");

            $expected = $invoiceService->calculateInvoiceAmount($invoice);
            $this->assertSame((int) $expected['subtotal'], (int) $invoice->invoiceAmount);
            $this->assertSame((int) $expected['ppn'], (int) $invoice->ppnAmount);
            $this->assertSame((int) $expected['pph'], (int) $invoice->pphAmount);

            $paid = (float) DB::table('invoice_payment')->where('invoiceCode', $invCode)->whereNull('deleted_at')->sum('amount');
            $claim = (float) DB::table('invoice_payment_claim')->where('invoiceCode', $invCode)->whereNull('deleted_at')->sum('amount');
            $this->assertLessThanOrEqual((float) $expected['total'] + 1.0, $paid + $claim);
        }

        // 4. Pembayaran vendor dengan typo tanggal < Sep 2026 pada order >= Sep 2026 tetap terlindungi
        $this->assertTrue(
            DB::table('vendor_payment')->where('orderCode', 'ORD-26092600016')->exists(),
            'Vendor payment milik order >= 2026-09-01 tidak boleh terhapus walau tanggal bayarnya typo.'
        );

        // 5. live_mutation 100% sinkron dengan SUM(mutation) aktif untuk semua rekening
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

        foreach (DB::table('live_mutation')->whereNull('deleted_at')->get() as $lm) {
            $agg = $aggregates->get($lm->userBankCode);
            $expectedIn = round((float) ($agg->total_in ?? 0), 2);
            $expectedOut = round((float) ($agg->total_out ?? 0), 2);
            $this->assertEqualsWithDelta($expectedIn, (float) $lm->debit, 0.01);
            $this->assertEqualsWithDelta($expectedOut, (float) $lm->credit, 0.01);
            $this->assertEqualsWithDelta(round($expectedIn - $expectedOut, 2), (float) $lm->balance, 0.01);
        }
    }

    public function test_execute_purge_handles_optional_production_tables(): void
    {
        $userBankCode = DB::table('user_bank')->whereNull('deleted_at')->value('code');
        $this->assertNotNull($userBankCode);

        $customerCode = DB::table('customer')->whereNull('deleted_at')->value('code');
        $fleetCompanyCode = DB::table('fleet_company')->whereNull('deleted_at')->value('code');

        // 1. Expense & Transfer Fund (< cutoff vs >= cutoff)
        $mutExpOld = 'FMT-TEST-EXP-OLD';
        $mutExpNew = 'FMT-TEST-EXP-NEW';
        $mutTrfOld = 'FMT-TEST-TRF-OLD';
        $mutTrfNew = 'FMT-TEST-TRF-NEW';

        DB::table('mutation')->insert([
            [
                'id' => (string) Str::uuid(),
                'code' => $mutExpOld,
                'userBankCode' => $userBankCode,
                'date' => '2026-08-15 10:00:00',
                'description' => 'Expense Lama',
                'nominal' => 500000,
                'type' => 'Out',
                'transactionTypeCode' => TransactionPurgeService::MUTATION_TYPES_EXPENSE[0],
                'created_at' => '2026-08-15 10:00:00',
                'updated_at' => '2026-08-15 10:00:00',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => $mutExpNew,
                'userBankCode' => $userBankCode,
                'date' => '2026-09-15 10:00:00',
                'description' => 'Expense Baru',
                'nominal' => 250000,
                'type' => 'Out',
                'transactionTypeCode' => TransactionPurgeService::MUTATION_TYPES_EXPENSE[0],
                'created_at' => '2026-09-15 10:00:00',
                'updated_at' => '2026-09-15 10:00:00',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => $mutTrfOld,
                'userBankCode' => $userBankCode,
                'date' => '2026-08-20 10:00:00',
                'description' => 'Transfer Lama',
                'nominal' => 1000000,
                'type' => 'Out',
                'transactionTypeCode' => TransactionPurgeService::MUTATION_TYPE_TRANSFER_FUND,
                'created_at' => '2026-08-20 10:00:00',
                'updated_at' => '2026-08-20 10:00:00',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => $mutTrfNew,
                'userBankCode' => $userBankCode,
                'date' => '2026-09-20 10:00:00',
                'description' => 'Transfer Baru',
                'nominal' => 750000,
                'type' => 'Out',
                'transactionTypeCode' => TransactionPurgeService::MUTATION_TYPE_TRANSFER_FUND,
                'created_at' => '2026-09-20 10:00:00',
                'updated_at' => '2026-09-20 10:00:00',
            ],
        ]);

        DB::table('expense')->insert([
            [
                'id' => (string) Str::uuid(),
                'code' => 'EXP-TEST-OLD',
                'mutationCode' => $mutExpOld,
                'created_at' => '2026-08-15 10:00:00',
                'updated_at' => '2026-08-15 10:00:00',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'EXP-TEST-NEW',
                'mutationCode' => $mutExpNew,
                'created_at' => '2026-09-15 10:00:00',
                'updated_at' => '2026-09-15 10:00:00',
            ],
        ]);

        DB::table('transfer_fund')->insert([
            [
                'id' => (string) Str::uuid(),
                'code' => 'TRF-TEST-OLD',
                'mutationCode' => $mutTrfOld,
                'type' => 'Out',
                'sender' => $userBankCode,
                'receiver' => $userBankCode,
                'created_at' => '2026-08-20 10:00:00',
                'updated_at' => '2026-08-20 10:00:00',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'TRF-TEST-NEW',
                'mutationCode' => $mutTrfNew,
                'type' => 'Out',
                'sender' => $userBankCode,
                'receiver' => $userBankCode,
                'created_at' => '2026-09-20 10:00:00',
                'updated_at' => '2026-09-20 10:00:00',
            ],
        ]);

        // 2. Bon UJT, Commission Report, Tax Deduction, Vendor Tax Deduction (< cutoff vs >= cutoff)
        DB::table('bon_ujt')->insert([
            [
                'id' => (string) Str::uuid(),
                'code' => 'BON-TEST-OLD',
                'bon' => 'BON-OLD',
                'date' => '2026-08-10',
                'time' => '09:00:00',
                'created_at' => '2026-08-10 09:00:00',
                'updated_at' => '2026-08-10 09:00:00',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'BON-TEST-NEW',
                'bon' => 'BON-NEW',
                'date' => '2026-09-10',
                'time' => '09:00:00',
                'created_at' => '2026-09-10 09:00:00',
                'updated_at' => '2026-09-10 09:00:00',
            ],
        ]);

        DB::table('commission_report')->insert([
            [
                'id' => (string) Str::uuid(),
                'code' => 'CMR-TEST-OLD',
                'recipientName' => 'Test Lama',
                'startDate' => '2026-08-01',
                'endDate' => '2026-08-31',
                'totalCommission' => 100000,
                'totalAdjustment' => 0,
                'grandTotal' => 100000,
                'created_at' => '2026-08-31 10:00:00',
                'updated_at' => '2026-08-31 10:00:00',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'CMR-TEST-NEW',
                'recipientName' => 'Test Baru',
                'startDate' => '2026-09-01',
                'endDate' => '2026-09-30',
                'totalCommission' => 200000,
                'totalAdjustment' => 0,
                'grandTotal' => 200000,
                'created_at' => '2026-09-30 10:00:00',
                'updated_at' => '2026-09-30 10:00:00',
            ],
        ]);

        DB::table('tax_deduction')->insert([
            [
                'id' => (string) Str::uuid(),
                'code' => 'TAX-TEST-OLD',
                'customerCode' => $customerCode,
                'withholding_tax_number' => 'BUPOT-OLD',
                'withholding_tax_amount' => 100000,
                'withholding_tax_date' => '2026-08-25',
                'created_at' => '2026-08-25 10:00:00',
                'updated_at' => '2026-08-25 10:00:00',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'TAX-TEST-NEW',
                'customerCode' => $customerCode,
                'withholding_tax_number' => 'BUPOT-NEW',
                'withholding_tax_amount' => 200000,
                'withholding_tax_date' => '2026-09-25',
                'created_at' => '2026-09-25 10:00:00',
                'updated_at' => '2026-09-25 10:00:00',
            ],
        ]);

        DB::table('vendor_tax_deduction')->insert([
            [
                'id' => (string) Str::uuid(),
                'code' => 'VTAX-TEST-OLD',
                'fleetCompanyCode' => $fleetCompanyCode,
                'withholding_tax_number' => 'VBUPOT-OLD',
                'withholding_tax_amount' => 100000,
                'withholding_tax_date' => '2026-08-25',
                'created_at' => '2026-08-25 10:00:00',
                'updated_at' => '2026-08-25 10:00:00',
            ],
            [
                'id' => (string) Str::uuid(),
                'code' => 'VTAX-TEST-NEW',
                'fleetCompanyCode' => $fleetCompanyCode,
                'withholding_tax_number' => 'VBUPOT-NEW',
                'withholding_tax_amount' => 200000,
                'withholding_tax_date' => '2026-09-25',
                'created_at' => '2026-09-25 10:00:00',
                'updated_at' => '2026-09-25 10:00:00',
            ],
        ]);

        /** @var TransactionPurgeService $service */
        $service = app(TransactionPurgeService::class);
        $service->execute('2026-09-01');

        // Semua record < 2026-09-01 terhapus
        $this->assertFalse(DB::table('expense')->where('code', 'EXP-TEST-OLD')->exists());
        $this->assertFalse(DB::table('transfer_fund')->where('code', 'TRF-TEST-OLD')->exists());
        $this->assertFalse(DB::table('mutation')->where('code', $mutExpOld)->exists());
        $this->assertFalse(DB::table('mutation')->where('code', $mutTrfOld)->exists());
        $this->assertFalse(DB::table('bon_ujt')->where('code', 'BON-TEST-OLD')->exists());
        $this->assertFalse(DB::table('commission_report')->where('code', 'CMR-TEST-OLD')->exists());
        $this->assertFalse(DB::table('tax_deduction')->where('code', 'TAX-TEST-OLD')->exists());
        $this->assertFalse(DB::table('vendor_tax_deduction')->where('code', 'VTAX-TEST-OLD')->exists());

        // Semua record >= 2026-09-01 dipertahankan
        $this->assertTrue(DB::table('expense')->where('code', 'EXP-TEST-NEW')->exists());
        $this->assertTrue(DB::table('transfer_fund')->where('code', 'TRF-TEST-NEW')->exists());
        $this->assertTrue(DB::table('mutation')->where('code', $mutExpNew)->exists());
        $this->assertTrue(DB::table('mutation')->where('code', $mutTrfNew)->exists());
        $this->assertTrue(DB::table('bon_ujt')->where('code', 'BON-TEST-NEW')->exists());
        $this->assertTrue(DB::table('commission_report')->where('code', 'CMR-TEST-NEW')->exists());
        $this->assertTrue(DB::table('tax_deduction')->where('code', 'TAX-TEST-NEW')->exists());
        $this->assertTrue(DB::table('vendor_tax_deduction')->where('code', 'VTAX-TEST-NEW')->exists());
    }
}
