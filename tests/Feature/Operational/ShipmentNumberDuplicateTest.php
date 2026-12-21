<?php

namespace Tests\Feature\Operational;

use App\Models\Master\Customer;
use App\Models\Operational\Order;
use App\Services\Operational\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShipmentNumberDuplicateTest extends TestCase
{
    public function test_shipment_format_skips_soft_deleted_numbers(): void
    {
        $customer = Customer::query()->with('company')->whereNull('deleted_at')->first();
        $this->assertNotNull($customer);

        $format = $customer->company->format;
        $year = now()->year;

        $makeOrder = function (string $shipmentNumber) use ($customer) {
            return Order::create([
                'code' => 'ORD-TEST-'.Str::upper(Str::random(8)),
                'customerCode' => $customer->code,
                'shipmentNumber' => $shipmentNumber,
                'orderDate' => now()->format('Y-m-d'),
                'status' => 3,
                'qty' => 1,
                'price' => 1000,
                'routeAmount' => 1000,
                'vendorPriceSingle' => 0,
                'vendorPrice' => 0,
                'personalVendorPriceSingle' => 0,
                'personalVendorPrice' => 0,
            ]);
        };

        $active = $makeOrder("{$format}/{$customer->code}/00998/{$year}");
        $deleted = $makeOrder("{$format}/{$customer->code}/00999/{$year}");
        $deleted->delete();

        $next = app(OrderService::class)->shipmentFormat($customer->id);

        $this->assertStringEndsWith("/01000/{$year}", $next, 'Nomor milik order terhapus tidak boleh dipakai ulang.');

        $active->forceDelete();
        $deleted->forceDelete();
    }

    public function test_unique_code_resolve_ignores_own_id_but_not_trashed(): void
    {
        $customer = Customer::query()->with('company')->whereNull('deleted_at')->first();
        $format = $customer->company->format;
        $year = now()->year;

        $deleted = Order::create([
            'code' => 'ORD-TEST-'.Str::upper(Str::random(8)),
            'customerCode' => $customer->code,
            'shipmentNumber' => "{$format}/{$customer->code}/00997/{$year}",
            'orderDate' => now()->format('Y-m-d'),
            'status' => 3,
            'qty' => 1,
            'price' => 1000,
            'routeAmount' => 1000,
                'vendorPriceSingle' => 0,
                'vendorPrice' => 0,
                'personalVendorPriceSingle' => 0,
                'personalVendorPrice' => 0,
        ]);
        $deleted->delete();

        $resolved = app(\App\Services\UniqueCodeService::class)->resolve(
            model: Order::class,
            field: 'shipmentNumber',
            requestedCode: "{$format}/{$customer->code}/00997/{$year}",
            normalize: fn ($value) => mb_strtoupper(trim($value)),
        );

        $this->assertNotSame("{$format}/{$customer->code}/00997/{$year}", $resolved->resolvedCode);

        $deleted->forceDelete();
    }
}
