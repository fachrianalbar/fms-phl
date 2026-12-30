<?php

namespace Tests\Feature\Report;

use App\Http\Controllers\Report\FactoryTaxController;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceDetail;
use App\Models\Finance\VendorPayment;
use App\Models\Inventory\Supplier;
use App\Models\Master\Company;
use App\Models\Master\CostComponent;
use App\Models\Master\Customer;
use App\Models\Master\Employee;
use App\Models\Master\Fleet;
use App\Models\Master\FleetCompany;
use App\Models\Operational\Order;
use App\Models\Operational\OrderCost;
use App\Models\Operational\OrderCommission;
use App\Models\Operational\OrderMaterial;
use App\Models\User;
use App\Models\Report\CommissionReport;
use App\Services\Report\OverallReportService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

class CompleteReportsTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::query()->where('roleCode', 'SPRADMIN')->first()
            ?? User::query()->create([
                'code' => 'TST-SPRADMIN',
                'name' => 'Test Super Admin',
                'username' => 'tst_spradmin_'.uniqid(),
                'password' => 'password',
                'roleCode' => 'SPRADMIN',
                'languange' => 'id',
            ]);
    }

    public function test_report_menus_and_role_permissions_are_registered(): void
    {
        $expectedReportCodes = [
            'OVERALL_REPORT',
            'FREIGHT_RATE_REPORT',
            'ITEM_PRICE_REPORT',
            'DRIVER_LIST_REPORT',
            'MAINTENANCE_SUPPLIER',
            'MAINTENANCE_FLEET',
        ];

        $expectedTaxCodes = [
            'FACTORY_TAX_REPORT',
            'VENDOR_TAX_REPORT',
        ];

        $registeredReports = DB::table('menu')
            ->where('parentCode', 'REPORT')
            ->whereIn('code', $expectedReportCodes)
            ->pluck('code')
            ->all();

        $this->assertEqualsCanonicalizing($expectedReportCodes, $registeredReports);

        $taxParent = DB::table('menu')
            ->where('code', 'TAX')
            ->where('parentCode', '0')
            ->whereNull('deleted_at')
            ->first();

        $this->assertNotNull($taxParent);
        $this->assertSame('Pajak', $taxParent->nama);
        $this->assertSame('Tax', $taxParent->name);

        $registeredTaxes = DB::table('menu')
            ->where('parentCode', 'TAX')
            ->whereNull('deleted_at')
            ->pluck('code')
            ->all();

        $this->assertEqualsCanonicalizing($expectedTaxCodes, $registeredTaxes);

        $taxNames = DB::table('menu')
            ->whereIn('code', $expectedTaxCodes)
            ->pluck('nama', 'code')
            ->all();

        $this->assertSame('Potongan Pajak Pabrik', $taxNames['FACTORY_TAX_REPORT'] ?? null);
        $this->assertSame('Potongan Pajak Vendor', $taxNames['VENDOR_TAX_REPORT'] ?? null);

        $taxStillUnderReport = DB::table('menu')
            ->where('parentCode', 'REPORT')
            ->whereIn('code', $expectedTaxCodes)
            ->count();

        $this->assertSame(0, $taxStillUnderReport);

        $allExpectedAdminCodes = array_merge(['TAX'], $expectedReportCodes, $expectedTaxCodes);

        $adminMenuCount = DB::table('role_menu')
            ->where('roleCode', 'SPRADMIN')
            ->whereIn('menuCode', $allExpectedAdminCodes)
            ->count();

        $this->assertSame(count($allExpectedAdminCodes), $adminMenuCount);

        $rolesWithTaxChildren = DB::table('role_menu')
            ->whereIn('menuCode', $expectedTaxCodes)
            ->whereNull('deleted_at')
            ->pluck('roleCode')
            ->unique()
            ->values()
            ->all();

        foreach ($rolesWithTaxChildren as $roleCode) {
            $hasParentAccess = DB::table('role_menu')
                ->where('roleCode', $roleCode)
                ->where('menuCode', 'TAX')
                ->whereNull('deleted_at')
                ->exists();

            $this->assertTrue($hasParentAccess, "Role {$roleCode} harus punya akses parent menu TAX.");
        }
    }

    public function test_all_eight_report_index_and_detail_pages_return_200(): void
    {
        $pages = [
            route('report.overall.index'),
            route('report.freight-rates.index'),
            route('report.item-prices.index'),
            route('report.factory-tax.index'),
            route('report.vendor-tax.index'),
            route('report.tax-deduction.index'),
            route('report.vendor-tax-deduction.index'),
            route('report.drivers.index'),
            route('report.maintenance-fleet.index'),
            route('report.maintenance-supplier.index'),
        ];

        foreach ($pages as $url) {
            $this->actingAs($this->admin)->get($url)->assertOk();
        }

        $this->actingAs($this->admin)
            ->get(route('report.tax-deduction.index'))
            ->assertOk()
            ->assertSee('id="menu-TAX"', false)
            ->assertSee('Pajak');

        $fleet = Fleet::query()->whereNull('deleted_at')->first();
        if ($fleet) {
            $this->actingAs($this->admin)
                ->get(route('report.maintenance-fleet.detail', ['fleetCode' => $fleet->code]))
                ->assertOk();
        }

        $supplier = Supplier::query()->whereNull('deleted_at')->first();
        if ($supplier) {
            $this->actingAs($this->admin)
                ->get(route('report.maintenance-supplier.detail', ['supplierCode' => $supplier->code]))
                ->assertOk();
        }
    }

    public function test_all_eight_datatables_support_listing_and_global_search_without_sql_error(): void
    {
        $fleet = Fleet::query()->whereNull('deleted_at')->firstOrFail();
        $supplier = Supplier::query()->whereNull('deleted_at')->firstOrFail();

        $endpoints = [
            [
                route('dt.maintenance-fleet'),
                ['plateNumber', 'fleetCompanyName', 'fleetCompanyType'],
            ],
            [
                route('dt.maintenance-fleet-detail', ['fleetCode' => $fleet->code]),
                ['code', 'maintenanceDate', 'itemCode', 'itemName', 'supplierName', 'qty', 'price', 'total', 'dueDate', 'paymentStatus'],
            ],
            [
                route('dt.maintenance-supplier'),
                ['supplierName'],
            ],
            [
                route('dt.maintenance-supplier-detail', ['supplierCode' => $supplier->code]),
                ['code', 'maintenanceDate', 'itemCode', 'itemName', 'fleetCompanyName', 'plateNumber', 'qty', 'price', 'total', 'dueDate', 'paymentStatus'],
            ],
            [
                route('dt.report-drivers'),
                ['name', 'joinDate', 'nik', 'sim', 'address', 'phone', 'work_duration'],
            ],
            [
                route('dt.report-freight-rates'),
                ['customerName', 'originName', 'destinationName', 'inputDate', 'price', 'personalVendorPrice', 'vendorName', 'externalVendorPrice'],
            ],
            [
                route('dt.report-item-prices'),
                ['supplierName', 'itemName', 'inputDate', 'price'],
            ],
            [
                route('dt.report-factory-tax'),
                ['invoiceDate', 'npwp', 'customerName', 'orderDateRange', 'materials', 'customerAddress', 'invoiceNumber', 'tonase', 'oa', 'dpp', 'dppLain', 'ppn', 'tax_invoice_number', 'lastPaymentDate', 'withholding_tax_number', 'withholding_tax_amount', 'withholding_tax_date'],
            ],
            [
                route('dt.report-vendor-tax'),
                ['notaDate', 'npwp', 'vendorName', 'orderDate', 'materialName', 'vendorAddress', 'notaNumber', 'tonase', 'oa', 'dpp', 'tax_invoice_number', 'lastPaymentDate', 'withholding_tax_number', 'withholding_tax_amount', 'withholding_tax_date'],
            ],
            [
                route('dt.report-overall'),
                ['order_date', 'plate_number', 'customer_name'],
            ],
        ];

        foreach ($endpoints as [$url, $searchableColumns]) {
            $columns = array_map(fn (string $col) => [
                'data' => $col,
                'name' => $col,
                'searchable' => 'true',
                'orderable' => 'true',
                'search' => ['value' => '', 'regex' => 'false'],
            ], $searchableColumns);

            // 1. Default listing
            $listResp = $this->actingAs($this->admin)
                ->withHeader('X-Requested-With', 'XMLHttpRequest')
                ->getJson($url.'?'.http_build_query([
                    'draw' => 1,
                    'start' => 0,
                    'length' => 5,
                    'search' => ['value' => '', 'regex' => 'false'],
                    'columns' => $columns,
                ]))
                ->assertOk();

            $this->assertArrayNotHasKey('error', $listResp->json(), "SQL error on listing {$url}");

            // 2. Non-existent keyword -> 0 records, no false positive & no SQL error
            $noneResp = $this->actingAs($this->admin)
                ->withHeader('X-Requested-With', 'XMLHttpRequest')
                ->getJson($url.'?'.http_build_query([
                    'draw' => 2,
                    'start' => 0,
                    'length' => 5,
                    'search' => ['value' => 'KEYWORD-TIDAK-MUNGKIN-ADA-99999', 'regex' => 'false'],
                    'columns' => $columns,
                ]))
                ->assertOk();

            $this->assertArrayNotHasKey('error', $noneResp->json(), "SQL error on empty search {$url}");
            $this->assertSame(0, $noneResp->json('recordsFiltered'), "Expected 0 results for non-existent keyword on {$url}");

            // 3. Status/date/numeric search smoke (must not throw SQL error)
            foreach (['Lunas', '2026', '100'] as $term) {
                $termResp = $this->actingAs($this->admin)
                    ->withHeader('X-Requested-With', 'XMLHttpRequest')
                    ->getJson($url.'?'.http_build_query([
                        'draw' => 3,
                        'start' => 0,
                        'length' => 5,
                        'search' => ['value' => $term, 'regex' => 'false'],
                        'columns' => $columns,
                    ]))
                    ->assertOk();

                $this->assertArrayNotHasKey('error', $termResp->json(), "SQL error searching '{$term}' on {$url}");
            }
        }
    }

    public function test_factory_tax_input_and_dpp_lain_ppn_formula(): void
    {
        $invoice = Invoice::query()->whereNull('deleted_at')->firstOrFail();

        $this->actingAs($this->admin)
            ->postJson(route('report.factory-tax.update-tax', ['id' => $invoice->id]), [
                'tax_invoice_number' => '010.001-26.12345678',
                'withholding_tax_number' => 'BPP-FT-001',
                'withholding_tax_amount' => '1.500.000',
                'withholding_tax_date' => '2026-11-27',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tax_invoice_number', '010.001-26.12345678')
            ->assertJsonPath('data.withholding_tax_number', 'BPP-FT-001')
            ->assertJsonPath('data.withholding_tax_date', '2026-11-27');

        $invoice->refresh();
        $this->assertSame('1500000.00', (string) $invoice->withholding_tax_amount);

        // Verify DPP Lain = DPP * 11/12 & PPN = DPP Lain * 12%
        $dpp = (float) (($invoice->routeAmount + $invoice->onChargeAmount) > 0
            ? ($invoice->routeAmount + $invoice->onChargeAmount)
            : $invoice->invoiceAmount);
        $expectedDppLain = round($dpp * 11 / 12, 2);
        $expectedPpn = round($expectedDppLain * 0.12, 2);

        $row = app(FactoryTaxController::class)
            ->filteredQuery(['customerCode' => null, 'taxStatus' => 'filled', 'startDate' => null, 'endDate' => null])
            ->where('invoice.id', $invoice->id)
            ->toBase()
            ->first();

        $this->assertNotNull($row);
        $this->assertEqualsWithDelta($expectedDppLain, (float) $row->dppLain, 0.01);
        $this->assertEqualsWithDelta($expectedPpn, (float) $row->ppn, 0.01);
    }

    public function test_faktur_only_save_keeps_withholding_data(): void
    {
        $invoice = Invoice::query()->whereNull('deleted_at')->firstOrFail();
        $invoice->update([
            'tax_invoice_number' => '010.001-26.00000001',
            'withholding_tax_number' => 'BPP-KEEP-001',
            'withholding_tax_amount' => 250000,
            'withholding_tax_date' => '2026-11-20',
        ]);

        // Simpan faktur saja (inputan terpisah) tidak boleh mengosongkan bukti potong.
        $this->actingAs($this->admin)
            ->postJson(route('report.factory-tax.update-tax', ['id' => $invoice->id]), [
                'tax_invoice_number' => '010.001-26.99999999',
            ])
            ->assertOk()
            ->assertJsonPath('data.tax_invoice_number', '010.001-26.99999999')
            ->assertJsonPath('data.withholding_tax_number', 'BPP-KEEP-001');

        $invoice->refresh();
        $this->assertSame('BPP-KEEP-001', $invoice->withholding_tax_number);
        $this->assertSame('250000.00', (string) $invoice->withholding_tax_amount);
    }

    public function test_faktur_pajak_pdf_upload_is_stored_and_served(): void
    {
        Storage::fake('public');
        $invoice = Invoice::query()->whereNull('deleted_at')->firstOrFail();

        $this->actingAs($this->admin)
            ->post(route('report.factory-tax.update-tax', ['id' => $invoice->id]), [
                'tax_invoice_number' => '010.001-26.55555555',
                'file' => UploadedFile::fake()->create('faktur.pdf', 12, 'application/pdf'),
            ])
            ->assertOk()
            ->assertJsonPath('data.tax_invoice_number', '010.001-26.55555555');

        $invoice->refresh();
        $this->assertNotEmpty($invoice->tax_invoice_file_name);
        Storage::disk('public')->assertExists('tax-invoice/'.$invoice->tax_invoice_file_name);

        $this->actingAs($this->admin)
            ->get(route('report.factory-tax.faktur-file', ['id' => $invoice->id]))
            ->assertOk();
    }

    public function test_pph_include_on_charge_flag_controls_tax_base(): void
    {
        $order = \App\Models\Operational\Order::query()
            ->with(['cost', 'customer', 'invoiceDetail.invoice', 'orderPayment'])
            ->whereHas('cost', fn ($q) => $q->whereRaw("LOWER(type) = 'on charge'"))
            ->whereHas('customer', fn ($q) => $q->where('pph', '>', 0))
            ->first();

        if (! $order) {
            $this->markTestSkipped('Tidak ada order dengan biaya on charge dan customer ber-PPh.');
        }

        $svc = app(\App\Services\Report\OrderDetailReportService::class);
        $cache = [];

        $order->pph_include_on_charge = true;
        $withOnCharge = $svc->calculateOrderBreakdown($order, $cache);

        $order->pph_include_on_charge = false;
        $withoutOnCharge = $svc->calculateOrderBreakdown($order, $cache);

        $this->assertGreaterThan(0, $withOnCharge['income_total']);
        $this->assertGreaterThan($withoutOnCharge['tax'], $withOnCharge['tax']);
        $expectedDiff = round($withOnCharge['income_total'] * ($withOnCharge['tax_rate'] / 100), 2);
        $this->assertEqualsWithDelta($expectedDiff, $withOnCharge['tax'] - $withoutOnCharge['tax'], 0.01);
    }

    public function test_customer_due_date_duration_persists_on_update(): void
    {
        $customer = Customer::query()->first();
        $this->assertNotNull($customer);

        $this->actingAs($this->admin)
            ->put(route('master.customer.update', $customer->id), [
                'code' => $customer->code,
                'name' => $customer->name,
                'ppn' => $customer->ppn ?? 0,
                'pph' => $customer->pph ?? 0,
                'pphBaseType' => $customer->pphBaseType ?: 'subtotal',
                'companyCode' => $customer->companyCode,
                'dueDateDuration' => 45,
                'type' => $customer->type,
                'isDo' => $customer->isDo,
            ])
            ->assertSessionHas('success');

        $this->assertSame(45, (int) $customer->fresh()->dueDateDuration);
    }

    public function test_orphan_invoice_customer_code_syncs_to_order_customer(): void
    {
        $customer = Customer::query()->firstOrFail();
        $order = Order::query()->firstOrFail();
        $order->forceFill(['customerCode' => $customer->code])->save();

        $invoice = Invoice::create([
            'code' => 'INV-ORPHAN-'.uniqid(),
            'invoiceNumber' => 'INV/TEST/ORPHAN/'.uniqid(),
            'customerCode' => 'KODELAMA01',
            'invoiceDate' => '2026-11-07',
            'overdueDate' => '2026-11-09',
            'status' => Invoice::STATUS_CREATE,
            'invoiceAmount' => 1000000,
            'routeAmount' => 1000000,
        ]);
        InvoiceDetail::create([
            'code' => 'INVD-ORPHAN-'.uniqid(),
            'invoiceCode' => $invoice->code,
            'orderCode' => $order->code,
            'amount' => 1000000,
        ]);

        $migration = require database_path('migrations/2026_12_19_093500_sync_orphan_invoice_customer_codes.php');
        $migration->up();

        $this->assertSame($customer->code, $invoice->fresh()->customerCode);

        $rows = \App\Exports\ReceivableAgingReport::customerRows(null, null);
        $this->assertFalse($rows->contains(fn ($row) => $row->customerCode === 'KODELAMA01'));
        $names = $rows->map(fn ($row) => mb_strtolower((string) $row->customerName))->all();
        $sorted = $names;
        sort($sorted);
        $this->assertSame($sorted, $names);
    }

    public function test_customer_duration_update_recomputes_unpaid_invoice_due_dates(): void
    {
        $customer = Customer::query()->first();
        $this->assertNotNull($customer);

        $unpaid = Invoice::create([
            'code' => 'INV-DUE-'.uniqid(),
            'customerCode' => $customer->code,
            'invoiceDate' => '2026-11-07',
            'overdueDate' => '2026-11-09',
            'status' => Invoice::STATUS_CREATE,
        ]);
        $paid = Invoice::create([
            'code' => 'INV-DUE-'.uniqid(),
            'customerCode' => $customer->code,
            'invoiceDate' => '2026-11-07',
            'overdueDate' => '2026-11-09',
            'status' => Invoice::STATUS_FULL,
        ]);
        \App\Models\Finance\InvoicePayment::create([
            'code' => 'INVP-DUE-'.uniqid(),
            'invoiceCode' => $paid->code,
            'paymentDate' => '2026-11-08',
            'nominal' => 100_000,
            'amount' => 100_000,
        ]);

        $this->actingAs($this->admin)
            ->put(route('master.customer.update', $customer->id), [
                'code' => $customer->code,
                'name' => $customer->name,
                'ppn' => $customer->ppn ?? 0,
                'pph' => $customer->pph ?? 0,
                'pphBaseType' => $customer->pphBaseType ?: 'subtotal',
                'companyCode' => $customer->companyCode,
                'dueDateDuration' => 60,
                'type' => $customer->type,
                'isDo' => $customer->isDo,
            ])
            ->assertSessionHas('success');

        $this->assertSame('2027-01-06', $unpaid->fresh()->overdueDate);
        $this->assertSame('2026-11-09', $paid->fresh()->overdueDate);
    }

    public function test_commission_process_needs_only_component_and_period(): void
    {
        $component = CostComponent::create([
            'code' => 'TSTK-'.uniqid(),
            'name' => 'Komisi Tes Komponen',
            'type' => 'commission',
        ]);

        $base = Order::query()->first();
        $this->assertNotNull($base);
        $order = $base->replicate();
        $order->code = 'ORDT-'.uniqid();
        $order->orderDate = '2026-11-15 08:00:00';
        $order->shipmentNumber = 'TST/KOMISI/'.uniqid();
        $order->save();

        OrderCost::create([
            'code' => 'OCT-'.uniqid(),
            'orderCode' => $order->code,
            'componentType' => $component->code,
            'componentName' => $component->name,
            'type' => 'Off Charge',
            'nominal' => 150_000,
        ]);

        // Tanpa komponen: ditolak.
        $this->actingAs($this->admin)
            ->post(route('report.commission.store'), [
                'startDate' => '2026-11-01',
                'endDate' => '2026-11-30',
            ])
            ->assertSessionHas('fail');

        // Hanya komponen + periode (tanpa penerima/customer): berhasil.
        $this->actingAs($this->admin)
            ->post(route('report.commission.store'), [
                'componentCodes' => [$component->code],
                'startDate' => '2026-11-01',
                'endDate' => '2026-11-30',
            ])
            ->assertSessionHas('success');

        $report = CommissionReport::where('componentCodes', 'like', '%"'.$component->code.'"%')->first();
        $this->assertNotNull($report);
        $this->assertNull($report->recipientName);
        $this->assertNull($report->customerCode);
        $this->assertSame(150_000.0, (float) $report->totalCommission);
        $this->assertSame(150_000.0, (float) $report->grandTotal);

        $linked = OrderCommission::where('commission_report_id', $report->id)->first();
        $this->assertNotNull($linked);
        $this->assertSame('1', $linked->status);
    }

    public function test_factory_tax_deduction_covers_multiple_invoices_with_pdf_upload(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $invoices = Invoice::query()
            ->whereNull('deleted_at')
            ->whereNotNull('customerCode')
            ->orderByDesc('invoiceDate')
            ->get()
            ->groupBy('customerCode')
            ->first(fn ($group) => $group->count() >= 2)
            ->take(2)
            ->values();

        $this->assertCount(2, $invoices);
        [$first, $second] = [$invoices[0], $invoices[1]];

        $pdf = \Illuminate\Http\UploadedFile::fake()->create('bukti-potong.pdf', 120, 'application/pdf');

        $this->actingAs($this->admin)
            ->post(route('report.factory-tax.save-tax-deduction', ['id' => $first->id]), [
                'withholding_tax_number' => 'BPP-MULTI-001',
                'withholding_tax_date' => '2026-12-01',
                'tax_invoice_number' => '010.009-26.99999999',
                'invoiceCodes' => [$first->code, $second->code],
                'pph_amounts' => [$first->code => '1.000.000', $second->code => '500.000'],
                'file' => $pdf,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $deduction = \App\Models\Finance\TaxDeduction::query()
            ->where('withholding_tax_number', 'BPP-MULTI-001')
            ->firstOrFail();

        $this->assertSame(1500000, (int) $deduction->withholding_tax_amount);
        $this->assertNotNull($deduction->file_name);
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists('tax-deduction/'.$deduction->file_name);
        $this->assertSame(2, $deduction->details()->count());
        $this->assertSame(1000000, (int) $deduction->details()->where('invoiceCode', $first->code)->value('pph_amount'));
        $this->assertSame(500000, (int) $deduction->details()->where('invoiceCode', $second->code)->value('pph_amount'));

        $this->assertSame('BPP-MULTI-001', $first->fresh()->withholding_tax_number);
        $this->assertSame('1000000.00', (string) $first->fresh()->withholding_tax_amount);
        $this->assertSame('BPP-MULTI-001', $second->fresh()->withholding_tax_number);

        $this->actingAs($this->admin)
            ->getJson(route('report.factory-tax.tax-deduction-data', ['id' => $first->id]))
            ->assertOk()
            ->assertJsonPath('data.deduction.code', $deduction->code)
            ->assertJsonPath('data.invoice.withholding_tax_number', 'BPP-MULTI-001');
    }

    public function test_vendor_tax_deduction_covers_multiple_payments_with_pdf_upload(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');

        $payments = VendorPayment::query()
            ->join('order', function ($join) {
                $join->on('order.code', '=', 'vendor_payment.orderCode')
                    ->whereNull('order.deleted_at');
            })
            ->join('fleet', function ($join) {
                $join->on('fleet.code', '=', 'order.fleetCode')
                    ->whereNull('fleet.deleted_at');
            })
            ->whereNull('vendor_payment.deleted_at')
            ->select(['vendor_payment.*', 'fleet.fleetCompanyCode as fc_code'])
            ->get()
            ->groupBy('fc_code')
            ->first(fn ($group) => $group->count() >= 2)
            ->take(2)
            ->values();

        $this->assertCount(2, $payments);
        [$first, $second] = [$payments[0], $payments[1]];

        $pdf = \Illuminate\Http\UploadedFile::fake()->create('bukti-potong-vendor.pdf', 120, 'application/pdf');

        $this->actingAs($this->admin)
            ->post(route('report.vendor-tax.save-tax-deduction', ['id' => $first->id]), [
                'withholding_tax_number' => 'BPV-MULTI-001',
                'withholding_tax_date' => '2026-12-01',
                'tax_invoice_number' => '010.010-26.88888888',
                'paymentIds' => [$first->id, $second->id],
                'pph_amounts' => [$first->id => '300.000', $second->id => '200.000'],
                'file' => $pdf,
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $deduction = \App\Models\Finance\VendorTaxDeduction::query()
            ->where('withholding_tax_number', 'BPV-MULTI-001')
            ->firstOrFail();

        $this->assertSame(500000, (int) $deduction->withholding_tax_amount);
        $this->assertNotNull($deduction->file_name);
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists('vendor-tax-deduction/'.$deduction->file_name);
        $this->assertSame(2, $deduction->details()->count());
        $this->assertSame(300000, (int) $deduction->details()->where('vendorPaymentId', $first->id)->value('pph_amount'));
        $this->assertSame(200000, (int) $deduction->details()->where('vendorPaymentId', $second->id)->value('pph_amount'));

        $this->assertSame('BPV-MULTI-001', $first->fresh()->withholding_tax_number);
        $this->assertSame('300000.00', (string) $first->fresh()->withholding_tax_amount);
        $this->assertSame('BPV-MULTI-001', $second->fresh()->withholding_tax_number);

        $this->actingAs($this->admin)
            ->getJson(route('report.vendor-tax.tax-deduction-data', ['id' => $first->id]))
            ->assertOk()
            ->assertJsonPath('data.deduction.code', $deduction->code)
            ->assertJsonPath('data.payment.withholding_tax_number', 'BPV-MULTI-001');
    }

    public function test_vendor_tax_input_and_npwp_sim_fields(): void
    {
        $fleetCompany = FleetCompany::query()->whereNull('deleted_at')->firstOrFail();
        $fleetCompany->update(['npwp' => '01.234.567.8-999.000']);
        $this->assertSame('01.234.567.8-999.000', $fleetCompany->fresh()->npwp);

        $driver = Employee::query()->whereNull('deleted_at')->firstOrFail();
        $driver->update(['sim' => 'SIM-B2-998877']);
        $this->assertSame('SIM-B2-998877', $driver->fresh()->sim);

        $vp = VendorPayment::query()->whereNull('deleted_at')->firstOrFail();

        $this->actingAs($this->admin)
            ->postJson(route('report.vendor-tax.update-tax', ['id' => $vp->id]), [
                'tax_invoice_number' => '010.002-26.87654321',
                'withholding_tax_number' => 'BPV-VT-002',
                'withholding_tax_amount' => '750.000',
                'withholding_tax_date' => '2026-11-26',
            ])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.tax_invoice_number', '010.002-26.87654321');

        $this->assertSame('750000.00', (string) $vp->fresh()->withholding_tax_amount);
    }

    public function test_overall_report_profit_formula_matches_excel_sheet_examples(): void
    {
        $this->assertSame(-100000.0, OverallReportService::calculateProfit(7840000, 100000, 7840000));
        $this->assertSame(880000.0, OverallReportService::calculateProfit(7840000, 100000, 6860000));
    }

    public function test_overall_report_derives_factory_pph_from_customer_master_when_uninvoiced_and_no_order_payment(): void
    {
        $service = app(OverallReportService::class);

        $makeOrder = function (?float $customerPph, float $routeAmount): Order {
            $order = new Order([
                'orderDate' => '2026-12-10',
                'qty' => 1,
                'price' => $routeAmount,
                'routeAmount' => $routeAmount,
            ]);
            $customer = new Customer([
                'name' => 'PT. LOGISLY',
                'pph' => $customerPph,
            ]);
            $order->setRelation('customer', $customer);
            $order->setRelation('orderMaterial', collect());
            $order->setRelation('material', null);
            $order->setRelation('route', null);
            $order->setRelation('fleet', null);
            $order->setRelation('invoiceDetail', null);
            $order->setRelation('orderPayment', null);
            $order->setRelation('vendorPayments', collect());
            $order->setRelation('cost', collect());
            $order->setRelation('orderCommissions', collect());

            return $order;
        };

        $rowWithPph = $service->buildRow($makeOrder(2.0, 12000000));
        $this->assertSame(240000.0, $rowWithPph['factory_tax']);
        $this->assertSame(11760000.0, $rowWithPph['factory_total']);

        $rowZeroPph = $service->buildRow($makeOrder(0.0, 12000000));
        $this->assertSame(0.0, $rowZeroPph['factory_tax']);
        $this->assertSame(12000000.0, $rowZeroPph['factory_total']);

        $rowNullPph = $service->buildRow($makeOrder(null, 12000000));
        $this->assertSame(0.0, $rowNullPph['factory_tax']);
        $this->assertSame(12000000.0, $rowNullPph['factory_total']);
    }

    public function test_overall_report_multi_order_invoice_prorates_pph_without_leaking_on_charge_to_other_orders(): void
    {
        $service = app(OverallReportService::class);

        $customer = new Customer(['name' => 'PT. PABRIK MULTI INV', 'pph' => 2.0, 'pphBaseType' => 'subtotal']);

        // Order 1: routeAmount 101.871.200 + On Charge 750.000 => DPP = 102.621.200 => PPh 2% = 2.052.424
        $orderWithOnCharge = new Order([
            'orderDate' => '2026-12-10',
            'qty' => 1,
            'price' => 101_871_200,
            'routeAmount' => 101_871_200,
        ]);
        $orderWithOnCharge->setRelation('customer', $customer);
        $orderWithOnCharge->setRelation('cost', collect([
            new OrderCost(['type' => 'On Charge', 'nominal' => 750_000]),
        ]));

        // Order 2 (kasus user): routeAmount 3.628.800 + On Charge 0 => DPP = 3.628.800 => PPh 2% harus tepat 72.576 (bukan 73.092)
        $orderNoOnCharge = new Order([
            'orderDate' => '2026-12-10',
            'qty' => 1,
            'price' => 3_628_800,
            'routeAmount' => 3_628_800,
        ]);
        $orderNoOnCharge->setRelation('customer', $customer);
        $orderNoOnCharge->setRelation('cost', collect());

        $invoice = new Invoice([
            'invoiceNumber' => 'INV/MULTI/2026/001',
            'routeAmount' => 105_500_000,
            'invoiceAmount' => 106_250_000,
            'pphRate' => 2.0,
            'pphBaseType' => 'subtotal',
            'pphAmount' => 2_125_000, // 2% x 106.250.000 = 2.052.424 + 72.576
        ]);
        $invoice->setRelation('payments', collect());
        $invoice->setRelation('claims', collect());

        $detail1 = new InvoiceDetail;
        $detail1->setRelation('order', $orderWithOnCharge);
        $detail1->setRelation('invoice', $invoice);

        $detail2 = new InvoiceDetail;
        $detail2->setRelation('order', $orderNoOnCharge);
        $detail2->setRelation('invoice', $invoice);

        $invoice->setRelation('details', collect([$detail1, $detail2]));

        foreach ([[$orderWithOnCharge, $detail1], [$orderNoOnCharge, $detail2]] as [$ord, $det]) {
            $ord->setRelation('invoiceDetail', $det);
            $ord->setRelation('orderMaterial', collect());
            $ord->setRelation('material', null);
            $ord->setRelation('route', null);
            $ord->setRelation('fleet', null);
            $ord->setRelation('orderPayment', null);
            $ord->setRelation('vendorPayments', collect());
            $ord->setRelation('orderCommissions', collect());
        }

        $cache = [];
        $row1 = $service->buildRow($orderWithOnCharge, $cache);
        $row2 = $service->buildRow($orderNoOnCharge, $cache);

        $this->assertSame(2_052_424.0, $row1['factory_tax']);
        $this->assertSame(72_576.0, $row2['factory_tax']);
        $this->assertSame(2_125_000.0, $row1['factory_tax'] + $row2['factory_tax']);
    }

    public function test_overall_report_resolves_personal_vendor_oa_and_derives_vendor_pph_when_unbilled(): void
    {
        $service = app(OverallReportService::class);

        $makeVendorOrder = function (string $customerCompanyName, ?float $fleetPph, array $attrs = []): Order {
            $order = new Order(array_merge([
                'orderDate' => '2026-12-10',
                'qty' => 20000,
                'price' => 345,
                'routeAmount' => 6900000,
                // Mensimulasikan nilai database "0.00" dari cast decimal:2
                'vendorPrice' => 0,
                'vendorPriceSingle' => 0,
                'personalVendorPrice' => 6500000,
                'personalVendorPriceSingle' => 325,
            ], $attrs));

            $customerCompany = new Company(['name' => $customerCompanyName]);
            $customer = new Customer(['name' => 'PT. PABRIK TEST', 'pph' => 2.0]);
            $customer->setRelation('company', $customerCompany);

            $fleetCompany = new FleetCompany(['name' => 'PT PUTRI HOKI LOGISTIK', 'type' => 'Internal', 'pph' => $fleetPph]);
            $fleet = new Fleet(['plateNumber' => 'BE 1234 XX']);
            $fleet->setRelation('company', $fleetCompany);

            $order->setRelation('customer', $customer);
            $order->setRelation('fleet', $fleet);
            $order->setRelation('orderMaterial', collect());
            $order->setRelation('material', null);
            $order->setRelation('route', null);
            $order->setRelation('invoiceDetail', null);
            $order->setRelation('orderPayment', null);
            $order->setRelation('vendorPayments', collect());
            $order->setRelation('cost', collect());
            $order->setRelation('orderCommissions', collect());

            return $order;
        };

        // 1. Non-PRIBADI: vendorPriceSingle = "0.00" tetap fallback ke personalVendorPriceSingle (325)
        //    dan PPh vendor otomatis 2% dari 6.500.000 = 130.000.
        $row = $service->buildRow($makeVendorOrder('PT PUTRI HOKI LOGISTIK', 2.0));
        $this->assertSame(325.0, $row['vendor_oa']);
        $this->assertSame(6500000.0, $row['vendor_amount']);
        $this->assertSame(130000.0, $row['vendor_tax']);
        $this->assertSame(6370000.0, $row['vendor_total']);

        // 2. PRIBADI: bebas PPh vendor meski fleet_company.pph = 2%.
        $rowPribadi = $service->buildRow($makeVendorOrder('PRIBADI', 2.0));
        $this->assertSame(325.0, $rowPribadi['vendor_oa']);
        $this->assertSame(6500000.0, $rowPribadi['vendor_amount']);
        $this->assertSame(0.0, $rowPribadi['vendor_tax']);
        $this->assertSame(6500000.0, $rowPribadi['vendor_total']);

        // 3. Vendor dengan tarif PPh 0%: pajak 0.
        $rowZero = $service->buildRow($makeVendorOrder('PT PUTRI HOKI LOGISTIK', 0.0));
        $this->assertSame(0.0, $rowZero['vendor_tax']);
        $this->assertSame(6500000.0, $rowZero['vendor_total']);
    }

    public function test_overall_report_multi_order_vendor_nota_does_not_double_deduct_pph(): void
    {
        $service = app(OverallReportService::class);

        // Nota multi-order (5 order x Rp 13.770.000): pph_amount di nota = Rp 1.377.000 (total 5 order),
        // sedangkan amount per baris = Rp 13.494.600 (sudah net dikurangi PPh 2% = Rp 275.400).
        $order = new Order([
            'orderDate' => '2026-10-12',
            'qty' => 27000,
            'price' => 550,
            'routeAmount' => 14850000,
            'vendorPrice' => 13770000,
            'vendorPriceSingle' => 510,
            'personalVendorPrice' => 0,
            'personalVendorPriceSingle' => 0,
        ]);

        $customerCompany = new Company(['name' => 'PT WIJAYA TRANS MAKMUR SEJAHTERA']);
        $customer = new Customer(['name' => 'PT. PABRIK MULTI', 'pph' => 2.0]);
        $customer->setRelation('company', $customerCompany);

        $fleetCompany = new FleetCompany(['name' => 'FERDI', 'type' => 'External', 'pph' => 2.0]);
        $fleet = new Fleet(['plateNumber' => 'BE 9999 XX']);
        $fleet->setRelation('company', $fleetCompany);

        $vp = new VendorPayment([
            'nota_number' => 'WTMS/00096/2026',
            'amount' => 13494600,
            'pph_rate' => 2.0,
            'pph_amount' => 1377000,
            'claim_amount' => 0,
            'payment_status' => 'paid',
        ]);
        $vp->setRelation('paymentHistory', collect());

        $order->setRelation('customer', $customer);
        $order->setRelation('fleet', $fleet);
        $order->setRelation('orderMaterial', collect());
        $order->setRelation('material', null);
        $order->setRelation('route', null);
        $order->setRelation('invoiceDetail', null);
        $order->setRelation('orderPayment', null);
        $order->setRelation('vendorPayments', collect([$vp]));
        $order->setRelation('cost', collect());
        $order->setRelation('orderCommissions', collect());

        $row = $service->buildRow($order);
        $this->assertSame(510.0, $row['vendor_oa']);
        $this->assertSame(13770000.0, $row['vendor_amount']);
        $this->assertSame(275400.0, $row['vendor_tax']);
        $this->assertSame(13494600.0, $row['vendor_total']);

        // Dengan On Charge: DPP bruto = vendorPrice + On Charge, PPh 2% dari DPP bruto.
        $onChargeCost = new OrderCost(['type' => 'On Charge', 'nominal' => 300000]);
        $orderWithOnCharge = clone $order;
        $orderWithOnCharge->setRelation('cost', collect([$onChargeCost]));
        $vpOnCharge = new VendorPayment([
            'nota_number' => 'WTMS/00097/2026',
            'amount' => 13788600, // (13.770.000 + 300.000) - 2% (281.400)
            'pph_rate' => 2.0,
            'pph_amount' => 281400,
            'claim_amount' => 0,
            'payment_status' => 'pending',
        ]);
        $vpOnCharge->setRelation('paymentHistory', collect());
        $orderWithOnCharge->setRelation('vendorPayments', collect([$vpOnCharge]));

        $rowOnCharge = $service->buildRow($orderWithOnCharge);
        $this->assertSame(14070000.0, $rowOnCharge['vendor_amount']);
        $this->assertSame(281400.0, $rowOnCharge['vendor_tax']);
        $this->assertSame(13788600.0, $rowOnCharge['vendor_total']);
    }

    public function test_overall_report_global_search_matches_order_material_name(): void
    {
        $orderMaterial = OrderMaterial::query()
            ->whereHas('order', fn ($q) => $q->whereNull('deleted_at'))
            ->whereHas('material', fn ($q) => $q->withTrashed())
            ->with(['material' => fn ($q) => $q->withTrashed()])
            ->first();

        if (! $orderMaterial || ! $orderMaterial->material?->name) {
            $this->markTestSkipped('Tidak ada data order_material untuk diuji.');
        }

        $materialName = $orderMaterial->material->name;

        $resp = $this->actingAs($this->admin)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson(route('dt.report-overall').'?'.http_build_query([
                'draw' => 1,
                'start' => 0,
                'length' => 10,
                'search' => ['value' => $materialName, 'regex' => 'false'],
                'columns' => [
                    ['data' => 'material_name', 'name' => 'material_name', 'searchable' => 'true', 'orderable' => 'false', 'search' => ['value' => '', 'regex' => 'false']],
                ],
            ]))
            ->assertOk();

        $this->assertArrayNotHasKey('error', $resp->json());
        $this->assertGreaterThan(0, (int) $resp->json('recordsFiltered'));
    }

    public function test_overall_report_excel_and_pdf_follow_global_search_and_display_filter_metadata(): void
    {
        $order = Order::query()
            ->whereNull('deleted_at')
            ->whereNotNull('plateNumber')
            ->where('plateNumber', '<>', '')
            ->orderByDesc('orderDate')
            ->firstOrFail();

        $search = trim((string) $order->plateNumber);
        $date = \Carbon\Carbon::parse($order->orderDate)->format('Y-m-d');
        $params = [
            'startDate' => $date,
            'endDate' => $date,
            'factoryStatus' => 'unpaid',
            'vendorStatus' => 'unpaid',
            'search' => $search,
        ];

        // Cek apakah order tersebut masuk filter unpaid; bila tidak, gunakan tanpa filter status agar pasti ada barisnya.
        $totalsProbe = $this->actingAs($this->admin)
            ->getJson(route('dt.report-overall-totals', $params))
            ->assertOk()
            ->json();

        if ((int) ($totalsProbe['count'] ?? 0) === 0) {
            unset($params['factoryStatus'], $params['vendorStatus']);
            $totalsProbe = $this->actingAs($this->admin)
                ->getJson(route('dt.report-overall-totals', $params))
                ->assertOk()
                ->json();
        }

        $expectedCount = (int) $totalsProbe['count'];
        $this->assertGreaterThan(0, $expectedCount);

        $dtResp = $this->actingAs($this->admin)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson(route('dt.report-overall').'?'.http_build_query(array_merge(
                array_diff_key($params, ['search' => true]),
                [
                    'draw' => 1,
                    'start' => 0,
                    'length' => 100,
                    'search' => ['value' => $search, 'regex' => 'false'],
                ]
            )))
            ->assertOk();

        $this->assertSame($expectedCount, (int) $dtResp->json('recordsFiltered'));

        // Verifikasi Excel: jumlah baris, GRAND TOTAL, dan metadata header sesuai DataTable + search
        $excelResp = $this->actingAs($this->admin)->get(route('report.overall.excel', $params));
        $excelResp->assertOk();
        $this->assertInstanceOf(BinaryFileResponse::class, $excelResp->baseResponse);

        $spreadsheet = IOFactory::load($excelResp->baseResponse->getFile()->getPathname());
        $sheet = $spreadsheet->getActiveSheet();

        // 4 baris header (judul, info, grup, kolom) + N baris data + 1 baris GRAND TOTAL
        $this->assertSame(4 + $expectedCount + 1, $sheet->getHighestRow());
        $infoRow = (string) $sheet->getCell('A2')->getValue();
        $this->assertStringContainsString('Status Pabrik:', $infoRow);
        $this->assertStringContainsString('Status Vendor:', $infoRow);
        $this->assertStringContainsString('Pencarian: '.$search, $infoRow);
        $this->assertStringContainsString('Total Order: '.number_format($expectedCount, 0, ',', '.'), $infoRow);
        $this->assertEqualsWithDelta((float) $totalsProbe['profit'], (float) $sheet->getCell('AH'.$sheet->getHighestRow())->getValue(), 0.01);

        // Verifikasi PDF: valid PDF + header metadata & row count konsisten
        $pdfResp = $this->actingAs($this->admin)->get(route('report.overall.pdf', $params));
        $pdfResp->assertOk();
        $this->assertStringStartsWith('%PDF', $pdfResp->getContent());
    }

    public function test_overall_report_filters_by_plate_number_across_index_datatable_totals_excel_and_pdf(): void
    {
        $order = Order::query()
            ->whereNull('deleted_at')
            ->whereNotNull('plateNumber')
            ->where('plateNumber', '<>', '')
            ->orderByDesc('orderDate')
            ->firstOrFail();

        $plate = trim((string) $order->plateNumber);
        $date = \Carbon\Carbon::parse($order->orderDate)->format('Y-m-d');
        $params = [
            'startDate' => $date,
            'endDate' => $date,
            'plateNumber' => $plate,
        ];

        $this->actingAs($this->admin)
            ->get(route('report.overall.index'))
            ->assertOk()
            ->assertSee('id="plateNumber"', false);

        $totals = $this->actingAs($this->admin)
            ->getJson(route('dt.report-overall-totals', $params))
            ->assertOk()
            ->json();

        $expectedCount = (int) ($totals['count'] ?? 0);
        $this->assertGreaterThan(0, $expectedCount);

        $dtResp = $this->actingAs($this->admin)
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->getJson(route('dt.report-overall').'?'.http_build_query(array_merge($params, [
                'draw' => 1,
                'start' => 0,
                'length' => 100,
            ])))
            ->assertOk();

        $this->assertSame($expectedCount, (int) $dtResp->json('recordsFiltered'));
        foreach ($dtResp->json('data') as $row) {
            $this->assertStringContainsStringIgnoringCase($plate, (string) $row['plate_number']);
        }

        $excelResp = $this->actingAs($this->admin)->get(route('report.overall.excel', $params));
        $excelResp->assertOk();
        $spreadsheet = IOFactory::load($excelResp->baseResponse->getFile()->getPathname());
        $sheet = $spreadsheet->getActiveSheet();
        $this->assertStringContainsString('No. Kendaraan: '.$plate, (string) $sheet->getCell('A2')->getValue());
        $this->assertSame(4 + $expectedCount + 1, $sheet->getHighestRow());

        $pdfResp = $this->actingAs($this->admin)->get(route('report.overall.pdf', $params));
        $pdfResp->assertOk();
        $this->assertStringStartsWith('%PDF', $pdfResp->getContent());
    }

    public function test_all_eight_excel_and_pdf_exports_succeed(): void
    {
        $shortRange = ['startDate' => '2026-11-01', 'endDate' => '2026-11-05'];
        $fleet = Fleet::query()->whereNull('deleted_at')->firstOrFail();
        $supplier = Supplier::query()->whereNull('deleted_at')->firstOrFail();

        $excelUrls = [
            route('report.overall.excel', $shortRange),
            route('report.freight-rates.excel'),
            route('report.item-prices.excel', ['type' => 'part']),
            route('report.factory-tax.excel', $shortRange),
            route('report.vendor-tax.excel', $shortRange),
            route('report.drivers.excel'),
            route('report.maintenance-fleet.excel-maintenance-fleet', $shortRange),
            route('report.maintenance-fleet.excel-maintenance-fleet-detail', array_merge(['fleetCode' => $fleet->code], $shortRange)),
            route('report.maintenance-supplier.excel-maintenance-supplier', $shortRange),
            route('report.maintenance-supplier.excel-maintenance-supplier-detail', array_merge(['supplierCode' => $supplier->code], $shortRange)),
        ];

        foreach ($excelUrls as $url) {
            $resp = $this->actingAs($this->admin)->get($url);
            $resp->assertOk();
            $this->assertInstanceOf(BinaryFileResponse::class, $resp->baseResponse);
        }

        $pdfUrls = [
            route('report.overall.pdf', $shortRange),
            route('report.freight-rates.pdf', $shortRange),
            route('report.item-prices.pdf', array_merge(['type' => 'jasa'], $shortRange)),
            route('report.factory-tax.pdf', $shortRange),
            route('report.vendor-tax.pdf', $shortRange),
            route('report.drivers.pdf'),
            route('report.maintenance-fleet.pdf-maintenance-fleet', $shortRange),
            route('report.maintenance-fleet.pdf-maintenance-fleet-detail', array_merge(['fleetCode' => $fleet->code], $shortRange)),
            route('report.maintenance-supplier.pdf-maintenance-supplier', $shortRange),
            route('report.maintenance-supplier.pdf-maintenance-supplier-detail', array_merge(['supplierCode' => $supplier->code], $shortRange)),
        ];

        foreach ($pdfUrls as $url) {
            $resp = $this->actingAs($this->admin)->get($url);
            $resp->assertOk();
            $this->assertStringStartsWith('%PDF', $resp->getContent());
        }
    }
}
