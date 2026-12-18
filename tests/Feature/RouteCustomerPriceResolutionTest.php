<?php

namespace Tests\Feature;

use App\Models\Data\Route;
use App\Models\Master\Customer;
use App\Models\Master\Fleet;
use App\Models\Operational\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class RouteCustomerPriceResolutionTest extends TestCase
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

    private function makeRoute(string $customerCode, float $price, float $personal): Route
    {
        $unique = strtoupper(substr(md5(uniqid('', true)), 0, 10));

        return Route::query()->create([
            'code' => 'TST-RT-'.$unique,
            'name' => 'Engkel',
            'customerCode' => $customerCode,
            'originLocationCode' => 'TST-ORG',
            'destinationLocationCode' => 'TST-DST',
            'routeTypeCode' => 'TONASE',
            'materialCode' => 'TST-MAT',
            'description' => 'Kopi',
            'price' => $price,
            'personalVendorPrice' => $personal,
        ]);
    }

    public function test_calculate_price_resolves_route_of_order_customer(): void
    {
        $customers = Customer::query()->limit(2)->get();
        $this->assertCount(2, $customers);
        [$owner, $other] = [$customers[0], $customers[1]];

        $routeOwner = $this->makeRoute($owner->code, 450, 425);
        $routeOther = $this->makeRoute($other->code, 459, 432);

        $fleet = Fleet::query()->whereNotNull('fleetCompanyCode')->firstOrFail();

        $response = $this->actingAs($this->admin)->postJson(route('ajax.order-calculate-price'), [
            'customerCode' => $other->code,
            'fleetCode' => $fleet->code,
            'routeCode' => $routeOwner->code,
            'orderDate' => '2026-12-18',
            'qty' => 21080,
        ]);

        $response->assertOk();
        $this->assertTrue($response->json('routeCustomerMismatch'));
        $this->assertSame($routeOther->code, $response->json('resolvedRouteCode'));
        $this->assertEquals(459.0, (float) $response->json('price'));
        $this->assertEquals(459 * 21080, (float) $response->json('routeAmount'));
    }

    public function test_return_do_master_price_update_swaps_to_customer_route(): void
    {
        $customers = Customer::query()->limit(2)->get();
        [$owner, $other] = [$customers[0], $customers[1]];

        $routeOwner = $this->makeRoute($owner->code, 450, 425);
        $routeOther = $this->makeRoute($other->code, 459, 432);

        $fleet = Fleet::query()->whereNotNull('fleetCompanyCode')->firstOrFail();
        $unique = strtoupper(substr(md5(uniqid('', true)), 0, 8));

        $order = Order::query()->create([
            'code' => 'TST-ORD-'.$unique,
            'shipmentNumber' => 'TST/SHP/'.$unique.'/2026',
            'orderDate' => '2026-12-18',
            'customerCode' => $other->code,
            'fleetCode' => $fleet->code,
            'plateNumber' => $fleet->plateNumber,
            'routeCode' => $routeOwner->code,
            'qty' => 21080,
            'price' => 450,
            'routeAmount' => 450 * 21080,
            'vendorPrice' => 0,
            'vendorPriceSingle' => 0,
            'personalVendorPrice' => 0,
            'personalVendorPriceSingle' => 0,
            'status' => 5,
            'returnDate' => '2026-12-18',
        ]);

        $response = $this->actingAs($this->admin)->put(route('operational.return-do.update-order', $order->code), [
            'customerCode' => $other->code,
            'fleetCode' => $fleet->code,
            'driverCode' => $order->driverCode,
            'orderDate' => '2026-12-18',
            'shipmentNumber' => $order->shipmentNumber,
            'routeData' => $routeOwner->code,
            'qty' => 21080,
            'routeAmount' => 450 * 21080,
            'update_master_price' => '1',
            'confirm_return' => '1',
        ]);

        $response->assertSessionHasNoErrors();

        $fresh = $order->fresh();
        $this->assertSame($routeOther->code, $fresh->routeCode);
        $this->assertEquals(459.0, (float) $fresh->price);
        $this->assertEquals(459 * 21080, (float) $fresh->routeAmount);
    }
}
