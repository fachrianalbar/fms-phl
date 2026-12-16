<?php

namespace Tests\Feature;

use App\Models\Data\Route;
use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceDetail;
use App\Models\Finance\InvoicePayment;
use App\Models\Finance\InvoicePaymentClaim;
use App\Models\Master\Customer;
use App\Models\Master\Employee;
use App\Models\Master\Fleet;
use App\Models\Operational\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class OperationalPphOnChargeEditTest extends TestCase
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

    private function createTestOrder(int $status, bool $pphIncludeOnCharge = true): Order
    {
        $customer = Customer::query()->firstOrFail();
        $fleet = Fleet::query()->whereNotNull('fleetCompanyCode')->firstOrFail();
        $route = Route::query()->where('customerCode', $customer->code)->first() ?? Route::query()->firstOrFail();
        $driver = Employee::query()->first();

        $unique = strtoupper(substr(md5(uniqid('', true)), 0, 8));

        return Order::query()->create([
            'code' => 'TST-ORD-'.$unique,
            'shipmentNumber' => 'TST/SHP/'.$unique.'/2026',
            'orderDate' => '2026-12-15',
            'customerCode' => $customer->code,
            'fleetCode' => $fleet->code,
            'plateNumber' => $fleet->plateNumber,
            'driverCode' => $driver?->code,
            'driverName' => $driver?->name,
            'routeCode' => $route->code,
            'qty' => 1,
            'price' => (float) ($route->price ?? 1000000),
            'routeAmount' => (float) ($route->price ?? 1000000),
            'vendorPrice' => 0,
            'vendorPriceSingle' => 0,
            'personalVendorPrice' => 0,
            'personalVendorPriceSingle' => 0,
            'pph_include_on_charge' => $pphIncludeOnCharge,
            'status' => $status,
            'returnDate' => $status >= 4 ? '2026-12-15' : null,
            'notes' => 'Order test PPh on-charge',
        ]);
    }

    private function linkInvoice(Order $order): Invoice
    {
        $unique = strtoupper(substr(md5(uniqid('', true)), 0, 8));
        $invoice = Invoice::query()->create([
            'code' => 'TST-INV-'.$unique,
            'invoiceNumber' => 'INV/TST/'.$unique.'/12/2026',
            'invoiceDate' => '2026-12-15',
            'overdueDate' => '2026-12-17',
            'customerCode' => $order->customerCode,
            'invoiceAmount' => (int) round((float) $order->routeAmount),
            'routeAmount' => (int) round((float) $order->routeAmount),
            'onChargeAmount' => 0,
            'ppnAmount' => 0,
            'pphAmount' => 0,
            'usePpn' => false,
            'usePph' => true,
            'ppnRate' => 0,
            'pphRate' => 2,
            'pphBaseType' => 'subtotal',
            'pphBaseAmount' => (int) round((float) $order->routeAmount),
            'status' => Invoice::STATUS_CREATE,
        ]);

        InvoiceDetail::query()->create([
            'code' => 'TST-INVD-'.$unique,
            'invoiceCode' => $invoice->code,
            'orderCode' => $order->code,
        ]);

        return $invoice;
    }

    private function baseUpdatePayload(Order $order, array $overrides = []): array
    {
        return array_merge([
            'customerCode' => $order->customerCode,
            'fleetCode' => $order->fleetCode,
            'driverCode' => $order->driverCode,
            'orderDate' => $order->orderDate,
            'shipmentNumber' => $order->shipmentNumber,
            'routeData' => $order->routeCode,
            'qty' => $order->qty,
            'routeAmount' => $order->routeAmount,
            'notes' => $order->notes,
            'confirm_return' => '0',
        ], $overrides);
    }

    public function test_not_return_do_edit_shows_and_updates_pph_include_on_charge(): void
    {
        $order = $this->createTestOrder(3, true);

        $this->actingAs($this->admin)
            ->get(route('operational.not-return-do.edit-order', $order->code))
            ->assertOk()
            ->assertSee('name="pph_include_on_charge"', false)
            ->assertDontSee('Pengaturan PPh terkunci');

        $this->actingAs($this->admin)
            ->putJson(
                route('operational.not-return-do.update-order', $order->code),
                $this->baseUpdatePayload($order, ['pph_include_on_charge' => '0'])
            )
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertFalse((bool) $order->fresh()->pph_include_on_charge);

        $this->actingAs($this->admin)
            ->putJson(
                route('operational.not-return-do.update-order', $order->code),
                $this->baseUpdatePayload($order, ['pph_include_on_charge' => '1'])
            )
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertTrue((bool) $order->fresh()->pph_include_on_charge);
    }

    public function test_return_do_edit_shows_and_updates_pph_include_on_charge_when_uninvoiced(): void
    {
        $order = $this->createTestOrder(4, true);

        $this->actingAs($this->admin)
            ->get(route('operational.return-do.edit-order', $order->code))
            ->assertOk()
            ->assertSee('name="pph_include_on_charge"', false)
            ->assertDontSee('Pengaturan PPh terkunci');

        $this->actingAs($this->admin)
            ->putJson(
                route('operational.return-do.update-order', $order->code),
                $this->baseUpdatePayload($order, [
                    'returnDate' => '2026-12-15',
                    'pph_include_on_charge' => '0',
                ])
            )
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertFalse((bool) $order->fresh()->pph_include_on_charge);
        $this->assertSame(4, (int) $order->fresh()->status);

        $this->actingAs($this->admin)
            ->putJson(
                route('operational.return-do.update-order', $order->code),
                $this->baseUpdatePayload($order, [
                    'returnDate' => '2026-12-15',
                    'pph_include_on_charge' => '1',
                ])
            )
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertTrue((bool) $order->fresh()->pph_include_on_charge);
    }

    public function test_return_do_edit_allows_toggle_and_preserves_status_5_when_invoice_unpaid(): void
    {
        $order = $this->createTestOrder(5, true);
        $invoice = $this->linkInvoice($order);

        $this->assertFalse($order->fresh()->isPphOnChargeLocked());

        $this->actingAs($this->admin)
            ->get(route('operational.return-do.edit-order', $order->code))
            ->assertOk()
            ->assertSee($invoice->invoiceNumber)
            ->assertSee('hitung ulang faktur')
            ->assertDontSee('Pengaturan PPh terkunci');

        $this->actingAs($this->admin)
            ->putJson(
                route('operational.return-do.update-order', $order->code),
                $this->baseUpdatePayload($order, [
                    'returnDate' => '2026-12-15',
                    'pph_include_on_charge' => '0',
                ])
            )
            ->assertOk()
            ->assertJson(['success' => true]);

        $fresh = $order->fresh();
        $this->assertFalse((bool) $fresh->pph_include_on_charge);
        $this->assertSame(5, (int) $fresh->status);
    }

    public function test_return_do_edit_locks_pph_include_on_charge_when_invoice_has_payment(): void
    {
        $order = $this->createTestOrder(5, true);
        $invoice = $this->linkInvoice($order);

        InvoicePayment::query()->create([
            'code' => 'TST-PAY-'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
            'paymentDate' => '2026-12-16',
            'invoiceCode' => $invoice->code,
            'nominal' => 100000,
            'amount' => 100000,
            'ppnAmount' => 0,
            'pphAmount' => 0,
        ]);

        $this->assertTrue($order->fresh()->isPphOnChargeLocked());

        $this->actingAs($this->admin)
            ->get(route('operational.return-do.edit-order', $order->code))
            ->assertOk()
            ->assertSee('Terkunci')
            ->assertSee('Pengaturan PPh terkunci')
            ->assertSee($invoice->invoiceNumber);

        // Upaya bypass payload dari request tetap ditolak oleh backend.
        $this->actingAs($this->admin)
            ->putJson(
                route('operational.return-do.update-order', $order->code),
                $this->baseUpdatePayload($order, [
                    'returnDate' => '2026-12-15',
                    'pph_include_on_charge' => '0',
                ])
            )
            ->assertOk()
            ->assertJson(['success' => true]);

        $fresh = $order->fresh();
        $this->assertTrue((bool) $fresh->pph_include_on_charge);
        $this->assertSame(5, (int) $fresh->status);
    }

    public function test_pph_include_on_charge_locks_when_invoice_has_claim_and_on_order_edit(): void
    {
        $order = $this->createTestOrder(5, false);
        $invoice = $this->linkInvoice($order);

        InvoicePaymentClaim::query()->create([
            'code' => 'TST-CLM-'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
            'invoiceCode' => $invoice->code,
            'description' => 'Claim test',
            'amount' => 50000,
        ]);

        $this->assertTrue($order->fresh()->isPphOnChargeLocked());

        $this->actingAs($this->admin)
            ->get(route('operational.order.edit', $order->id))
            ->assertOk()
            ->assertSee('Terkunci')
            ->assertSee('Pengaturan PPh terkunci');

        $this->actingAs($this->admin)
            ->putJson(
                route('operational.return-do.update-order', $order->code),
                $this->baseUpdatePayload($order, [
                    'returnDate' => '2026-12-15',
                    'pph_include_on_charge' => '1',
                ])
            )
            ->assertOk()
            ->assertJson(['success' => true]);

        // Nilai awal false tetap dipertahankan karena faktur memiliki claim.
        $this->assertFalse((bool) $order->fresh()->pph_include_on_charge);

        // Proteksi kunci juga berlaku lewat jalur update menu Order.
        $this->actingAs($this->admin)
            ->put(
                route('operational.order.update', $order->id),
                $this->baseUpdatePayload($order, [
                    'pph_include_on_charge' => '1',
                ])
            );

        $this->assertFalse((bool) $order->fresh()->pph_include_on_charge);
    }

    public function test_route_default_customer_allows_per_order_override_in_invoice_and_direct_payment(): void
    {
        $customer = Customer::query()->firstOrFail();
        $customer->update([
            'pph' => 2,
            'pphBaseType' => 'route',
        ]);

        // Order 1 ikut default customer (route -> false); Order 2 dioverride jadi true
        $orderDefault = $this->createTestOrder(4, false);
        $orderDefault->update(['customerCode' => $customer->code, 'price' => 1_000_000, 'routeAmount' => 1_000_000]);
        $orderDefault->cost()->create([
            'code' => 'TST-OCT-'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
            'componentType' => 'OB',
            'componentName' => 'Biaya Bongkar',
            'nominal' => 200_000,
            'type' => 'On Charge',
            'is_route' => 0,
        ]);

        $orderOverride = $this->createTestOrder(4, false);
        $orderOverride->update(['customerCode' => $customer->code, 'price' => 1_000_000, 'routeAmount' => 1_000_000]);
        $orderOverride->cost()->create([
            'code' => 'TST-OCT-'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
            'componentType' => 'OB',
            'componentName' => 'Biaya Bongkar',
            'nominal' => 300_000,
            'type' => 'On Charge',
            'is_route' => 0,
        ]);

        // Override Order 2 via DO Kembali -> pph_include_on_charge = 1
        $this->actingAs($this->admin)
            ->putJson(
                route('operational.return-do.update-order', $orderOverride->code),
                $this->baseUpdatePayload($orderOverride, [
                    'returnDate' => '2026-12-15',
                    'pph_include_on_charge' => '1',
                ])
            )
            ->assertOk()
            ->assertJson(['success' => true]);

        $orderDefault->refresh()->load(['cost', 'customer']);
        $orderOverride->refresh()->load(['cost', 'customer']);

        $this->assertFalse($orderDefault->resolvesPphIncludeOnCharge());
        $this->assertTrue($orderOverride->resolvesPphIncludeOnCharge());

        // Cek Invoice dengan mode default 'order': hanya OB Order 2 (300rb) yang masuk dasar PPh
        $invoice = $this->linkInvoice($orderDefault);
        $invoice->update(['pphBaseType' => 'order', 'pphRate' => 2, 'usePph' => true]);
        InvoiceDetail::query()->create([
            'code' => 'TST-INVD-'.strtoupper(substr(md5(uniqid('', true)), 0, 8)),
            'invoiceCode' => $invoice->code,
            'orderCode' => $orderOverride->code,
        ]);

        $totals = app(\App\Services\Finance\InvoiceService::class)
            ->calculateInvoiceAmount($invoice->fresh(['details.order.cost', 'details.order.customer', 'customer']));

        $this->assertSame(2_000_000, $totals['routeTotal']);
        $this->assertSame(500_000, $totals['onChargeTotal']);
        $this->assertSame(2_300_000, $totals['pphBaseAmount']);
        $this->assertSame(46_000, $totals['pph']);

        // Cek DirectPaymentService::orderFinancials() untuk kedua order
        $dpSvc = app(\App\Services\Finance\DirectPaymentService::class);
        $finDefault = $dpSvc->orderFinancials($orderDefault);
        $finOverride = $dpSvc->orderFinancials($orderOverride);

        $this->assertEqualsWithDelta(20_000.0, $finDefault['pph'], 0.01);
        $this->assertEqualsWithDelta(26_000.0, $finOverride['pph'], 0.01);
    }
}
