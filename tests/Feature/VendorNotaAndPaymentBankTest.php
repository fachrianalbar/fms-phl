<?php

namespace Tests\Feature;

use App\Http\Controllers\Bank\UserBankController;
use App\Models\Bank\BankAccount;
use App\Models\Bank\UserBank;
use App\Models\CompanySetting;
use App\Models\Data\Route;
use App\Models\Finance\VendorPayment;
use App\Models\Finance\VendorPaymentBatch;
use App\Models\Finance\VendorPaymentHistory;
use App\Models\LiveMutation;
use App\Models\Master\Company;
use App\Models\Master\Customer;
use App\Models\Master\Fleet;
use App\Models\Master\FleetCompany;
use App\Models\Master\Location;
use App\Models\Master\Material;
use App\Models\Mutation;
use App\Models\Operational\Order;
use App\Models\Role;
use App\Models\User;
use App\Services\Finance\VendorPaymentService;
use DomainException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class VendorNotaAndPaymentBankTest extends TestCase
{
    protected User $user;

    protected Company $companyPhl;

    protected Company $companyWtms;

    protected Company $companyPribadi;

    protected FleetCompany $vendorCompany;

    protected Fleet $vendorFleet;

    protected Customer $customerPhl;

    protected Customer $customerWtms;

    protected Customer $customerPribadi;

    protected Route $route;

    protected UserBank $internalBankPhl;

    protected UserBank $internalBankWtms;

    protected UserBank $internalBankPribadi;

    protected UserBank $externalVendorBank;

    protected LiveMutation $liveMutationPhl;

    protected LiveMutation $liveMutationWtms;

    protected LiveMutation $liveMutationPribadi;

    protected LiveMutation $liveMutationVendor;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');

        $this->createMinimalSchema();
        $this->seedFixtures();
    }

    protected function tearDown(): void
    {
        $tables = [
            'invoice_detail',
            'vendor_payment_history',
            'vendor_payment_batch',
            'vendor_payment',
            'vendor_nota_sequence',
            'mutation',
            'live_mutation',
            'user_bank',
            'bank_account',
            'order_cost',
            'cost_component',
            'order_material',
            'order',
            'order_status',
            'route',
            'material',
            'location',
            'customer',
            'employee',
            'fleet',
            'fleet_company',
            'company',
            'activity_log',
            'company_setting',
            'role_menu',
            'menu',
            'role',
            'users',
        ];

        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_generate_nota_allows_selecting_vendor_external_bank_and_prints_it_on_pdf(): void
    {
        $this->actingAs($this->user);

        $order = $this->createOrder('ORD-PRIBADI-001', $this->customerPribadi, $this->companyPribadi, 12750000);

        /** @var VendorPaymentService $service */
        $service = app(VendorPaymentService::class);

        $notaNumber = $service->assignNota([$order->code], $this->externalVendorBank->code, 'Vendor Payment', 0, 0);

        $this->assertStringStartsWith('P/', $notaNumber);

        $vendorPayment = VendorPayment::where('orderCode', $order->code)->firstOrFail();
        $this->assertSame($this->externalVendorBank->code, $vendorPayment->user_bank_code);
        $this->assertSame('pending', $vendorPayment->payment_status);

        $renderedHtml = view('finance.vendor-payment.pdf.pribadi-multi', [
            'orders' => Order::with(['fleet.company', 'driver', 'customer.company', 'route.originLocation', 'route.destinationLocation', 'orderMaterial.material', 'cost'])
                ->where('code', $order->code)
                ->get(),
            'customer' => $this->customerPribadi,
            'company' => CompanySetting::first(),
            'totalSubtotal' => 12750000,
            'totalAdditionalCost' => 0,
            'totalPpnAmount' => 0,
            'totalPphAmount' => 0,
            'totalPpnRate' => 0,
            'totalPphRate' => 0,
            'totalClaim' => 0,
            'totalGrandTotal' => 12750000,
            'notaNumber' => $notaNumber,
            'userBank' => $this->externalVendorBank->fresh('bank'),
            'orderLineAmounts' => [
                $order->code => $service->resolveOrderVendorLineAmounts($order->fresh('route')),
            ],
            'paymentHistories' => collect(),
            'paymentHistoryTotal' => 0,
        ])->render();

        $this->assertStringContainsString('Pembayaran ke Rek :', $renderedHtml);
        $this->assertStringContainsString('0200640241', $renderedHtml);
        $this->assertStringContainsString('Wiwin Wahyudi', $renderedHtml);
    }

    public function test_payment_preserves_nota_destination_bank_and_records_internal_fund_source(): void
    {
        $this->actingAs($this->user);

        $order = $this->createOrder('ORD-PRIBADI-002', $this->customerPribadi, $this->companyPribadi, 10000000);

        /** @var VendorPaymentService $service */
        $service = app(VendorPaymentService::class);
        $notaNumber = $service->assignNota([$order->code], $this->externalVendorBank->code, 'Vendor Payment', 0, 0);

        // Pembayaran DP 4.000.000 dari rekening internal Pribadi (HENDRI WIJAYA).
        $dpRequest = new Request([
            'requestKey' => (string) Str::uuid(),
            'userBankCode' => $this->internalBankPribadi->code,
            'date' => '2026-12-16',
            'description' => 'DP nota vendor',
            'payments' => [
                [
                    'nota_number' => $notaNumber,
                    'amount' => 4000000,
                    'expected_remaining' => 10000000,
                ],
            ],
        ]);

        $dpBatch = DB::transaction(fn () => $service->store($dpRequest, 'Vendor Payment'));
        $vendorPayment = VendorPayment::where('orderCode', $order->code)->firstOrFail();

        $this->assertSame('partial', $vendorPayment->payment_status);
        $this->assertSame($this->externalVendorBank->code, $vendorPayment->user_bank_code);
        $this->assertSame(
            $this->internalBankPribadi->code,
            VendorPaymentBatch::where('code', $dpBatch['batch_code'])->value('user_bank_code')
        );
        $this->assertSame(
            $this->internalBankPribadi->code,
            VendorPaymentHistory::where('batch_code', $dpBatch['batch_code'])->value('user_bank_code')
        );
        $this->assertSame(
            $this->internalBankPribadi->code,
            Mutation::where('transactionCode', $dpBatch['batch_code'])->value('userBankCode')
        );

        // Pelunasan 6.000.000 dari rekening internal Pribadi (HENDRI WIJAYA).
        $finalRequest = new Request([
            'requestKey' => (string) Str::uuid(),
            'userBankCode' => $this->internalBankPribadi->code,
            'date' => '2026-12-17',
            'description' => 'Pelunasan nota vendor',
            'payments' => [
                [
                    'nota_number' => $notaNumber,
                    'amount' => 6000000,
                    'expected_remaining' => 6000000,
                ],
            ],
        ]);

        DB::transaction(fn () => $service->store($finalRequest, 'Vendor Payment'));
        $vendorPayment->refresh();
        $this->liveMutationPribadi->refresh();

        $this->assertSame('paid', $vendorPayment->payment_status);
        $this->assertSame($this->externalVendorBank->code, $vendorPayment->user_bank_code);
        $this->assertSame(10000000, (int) round((float) $this->liveMutationPribadi->credit));
        $this->assertSame(40000000, (int) round((float) $this->liveMutationPribadi->balance));
    }

    public function test_cancel_payment_preserves_nota_destination_bank(): void
    {
        $this->actingAs($this->user);

        $order = $this->createOrder('ORD-PRIBADI-003', $this->customerPribadi, $this->companyPribadi, 5000000);

        /** @var VendorPaymentService $service */
        $service = app(VendorPaymentService::class);
        $notaNumber = $service->assignNota([$order->code], $this->externalVendorBank->code, 'Vendor Payment', 0, 0);

        $payRequest = new Request([
            'requestKey' => (string) Str::uuid(),
            'userBankCode' => $this->internalBankPribadi->code,
            'date' => '2026-12-16',
            'description' => 'Bayar lunas untuk uji batal',
            'payments' => [
                [
                    'nota_number' => $notaNumber,
                    'amount' => 5000000,
                    'expected_remaining' => 5000000,
                ],
            ],
        ]);

        $batch = DB::transaction(fn () => $service->store($payRequest, 'Vendor Payment'));
        DB::transaction(fn () => $service->cancelPayment($order->code, $batch['batch_code'], 'Vendor Payment'));

        $vendorPayment = VendorPayment::where('orderCode', $order->code)->firstOrFail();
        $this->liveMutationPribadi->refresh();

        $this->assertSame('pending', $vendorPayment->payment_status);
        $this->assertSame(0, (int) round((float) $vendorPayment->paid_amount));
        $this->assertSame(5000000, (int) round((float) $vendorPayment->remaining_amount));
        $this->assertSame($this->externalVendorBank->code, $vendorPayment->user_bank_code);
        $this->assertSame(0, (int) round((float) $this->liveMutationPribadi->credit));
        $this->assertSame(50000000, (int) round((float) $this->liveMutationPribadi->balance));
    }

    public function test_payment_rejects_mixed_company_notas_in_single_batch(): void
    {
        $this->actingAs($this->user);

        $orderPhl = $this->createOrder('ORD-PHL-MIX-001', $this->customerPhl, $this->companyPhl, 2000000);
        $orderWtms = $this->createOrder('ORD-WTMS-MIX-001', $this->customerWtms, $this->companyWtms, 3000000);

        /** @var VendorPaymentService $service */
        $service = app(VendorPaymentService::class);
        $notaPhl = $service->assignNota([$orderPhl->code], $this->externalVendorBank->code, 'Vendor Payment', 0, 0);
        $notaWtms = $service->assignNota([$orderWtms->code], $this->externalVendorBank->code, 'Vendor Payment', 0, 0);

        $mixedRequest = new Request([
            'requestKey' => (string) Str::uuid(),
            'userBankCode' => $this->internalBankPhl->code,
            'date' => '2026-12-16',
            'description' => 'Campur PHL dan WTMS',
            'payments' => [
                [
                    'nota_number' => $notaPhl,
                    'amount' => 2000000,
                    'expected_remaining' => 2000000,
                ],
                [
                    'nota_number' => $notaWtms,
                    'amount' => 3000000,
                    'expected_remaining' => 3000000,
                ],
            ],
        ]);

        $this->expectException(DomainException::class);
        $this->expectExceptionCode(422);
        $this->expectExceptionMessage('Nota yang dipilih berasal dari perusahaan berbeda');

        $service->store($mixedRequest, 'Vendor Payment');
    }

    public function test_payment_rejects_external_or_wrong_company_fund_source_bank(): void
    {
        $this->actingAs($this->user);

        $orderPhl = $this->createOrder('ORD-PHL-BANK-001', $this->customerPhl, $this->companyPhl, 2500000);

        /** @var VendorPaymentService $service */
        $service = app(VendorPaymentService::class);
        $notaPhl = $service->assignNota([$orderPhl->code], $this->externalVendorBank->code, 'Vendor Payment', 0, 0);

        // 1. Ditolak bila memakai rekening eksternal vendor sebagai sumber dana.
        try {
            $service->store(new Request([
                'requestKey' => (string) Str::uuid(),
                'userBankCode' => $this->externalVendorBank->code,
                'date' => '2026-12-16',
                'description' => 'Pakai rekening vendor',
                'payments' => [
                    [
                        'nota_number' => $notaPhl,
                        'amount' => 2500000,
                        'expected_remaining' => 2500000,
                    ],
                ],
            ]), 'Vendor Payment');
            $this->fail('Seharusnya ditolak ketika sumber dana adalah rekening eksternal vendor.');
        } catch (DomainException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('PT PUTRI HOKI LOGISTIK', $e->getMessage());
        }

        // 2. Ditolak bila memakai rekening internal milik perusahaan lain (HENDRI WIJAYA).
        try {
            $service->store(new Request([
                'requestKey' => (string) Str::uuid(),
                'userBankCode' => $this->internalBankPribadi->code,
                'date' => '2026-12-16',
                'description' => 'Pakai rekening perusahaan lain',
                'payments' => [
                    [
                        'nota_number' => $notaPhl,
                        'amount' => 2500000,
                        'expected_remaining' => 2500000,
                    ],
                ],
            ]), 'Vendor Payment');
            $this->fail('Seharusnya ditolak ketika sumber dana tidak sesuai perusahaan order.');
        } catch (DomainException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertStringContainsString('PT PUTRI HOKI LOGISTIK', $e->getMessage());
        }
    }

    public function test_company_banks_api_includes_rekening_type_and_views_enforce_bank_rules(): void
    {
        $this->actingAs($this->user);

        /** @var UserBankController $controller */
        $controller = app(UserBankController::class);
        $response = $controller->getCompanyBanks();
        $banks = collect($response->getData(true));

        $phlBank = $banks->firstWhere('code', $this->internalBankPhl->code);
        $vendorBank = $banks->firstWhere('code', $this->externalVendorBank->code);

        $this->assertNotNull($phlBank);
        $this->assertSame('internal', $phlBank['rekening_type']);
        $this->assertNotNull($vendorBank);
        $this->assertSame('external', $vendorBank['rekening_type']);

        $waitingSource = file_get_contents(resource_path('views/vendor/order/waiting.blade.php'));
        $this->assertIsString($waitingSource);
        $this->assertStringNotContainsString('notaBankMap', $waitingSource);
        $this->assertStringNotContainsString("notaBankSelect.prop('disabled', true)", $waitingSource);
        $this->assertStringContainsString("$('#notaUserBankCode').prop('disabled', false).val('').trigger('change');", $waitingSource);

        $paymentScriptSource = file_get_contents(resource_path('views/vendor/invoice/partials/unpaid-payment-script.blade.php'));
        $this->assertIsString($paymentScriptSource);
        $this->assertStringContainsString('COMPANY_BANK_BY_FORMAT', $paymentScriptSource);
        $this->assertStringContainsString('normalizeOrderFormat', $paymentScriptSource);
        $this->assertStringContainsString("bankSelect.val(code).prop('disabled', true).trigger('change');", $paymentScriptSource);
    }

    private function createOrder(string $code, Customer $customer, Company $company, int $vendorPrice): Order
    {
        return Order::create([
            'code' => $code,
            'shipmentNumber' => 'SHP-'.$code,
            'orderDate' => '2026-09-28',
            'shipmentDate' => '2026-09-28',
            'customerCode' => $customer->code,
            'routeCode' => $this->route->code,
            'qty' => 10,
            'fleetCode' => $this->vendorFleet->code,
            'plateNumber' => $this->vendorFleet->plateNumber,
            'status' => 4,
            'companyCode' => $company->code,
            'routeAmount' => $vendorPrice + 500000,
            'price' => (int) round(($vendorPrice + 500000) / 10),
            'vendorPrice' => $vendorPrice,
            'vendorPriceSingle' => (int) round($vendorPrice / 10),
            'personalVendorPrice' => 0,
            'personalVendorPriceSingle' => 0,
        ]);
    }

    private function createMinimalSchema(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('username')->unique();
            $table->string('password');
            $table->string('roleCode')->nullable();
            $table->string('languange')->default('id');
            $table->rememberToken();
            $table->timestamps();
        });

        Schema::create('role', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('menu', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->string('nama')->nullable();
            $table->string('parentCode')->nullable();
            $table->string('url')->nullable();
            $table->string('icon')->nullable();
            $table->integer('sort')->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('role_menu', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code')->nullable();
            $table->string('roleCode');
            $table->string('menuCode');
            $table->timestamps();
        });

        Schema::create('company_setting', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code')->nullable();
            $table->string('name');
            $table->string('owner')->nullable();
            $table->text('address')->nullable();
            $table->string('logo')->nullable();
            $table->string('email')->nullable();
            $table->string('phone')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('activity_log', function (Blueprint $table) {
            $table->id();
            $table->string('log_name')->nullable();
            $table->text('description');
            $table->string('subject_type')->nullable();
            $table->string('subject_id')->nullable();
            $table->string('event')->nullable();
            $table->string('causer_type')->nullable();
            $table->string('causer_id')->nullable();
            $table->text('properties')->nullable();
            $table->string('batch_uuid')->nullable();
            $table->timestamps();
        });

        Schema::create('company', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->string('format')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('fleet_company', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->string('type')->nullable();
            $table->string('companyCode')->nullable();
            $table->decimal('pph', 8, 4)->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('fleet', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('plateNumber');
            $table->string('fleetCompanyCode')->nullable();
            $table->string('fleetTypeCode')->nullable();
            $table->string('fleetBrandCode')->nullable();
            $table->string('driverCode')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('employee', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('customer', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->string('companyCode')->nullable();
            $table->decimal('ppn', 8, 4)->default(0);
            $table->decimal('pph', 8, 4)->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('location', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('material', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('route', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->string('customerCode')->nullable();
            $table->string('originLocationCode')->nullable();
            $table->string('destinationLocationCode')->nullable();
            $table->decimal('price', 15, 2)->default(0);
            $table->decimal('vendorPrice', 15, 2)->default(0);
            $table->decimal('personalVendorPrice', 15, 2)->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('order_status', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->string('nama')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('order', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('shipmentNumber')->nullable();
            $table->date('orderDate')->nullable();
            $table->date('shipmentDate')->nullable();
            $table->string('customerCode')->nullable();
            $table->string('routeCode')->nullable();
            $table->decimal('qty', 15, 2)->default(0);
            $table->string('driverCode')->nullable();
            $table->string('driverName')->nullable();
            $table->string('fleetCode')->nullable();
            $table->string('plateNumber')->nullable();
            $table->integer('status')->default(4);
            $table->string('companyCode')->nullable();
            $table->decimal('routeAmount', 15, 2)->default(0);
            $table->decimal('price', 15, 2)->default(0);
            $table->decimal('vendorPrice', 15, 2)->default(0);
            $table->decimal('vendorPriceSingle', 15, 2)->default(0);
            $table->decimal('personalVendorPrice', 15, 2)->default(0);
            $table->decimal('personalVendorPriceSingle', 15, 2)->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('order_material', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('orderCode');
            $table->string('materialCode')->nullable();
            $table->decimal('materialQty', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('cost_component', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('name');
            $table->string('type')->nullable();
            $table->decimal('price', 15, 2)->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('order_cost', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('componentType')->nullable();
            $table->string('componentName')->nullable();
            $table->string('orderCode');
            $table->string('driverCode')->nullable();
            $table->decimal('nominal', 15, 2)->default(0);
            $table->string('type')->nullable();
            $table->string('description')->nullable();
            $table->boolean('is_route')->default(false);
            $table->timestamps();
        });

        Schema::create('bank_account', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('bankCode')->nullable();
            $table->string('name');
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('user_bank', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('accountNumber')->nullable();
            $table->string('accountName')->nullable();
            $table->integer('type')->default(2);
            $table->string('rekening_type')->default('external');
            $table->string('bankCode')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('live_mutation', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('userBankCode');
            $table->decimal('debit', 18, 2)->default(0);
            $table->decimal('credit', 18, 2)->default(0);
            $table->decimal('balance', 18, 2)->default(0);
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('mutation', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('userBankCode');
            $table->date('date');
            $table->text('description')->nullable();
            $table->decimal('nominal', 18, 2)->default(0);
            $table->string('type');
            $table->string('transactionTypeCode')->nullable();
            $table->string('transactionCode')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('vendor_nota_sequence', function (Blueprint $table) {
            $table->string('prefix', 10)->primary();
            $table->unsignedInteger('year');
            $table->unsignedInteger('last_sequence')->default(0);
            $table->timestamps();
        });

        Schema::create('vendor_payment', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code')->nullable();
            $table->string('orderCode');
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('paid_amount', 15, 2)->default(0);
            $table->decimal('remaining_amount', 15, 2)->default(0);
            $table->string('payment_status')->default('pending');
            $table->string('nota_number')->nullable();
            $table->string('user_bank_code')->nullable();
            $table->decimal('ppn_amount', 15, 2)->default(0);
            $table->decimal('ppn_rate', 8, 4)->default(0);
            $table->decimal('pph_amount', 15, 2)->default(0);
            $table->decimal('pph_rate', 8, 4)->default(0);
            $table->decimal('claim_amount', 15, 2)->default(0);
            $table->string('description')->nullable();
            $table->date('date')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('vendor_payment_batch', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code')->unique();
            $table->string('request_key')->unique();
            $table->string('payload_hash', 64);
            $table->string('status', 20)->default('active');
            $table->date('payment_date');
            $table->string('user_bank_code');
            $table->unsignedBigInteger('amount');
            $table->unsignedInteger('nota_count');
            $table->unsignedInteger('order_count');
            $table->unsignedInteger('fully_paid_count')->default(0);
            $table->unsignedInteger('partial_count')->default(0);
            $table->string('description', 255)->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });

        Schema::create('vendor_payment_history', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('vendor_payment_id');
            $table->string('batch_code')->nullable();
            $table->decimal('amount', 15, 2)->default(0);
            $table->date('payment_date')->nullable();
            $table->string('user_bank_code')->nullable();
            $table->string('description')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('invoice_detail', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('code');
            $table->string('invoiceCode');
            $table->string('orderCode');
            $table->softDeletes();
            $table->timestamps();
        });
    }

    private function seedFixtures(): void
    {
        CompanySetting::create([
            'id' => (string) Str::uuid(),
            'code' => 'CS-01',
            'name' => 'PT PUTRI HOKI LOGISTIK',
        ]);

        Role::create([
            'id' => (string) Str::uuid(),
            'code' => 'ADMIN',
            'name' => 'Administrator',
        ]);

        $this->user = User::create([
            'code' => 'USR-01',
            'name' => 'Devi',
            'username' => 'devi_finance',
            'password' => bcrypt('secret'),
            'roleCode' => 'ADMIN',
            'languange' => 'id',
        ]);

        $this->companyPhl = Company::create([
            'code' => 'COMP-PHL',
            'name' => 'PT PUTRI HOKI LOGISTIK',
            'format' => 'PHL',
        ]);

        $this->companyWtms = Company::create([
            'code' => 'COMP-WTMS',
            'name' => 'PT WIJAYA TRANS MAKMUR SEJAHTERA',
            'format' => 'WTMS',
        ]);

        $this->companyPribadi = Company::create([
            'code' => 'COMP-P',
            'name' => 'PRIBADI',
            'format' => 'P',
        ]);

        $this->vendorCompany = FleetCompany::create([
            'code' => 'FC-WIWIN',
            'name' => 'Wiwin Setiawan',
            'type' => 'External',
            'companyCode' => null,
            'pph' => 2,
        ]);

        $this->vendorFleet = Fleet::create([
            'code' => 'FLT-WIWIN-01',
            'plateNumber' => 'B 8850 WIW',
            'fleetCompanyCode' => $this->vendorCompany->code,
        ]);

        $this->customerPhl = Customer::create([
            'code' => 'CUST-PHL',
            'name' => 'PT CUSTOMER PHL',
            'companyCode' => $this->companyPhl->code,
        ]);

        $this->customerWtms = Customer::create([
            'code' => 'CUST-WTMS',
            'name' => 'PT CUSTOMER WTMS',
            'companyCode' => $this->companyWtms->code,
        ]);

        $this->customerPribadi = Customer::create([
            'code' => 'CUST-P',
            'name' => 'CUSTOMER PRIBADI',
            'companyCode' => $this->companyPribadi->code,
        ]);

        $origin = Location::create(['code' => 'LOC-1', 'name' => 'Bandung']);
        $destination = Location::create(['code' => 'LOC-2', 'name' => 'Jambi']);
        Material::create(['code' => 'MAT-1', 'name' => 'Pupuk']);

        $this->route = Route::create([
            'code' => 'RTE-01',
            'name' => 'Bandung - Jambi',
            'customerCode' => $this->customerPribadi->code,
            'originLocationCode' => $origin->code,
            'destinationLocationCode' => $destination->code,
            'price' => 1325000,
            'vendorPrice' => 1275000,
            'personalVendorPrice' => 0,
        ]);

        $bca = BankAccount::create([
            'code' => 'BNK-BCA',
            'bankCode' => 'BCA',
            'name' => 'Bank Central Asia (BCA)',
        ]);

        $this->internalBankPhl = UserBank::create([
            'code' => 'UB-INT-PHL',
            'accountNumber' => '0208888351',
            'accountName' => 'PT PUTRI HOKI LOGISTIK',
            'type' => 2,
            'rekening_type' => 'internal',
            'bankCode' => $bca->code,
        ]);

        $this->internalBankWtms = UserBank::create([
            'code' => 'UB-INT-WTMS',
            'accountNumber' => '0209918899',
            'accountName' => 'PT WIJAYA TRANS MAKMUR SEJAHTERA',
            'type' => 2,
            'rekening_type' => 'internal',
            'bankCode' => $bca->code,
        ]);

        $this->internalBankPribadi = UserBank::create([
            'code' => 'UB-INT-P',
            'accountNumber' => '0200414866',
            'accountName' => 'HENDRI WIJAYA',
            'type' => 2,
            'rekening_type' => 'internal',
            'bankCode' => $bca->code,
        ]);

        $this->externalVendorBank = UserBank::create([
            'code' => 'UB-EXT-WIWIN',
            'accountNumber' => '0200640241',
            'accountName' => 'Wiwin Wahyudi',
            'type' => 2,
            'rekening_type' => 'external',
            'bankCode' => $bca->code,
        ]);

        $this->liveMutationPhl = LiveMutation::create([
            'code' => 'LM-PHL',
            'userBankCode' => $this->internalBankPhl->code,
            'debit' => 50000000,
            'credit' => 0,
            'balance' => 50000000,
        ]);

        $this->liveMutationWtms = LiveMutation::create([
            'code' => 'LM-WTMS',
            'userBankCode' => $this->internalBankWtms->code,
            'debit' => 50000000,
            'credit' => 0,
            'balance' => 50000000,
        ]);

        $this->liveMutationPribadi = LiveMutation::create([
            'code' => 'LM-P',
            'userBankCode' => $this->internalBankPribadi->code,
            'debit' => 50000000,
            'credit' => 0,
            'balance' => 50000000,
        ]);

        $this->liveMutationVendor = LiveMutation::create([
            'code' => 'LM-WIWIN',
            'userBankCode' => $this->externalVendorBank->code,
            'debit' => 50000000,
            'credit' => 0,
            'balance' => 50000000,
        ]);

        $year = (int) now()->format('Y');
        foreach (['P', 'PHL', 'WTMS'] as $prefix) {
            DB::table('vendor_nota_sequence')->insert([
                'prefix' => $prefix,
                'year' => $year,
                'last_sequence' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
