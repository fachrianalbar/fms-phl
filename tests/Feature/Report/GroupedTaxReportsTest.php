<?php

namespace Tests\Feature\Report;

use App\Models\Finance\Invoice;
use App\Models\Finance\TaxDeduction;
use App\Models\Finance\TaxDeductionDetail;
use App\Models\Finance\VendorPayment;
use App\Models\Finance\VendorTaxDeduction;
use App\Models\Finance\VendorTaxDeductionDetail;
use App\Models\Master\Customer;
use App\Models\Master\Fleet;
use App\Models\Master\FleetCompany;
use App\Models\Operational\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

class GroupedTaxReportsTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->where('roleCode', 'SPRADMIN')->first()
            ?? User::query()->create([
                'code' => 'TST-GTR-ADMIN',
                'name' => 'Test Super Admin',
                'username' => 'tst_gtr_'.uniqid(),
                'password' => 'password',
                'roleCode' => 'SPRADMIN',
                'languange' => 'id',
            ]);
    }

    public function test_grouped_tax_report_menus_and_role_permissions_are_registered(): void
    {
        $factoryMenu = DB::table('menu')
            ->where('code', 'REPORT_FACTORY_TAX')
            ->where('parentCode', 'REPORT')
            ->whereNull('deleted_at')
            ->first();
        $vendorMenu = DB::table('menu')
            ->where('code', 'REPORT_VENDOR_TAX')
            ->where('parentCode', 'REPORT')
            ->whereNull('deleted_at')
            ->first();

        $this->assertNotNull($factoryMenu);
        $this->assertSame('Laporan Pajak Pabrik', $factoryMenu->nama);
        $this->assertSame('report/factory-tax-report', $factoryMenu->url);

        $this->assertNotNull($vendorMenu);
        $this->assertSame('Laporan Pajak Vendor', $vendorMenu->nama);
        $this->assertSame('report/vendor-tax-report', $vendorMenu->url);

        // Menu input lama tetap utuh di bawah parent TAX
        $taxMenus = DB::table('menu')
            ->where('parentCode', 'TAX')
            ->whereNull('deleted_at')
            ->pluck('code')
            ->all();
        $this->assertContains('FACTORY_TAX_REPORT', $taxMenus);
        $this->assertContains('VENDOR_TAX_REPORT', $taxMenus);

        $srcFactoryRoles = DB::table('role_menu')
            ->where('menuCode', 'FACTORY_TAX_REPORT')
            ->whereNull('deleted_at')
            ->pluck('roleCode')
            ->unique();
        foreach ($srcFactoryRoles as $roleCode) {
            $this->assertTrue(
                DB::table('role_menu')->where('roleCode', $roleCode)->where('menuCode', 'REPORT_FACTORY_TAX')->whereNull('deleted_at')->exists(),
                "Role {$roleCode} harus memiliki akses REPORT_FACTORY_TAX."
            );
            $this->assertTrue(
                DB::table('role_menu')->where('roleCode', $roleCode)->where('menuCode', 'REPORT')->whereNull('deleted_at')->exists(),
                "Role {$roleCode} harus memiliki akses parent REPORT."
            );
        }

        $srcVendorRoles = DB::table('role_menu')
            ->where('menuCode', 'VENDOR_TAX_REPORT')
            ->whereNull('deleted_at')
            ->pluck('roleCode')
            ->unique();
        foreach ($srcVendorRoles as $roleCode) {
            $this->assertTrue(
                DB::table('role_menu')->where('roleCode', $roleCode)->where('menuCode', 'REPORT_VENDOR_TAX')->whereNull('deleted_at')->exists(),
                "Role {$roleCode} harus memiliki akses REPORT_VENDOR_TAX."
            );
            $this->assertTrue(
                DB::table('role_menu')->where('roleCode', $roleCode)->where('menuCode', 'REPORT')->whereNull('deleted_at')->exists(),
                "Role {$roleCode} harus memiliki akses parent REPORT."
            );
        }
    }

    public function test_factory_and_vendor_tax_report_index_pages_return_200(): void
    {
        $this->actingAs($this->admin)
            ->get(route('report.factory-tax-report.index'))
            ->assertOk()
            ->assertSee('Laporan Pajak Pabrik')
            ->assertSee('Faktur Pajak')
            ->assertSee('Bukti Potong')
            ->assertSee('dt-factory-faktur', false)
            ->assertSee('dt-factory-bupot', false);

        $this->actingAs($this->admin)
            ->get(route('report.vendor-tax-report.index'))
            ->assertOk()
            ->assertSee('Laporan Pajak Vendor')
            ->assertSee('Faktur Pajak')
            ->assertSee('Bukti Potong')
            ->assertSee('dt-vendor-faktur', false)
            ->assertSee('dt-vendor-bupot', false);
    }

    public function test_factory_faktur_groups_by_trimmed_number_handles_multi_file_filter_and_out_of_range(): void
    {
        $custA = $this->createCustomer('GTR-FA', 'PT GTR Pabrik A', '01.111.222.3-444.000');
        $custB = $this->createCustomer('GTR-FB', 'PT GTR Pabrik B', '02.222.333.4-555.000');

        $fpNum = 'FP/GTR/2099/001';
        $fpNoFile = 'FP-GTR-NOFILE-2099';

        $this->createInvoice($custA->code, 'GTR-INV-1', 'INV/GTR/001', '2099-12-01', 1_000_000, [
            'tax_invoice_number' => '  '.$fpNum.'  ',
            'tax_invoice_file_name' => 'gtr-fp-1.pdf',
        ]);
        $this->createInvoice($custB->code, 'GTR-INV-2', 'INV/GTR/002', '2099-12-10', 2_000_000, [
            'tax_invoice_number' => strtolower($fpNum),
            'tax_invoice_file_name' => 'gtr-fp-2.pdf',
        ]);
        $this->createInvoice($custA->code, 'GTR-INV-3', 'INV/GTR/003', '2099-12-05', 500_000, [
            'tax_invoice_number' => $fpNoFile,
            'tax_invoice_file_name' => null,
        ]);
        // Invoice tanpa nomor faktur pajak tidak boleh tampil
        $this->createInvoice($custA->code, 'GTR-INV-4', 'INV/GTR/004', '2099-12-05', 300_000, [
            'tax_invoice_number' => null,
        ]);

        // Ambil periode tahun 2099 supaya terisolasi penuh dari data lain
        $res = $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('dt.report-factory-tax-faktur', [
                'startDate' => '2099-12-01',
                'endDate' => '2099-12-31',
            ]))
            ->assertOk();

        $res->assertJsonPath('stats.group_count', 2)
            ->assertJsonPath('stats.item_count', 3)
            ->assertJsonPath('stats.total_dpp', 3500000)
            ->assertJsonPath('stats.with_file_count', 1)
            ->assertJsonPath('stats.without_file_count', 1);

        $rows = collect($res->json('data'));
        $grouped = $rows->first(fn ($r) => stripos($r['tax_invoice_number'], $fpNum) !== false);
        $this->assertNotNull($grouped);
        $this->assertStringContainsString('Multi Pabrik', $grouped['tax_invoice_number']);
        $this->assertStringContainsString('Multi File', $grouped['tax_invoice_number']);
        $this->assertStringContainsString('2 Invoice', $grouped['invoice_count']);
        $this->assertSame('Rp 3.000.000', $grouped['total_dpp']);
        $this->assertSame('Rp 2.750.000', $grouped['total_dpp_lain']);
        $this->assertSame('Rp 330.000', $grouped['total_ppn']);
        $this->assertStringContainsString('Ada File (2)', $grouped['file_column']);

        // Filter status file
        $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('dt.report-factory-tax-faktur', [
                'startDate' => '2099-12-01',
                'endDate' => '2099-12-31',
                'fileStatus' => 'has_file',
            ]))
            ->assertOk()
            ->assertJsonPath('stats.group_count', 1);

        $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('dt.report-factory-tax-faktur', [
                'startDate' => '2099-12-01',
                'endDate' => '2099-12-31',
                'fileStatus' => 'no_file',
            ]))
            ->assertOk()
            ->assertJsonPath('stats.group_count', 1);

        // Filter tanggal memotong grup: 1 di dalam filter + 1 di luar filter
        $partial = $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('dt.report-factory-tax-faktur', [
                'startDate' => '2099-12-08',
                'endDate' => '2099-12-15',
            ]))
            ->assertOk()
            ->assertJsonPath('stats.group_count', 1)
            ->assertJsonPath('stats.item_count', 1)
            ->assertJsonPath('stats.total_dpp', 2000000);

        $this->assertStringContainsString('+1 di luar filter', $partial->json('data.0.tax_invoice_number'));

        $detail = $this->actingAs($this->admin)
            ->getJson(route('report.factory-tax-report.detail', [
                'tab' => 'faktur',
                'number' => $fpNum,
                'startDate' => '2099-12-08',
                'endDate' => '2099-12-15',
            ]))
            ->assertOk()
            ->assertJsonPath('data.out_of_filter_count', 1)
            ->assertJsonPath('data.totals.dpp', 2000000);

        $this->assertCount(1, $detail->json('data.items'));
        $this->assertSame('INV/GTR/002', $detail->json('data.items.0.invoice_number'));

        // Validasi parameter number
        $this->actingAs($this->admin)
            ->getJson(route('report.factory-tax-report.detail', ['tab' => 'faktur']))
            ->assertStatus(422);
        $this->actingAs($this->admin)
            ->getJson(route('report.factory-tax-report.detail', ['tab' => 'faktur', 'number' => 'TIDAK-ADA']))
            ->assertNotFound();
    }

    public function test_factory_bupot_groups_structured_and_legacy_without_double_counting(): void
    {
        $cust = $this->createCustomer('GTR-BP', 'PT GTR Bupot', '03.333.444.5-666.000');

        $inv1 = $this->createInvoice($cust->code, 'GTR-BI-1', 'INV/BP/001', '2099-11-01', 1_000_000);
        $inv2 = $this->createInvoice($cust->code, 'GTR-BI-2', 'INV/BP/002', '2099-11-02', 1_500_000);
        $inv3 = $this->createInvoice($cust->code, 'GTR-BI-3', 'INV/BP/003', '2099-11-03', 2_000_000);
        $inv4 = $this->createInvoice($cust->code, 'GTR-BI-4', 'INV/BP/004', '2099-11-04', 2_000_000);
        $inv5 = $this->createInvoice($cust->code, 'GTR-BI-5', 'INV/BP/005', '2099-11-05', 500_000, [
            'withholding_tax_number' => 'BP-LEG-2099',
            'withholding_tax_amount' => 75_000,
            'withholding_tax_date' => '2099-11-20',
        ]);

        // 1. Terstruktur dengan pph_amount per detail + file PDF (nomor mengandung "/")
        $td1 = TaxDeduction::create([
            'code' => 'GTR-TD-01',
            'customerCode' => $cust->code,
            'withholding_tax_number' => 'BP/2099/11/001',
            'withholding_tax_amount' => 250_000,
            'withholding_tax_date' => '2099-11-10',
            'file_name' => 'bupot-gtr-1.pdf',
        ]);
        TaxDeductionDetail::create(['code' => 'GTR-TDD-1', 'taxDeductionCode' => $td1->code, 'invoiceCode' => $inv1->code, 'pph_amount' => 100_000]);
        TaxDeductionDetail::create(['code' => 'GTR-TDD-2', 'taxDeductionCode' => $td1->code, 'invoiceCode' => $inv2->code, 'pph_amount' => 150_000]);

        // 2. Header-only (semua detail pph_amount = NULL) → nominal 200.000 harus dihitung TEPAT 1 kali
        $td2 = TaxDeduction::create([
            'code' => 'GTR-TD-02',
            'customerCode' => $cust->code,
            'withholding_tax_number' => 'BP-HDR-2099',
            'withholding_tax_amount' => 200_000,
            'withholding_tax_date' => '2099-11-15',
            'file_name' => null,
        ]);
        TaxDeductionDetail::create(['code' => 'GTR-TDD-3', 'taxDeductionCode' => $td2->code, 'invoiceCode' => $inv3->code, 'pph_amount' => null]);
        TaxDeductionDetail::create(['code' => 'GTR-TDD-4', 'taxDeductionCode' => $td2->code, 'invoiceCode' => $inv4->code, 'pph_amount' => null]);

        $res = $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('dt.report-factory-tax-bupot', [
                'startDate' => '2099-11-01',
                'endDate' => '2099-11-30',
            ]))
            ->assertOk();

        // Total PPh = 250.000 + 200.000 + 75.000 = 525.000 (bukan 725.000)
        $res->assertJsonPath('stats.group_count', 3)
            ->assertJsonPath('stats.item_count', 5)
            ->assertJsonPath('stats.total_pph', 525000)
            ->assertJsonPath('stats.with_file_count', 1)
            ->assertJsonPath('stats.without_file_count', 2);

        // Detail nomor dengan "/"
        $this->actingAs($this->admin)
            ->getJson(route('report.factory-tax-report.detail', [
                'tab' => 'bupot',
                'number' => 'BP/2099/11/001',
                'startDate' => '2099-11-01',
                'endDate' => '2099-11-30',
            ]))
            ->assertOk()
            ->assertJsonPath('data.totals.invoice_count', 2)
            ->assertJsonPath('data.totals.pph', 250000);

        // Detail header-only
        $hdrDetail = $this->actingAs($this->admin)
            ->getJson(route('report.factory-tax-report.detail', [
                'tab' => 'bupot',
                'number' => 'BP-HDR-2099',
                'startDate' => '2099-11-01',
                'endDate' => '2099-11-30',
            ]))
            ->assertOk()
            ->assertJsonPath('data.has_header_only_pph', true)
            ->assertJsonPath('data.totals.pph', 200000);
        $this->assertTrue($hdrDetail->json('data.items.0.pph_from_header'));
        $this->assertTrue($hdrDetail->json('data.items.1.pph_from_header'));

        // Detail legacy
        $this->actingAs($this->admin)
            ->getJson(route('report.factory-tax-report.detail', [
                'tab' => 'bupot',
                'number' => 'BP-LEG-2099',
                'startDate' => '2099-11-01',
                'endDate' => '2099-11-30',
            ]))
            ->assertOk()
            ->assertJsonPath('data.has_legacy', true)
            ->assertJsonPath('data.totals.pph', 75000)
            ->assertJsonPath('data.items.0.source', 'legacy')
            ->assertJsonPath('data.items.0.invoice_number', $inv5->invoiceNumber);
    }

    public function test_vendor_faktur_and_bupot_grouping_and_detail(): void
    {
        $vendor = FleetCompany::create([
            'code' => 'GTR-VEND-1',
            'name' => 'PT GTR Vendor Logistik',
            'type' => 'External',
            'npwp' => '09.999.888.7-111.000',
        ]);
        $fleet = Fleet::create([
            'code' => 'GTR-FLT-1',
            'fleetCompanyCode' => $vendor->code,
            'plateNumber' => 'B 9999 GTR',
        ]);

        $vp1 = $this->createVendorPayment($fleet->code, 'GTR-ORD-1', 'GTR-VP-1', 'NOTA/GTR/001', '2099-10-05', 1_200_000, [
            'tax_invoice_number' => 'FPV/2099/001',
            'tax_invoice_file_name' => 'fpv-1.pdf',
        ]);
        $vp2 = $this->createVendorPayment($fleet->code, 'GTR-ORD-2', 'GTR-VP-2', 'NOTA/GTR/002', '2099-10-10', 800_000, [
            'tax_invoice_number' => '  fpv/2099/001 ',
            'tax_invoice_file_name' => 'fpv-2.pdf',
        ]);
        $vp3 = $this->createVendorPayment($fleet->code, 'GTR-ORD-3', 'GTR-VP-3', 'NOTA/GTR/003', '2099-10-12', 400_000, [
            'withholding_tax_number' => 'BPV-LEG-2099',
            'withholding_tax_amount' => 40_000,
            'withholding_tax_date' => '2099-10-20',
        ]);

        // Header-only vendor bupot (2 nota, total header 120.000 → dihitung 1x)
        $vtd = VendorTaxDeduction::create([
            'code' => 'GTR-VTD-1',
            'fleetCompanyCode' => $vendor->code,
            'withholding_tax_number' => 'BPV/2099/10/001',
            'withholding_tax_amount' => 120_000,
            'withholding_tax_date' => '2099-10-18',
            'file_name' => 'bpv-1.pdf',
        ]);
        VendorTaxDeductionDetail::create(['code' => 'GTR-VTDD-1', 'vendorTaxDeductionCode' => $vtd->code, 'vendorPaymentId' => $vp1->id, 'pph_amount' => null]);
        VendorTaxDeductionDetail::create(['code' => 'GTR-VTDD-2', 'vendorTaxDeductionCode' => $vtd->code, 'vendorPaymentId' => $vp2->id, 'pph_amount' => null]);

        // Faktur Pajak Vendor (tanpa DPP Lain & PPN)
        $fakturRes = $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('dt.report-vendor-tax-faktur', [
                'startDate' => '2099-10-01',
                'endDate' => '2099-10-31',
            ]))
            ->assertOk()
            ->assertJsonPath('stats.group_count', 1)
            ->assertJsonPath('stats.item_count', 2)
            ->assertJsonPath('stats.total_dpp', 2000000)
            ->assertJsonPath('stats.with_file_count', 1);

        $this->assertArrayNotHasKey('total_ppn', $fakturRes->json('stats'));
        $this->assertArrayNotHasKey('total_dpp_lain', $fakturRes->json('stats'));
        $this->assertStringContainsString('Multi File', $fakturRes->json('data.0.tax_invoice_number'));

        // Bukti Potong Vendor: 120.000 (header-only 1x) + 40.000 (legacy) = 160.000
        $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('dt.report-vendor-tax-bupot', [
                'startDate' => '2099-10-01',
                'endDate' => '2099-10-31',
            ]))
            ->assertOk()
            ->assertJsonPath('stats.group_count', 2)
            ->assertJsonPath('stats.item_count', 3)
            ->assertJsonPath('stats.total_pph', 160000)
            ->assertJsonPath('stats.with_file_count', 1)
            ->assertJsonPath('stats.without_file_count', 1);

        // Detail endpoint untuk nomor ber-slash
        $this->actingAs($this->admin)
            ->getJson(route('report.vendor-tax-report.detail', [
                'tab' => 'faktur',
                'number' => 'FPV/2099/001',
                'startDate' => '2099-10-01',
                'endDate' => '2099-10-31',
            ]))
            ->assertOk()
            ->assertJsonPath('data.totals.nota_count', 2)
            ->assertJsonPath('data.totals.dpp', 2000000);

        $this->actingAs($this->admin)
            ->getJson(route('report.vendor-tax-report.detail', [
                'tab' => 'bupot',
                'number' => 'BPV/2099/10/001',
                'startDate' => '2099-10-01',
                'endDate' => '2099-10-31',
            ]))
            ->assertOk()
            ->assertJsonPath('data.has_header_only_pph', true)
            ->assertJsonPath('data.totals.pph', 120000);

        $this->assertNotNull($vp3->id);
    }

    public function test_datatable_global_search_covers_group_nested_numbers_and_status_badges(): void
    {
        $cust = $this->createCustomer('GTR-SRCH', 'PT Cari Faktur Nusantara', '99.888.777.6-555.000');

        $this->createInvoice($cust->code, 'GTR-SI-1', 'INV-NESTED-999', '2099-09-01', 1_500_000, [
            'tax_invoice_number' => 'FP/SEARCH/001',
            'tax_invoice_file_name' => 'search-1.pdf',
        ]);
        $this->createInvoice($cust->code, 'GTR-SI-2', 'INV-NOFILE-888', '2099-09-02', 600_000, [
            'tax_invoice_number' => 'FP/SEARCH/002',
            'tax_invoice_file_name' => null,
            'withholding_tax_number' => 'BP-SRCH-LEG',
            'withholding_tax_amount' => 12_000,
            'withholding_tax_date' => '2099-09-10',
        ]);

        $base = ['startDate' => '2099-09-01', 'endDate' => '2099-09-30'];

        foreach ([
            'FP/SEARCH/001' => 1,
            'PT Cari Faktur' => 2,
            '99.888.777' => 2,
            'INV-NESTED-999' => 1,
            '1500000' => 1,
            '1.500.000' => 1,
            'Ada File' => 1,
            'Belum Upload' => 1,
            'TIDAK-ADA-XYZ' => 0,
        ] as $keyword => $expectedCount) {
            $this->actingAs($this->admin)
                ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
                ->getJson(route('dt.report-factory-tax-faktur', array_merge($base, [
                    'search' => ['value' => $keyword],
                ])))
                ->assertOk()
                ->assertJsonPath('stats.group_count', $expectedCount);
        }

        // Pencarian "Legacy" pada tab Bukti Potong
        $this->actingAs($this->admin)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->getJson(route('dt.report-factory-tax-bupot', array_merge($base, [
                'search' => ['value' => 'Legacy'],
            ])))
            ->assertOk()
            ->assertJsonPath('stats.group_count', 1);
    }

    public function test_grouped_excel_and_pdf_exports_succeed_for_all_tabs(): void
    {
        $cust = $this->createCustomer('GTR-EXP', 'PT Export Pajak', '11.222.333.4-555.000');
        $inv1 = $this->createInvoice($cust->code, 'GTR-EI-1', 'INV-EXP-001', '2099-08-01', 1_000_000, [
            'tax_invoice_number' => 'FP-EXP-2099',
            'tax_invoice_file_name' => 'fp-exp.pdf',
            'withholding_tax_number' => 'BP-EXP-2099',
            'withholding_tax_amount' => 20_000,
            'withholding_tax_date' => '2099-08-15',
        ]);
        $this->createInvoice($cust->code, 'GTR-EI-2', 'INV-EXP-002', '2099-08-02', 500_000, [
            'tax_invoice_number' => 'FP-EXP-2099',
        ]);

        $vendor = FleetCompany::create(['code' => 'GTR-EV-1', 'name' => 'PT Vendor Export', 'type' => 'External', 'npwp' => '22.333.444.5-666.000']);
        $fleet = Fleet::create(['code' => 'GTR-EF-1', 'fleetCompanyCode' => $vendor->code, 'plateNumber' => 'B 8888 EXP']);
        $this->createVendorPayment($fleet->code, 'GTR-EO-1', 'GTR-EVP-1', 'NOTA-EXP-001', '2099-08-05', 900_000, [
            'tax_invoice_number' => 'FPV-EXP-2099',
            'withholding_tax_number' => 'BPV-EXP-2099',
            'withholding_tax_amount' => 18_000,
            'withholding_tax_date' => '2099-08-20',
        ]);

        $range = ['startDate' => '2099-08-01', 'endDate' => '2099-08-31'];

        $excelCases = [
            [route('report.factory-tax-report.excel', array_merge(['tab' => 'faktur'], $range)), ['FP-EXP-2099', 'INV-EXP-001', 'INV-EXP-002', 'GRAND TOTAL']],
            [route('report.factory-tax-report.excel', array_merge(['tab' => 'bupot'], $range)), ['BP-EXP-2099', $inv1->invoiceNumber, 'GRAND TOTAL']],
            [route('report.vendor-tax-report.excel', array_merge(['tab' => 'faktur'], $range)), ['FPV-EXP-2099', 'NOTA-EXP-001', 'GRAND TOTAL']],
            [route('report.vendor-tax-report.excel', array_merge(['tab' => 'bupot'], $range)), ['BPV-EXP-2099', 'NOTA-EXP-001', 'GRAND TOTAL']],
        ];

        foreach ($excelCases as [$url, $expectedStrings]) {
            $response = $this->actingAs($this->admin)->get($url)->assertOk();
            $baseResponse = $response->baseResponse;
            $this->assertInstanceOf(BinaryFileResponse::class, $baseResponse);

            $spreadsheet = IOFactory::load($baseResponse->getFile()->getPathname());
            $flatText = collect($spreadsheet->getActiveSheet()->toArray())
                ->flatten()
                ->filter(fn ($v) => $v !== null && $v !== '')
                ->implode(' ');

            foreach ($expectedStrings as $needle) {
                $this->assertStringContainsString($needle, $flatText);
            }
        }

        $pdfUrls = [
            route('report.factory-tax-report.pdf', array_merge(['tab' => 'faktur'], $range)),
            route('report.factory-tax-report.pdf', array_merge(['tab' => 'bupot'], $range)),
            route('report.vendor-tax-report.pdf', array_merge(['tab' => 'faktur'], $range)),
            route('report.vendor-tax-report.pdf', array_merge(['tab' => 'bupot'], $range)),
        ];

        foreach ($pdfUrls as $url) {
            $pdf = $this->actingAs($this->admin)->get($url)->assertOk();
            $this->assertSame('application/pdf', $pdf->headers->get('Content-Type'));
            $this->assertStringStartsWith('%PDF-', $pdf->getContent());
        }
    }

    private function createCustomer(string $code, string $name, string $npwp): Customer
    {
        return Customer::create([
            'code' => $code,
            'name' => $name,
            'npwp' => $npwp,
            'billingAddress' => 'Jl. Test No. 1',
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function createInvoice(string $customerCode, string $code, string $invoiceNumber, string $invoiceDate, int $dpp, array $extra = []): Invoice
    {
        return Invoice::create(array_merge([
            'code' => $code,
            'customerCode' => $customerCode,
            'invoiceNumber' => $invoiceNumber,
            'invoiceDate' => $invoiceDate,
            'routeAmount' => $dpp,
            'onChargeAmount' => 0,
            'invoiceAmount' => $dpp,
            'status' => 0,
        ], $extra));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function createVendorPayment(string $fleetCode, string $orderCode, string $vpCode, string $notaNumber, string $date, int $amount, array $extra = []): VendorPayment
    {
        Order::create([
            'code' => $orderCode,
            'fleetCode' => $fleetCode,
            'orderDate' => $date,
            'qty' => 10,
            'price' => 100_000,
            'vendorPriceSingle' => 90_000,
            'personalVendorPriceSingle' => 0,
        ]);

        return VendorPayment::create(array_merge([
            'code' => $vpCode,
            'orderCode' => $orderCode,
            'nota_number' => $notaNumber,
            'date' => $date,
            'amount' => $amount,
        ], $extra));
    }
}
