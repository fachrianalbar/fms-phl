<?php

namespace Tests\Unit;

use App\Models\Finance\Invoice;
use App\Models\Finance\InvoiceDetail;
use App\Models\Master\Customer;
use App\Models\Operational\Order;
use App\Models\Operational\OrderCost;
use App\Services\Finance\InvoiceService;
use Illuminate\Support\Collection;
use Tests\TestCase;

class InvoiceTaxCalculationTest extends TestCase
{
    public function test_pph_can_use_route_amount_only(): void
    {
        $invoice = $this->invoiceWithTaxBasis('route');

        $totals = app(InvoiceService::class)->calculateInvoiceAmount($invoice);

        $this->assertSame(1_000_000, $totals['routeTotal']);
        $this->assertSame(200_000, $totals['onChargeTotal']);
        $this->assertSame(1_200_000, $totals['subtotal']);
        $this->assertSame(132_000, $totals['ppn']);
        $this->assertSame(1_000_000, $totals['pphBaseAmount']);
        $this->assertSame(20_000, $totals['pph']);
        $this->assertSame(1_312_000, $totals['total']);
    }

    public function test_pph_can_use_total_dpp_including_on_charge(): void
    {
        $invoice = $this->invoiceWithTaxBasis('subtotal');

        $totals = app(InvoiceService::class)->calculateInvoiceAmount($invoice);

        $this->assertSame(1_200_000, $totals['pphBaseAmount']);
        $this->assertSame(24_000, $totals['pph']);
        $this->assertSame(1_308_000, $totals['total']);
    }

    public function test_pph_per_order_mode_respects_order_overrides_even_when_customer_default_is_route(): void
    {
        $customer = new Customer(['pphBaseType' => 'route', 'ppn' => 11, 'pph' => 2]);

        $defaultOrder = new Order(['routeAmount' => 1_000_000, 'pph_include_on_charge' => false]);
        $defaultOrder->setRelation('customer', $customer);
        $defaultOrder->setRelation('cost', new Collection([
            new OrderCost(['type' => 'On Charge', 'nominal' => 200_000]),
        ]));

        $overriddenOrder = new Order(['routeAmount' => 1_000_000, 'pph_include_on_charge' => true]);
        $overriddenOrder->setRelation('customer', $customer);
        $overriddenOrder->setRelation('cost', new Collection([
            new OrderCost(['type' => 'On Charge', 'nominal' => 300_000]),
        ]));

        $detail1 = new InvoiceDetail();
        $detail1->setRelation('order', $defaultOrder);
        $detail2 = new InvoiceDetail();
        $detail2->setRelation('order', $overriddenOrder);

        $invoice = new Invoice([
            'usePpn' => true,
            'usePph' => true,
            'ppnRate' => 11,
            'pphRate' => 2,
            'pphBaseType' => 'order',
        ]);
        $invoice->setRelation('customer', $customer);
        $invoice->setRelation('details', new Collection([$detail1, $detail2]));

        $totals = app(InvoiceService::class)->calculateInvoiceAmount($invoice);

        $this->assertSame(2_000_000, $totals['routeTotal']);
        $this->assertSame(500_000, $totals['onChargeTotal']);
        $this->assertSame(2_500_000, $totals['subtotal']);
        $this->assertSame(2_300_000, $totals['pphBaseAmount']);
        $this->assertSame(46_000, $totals['pph']);
    }

    public function test_pph_per_order_mode_respects_order_override_to_exclude_when_customer_default_is_subtotal(): void
    {
        $customer = new Customer(['pphBaseType' => 'subtotal', 'ppn' => 11, 'pph' => 2]);

        $overriddenOrder = new Order(['routeAmount' => 1_000_000, 'pph_include_on_charge' => false]);
        $overriddenOrder->setRelation('customer', $customer);
        $overriddenOrder->setRelation('cost', new Collection([
            new OrderCost(['type' => 'On Charge', 'nominal' => 200_000]),
        ]));

        $defaultOrder = new Order(['routeAmount' => 1_000_000, 'pph_include_on_charge' => true]);
        $defaultOrder->setRelation('customer', $customer);
        $defaultOrder->setRelation('cost', new Collection([
            new OrderCost(['type' => 'On Charge', 'nominal' => 300_000]),
        ]));

        $detail1 = new InvoiceDetail();
        $detail1->setRelation('order', $overriddenOrder);
        $detail2 = new InvoiceDetail();
        $detail2->setRelation('order', $defaultOrder);

        $invoice = new Invoice([
            'usePpn' => false,
            'usePph' => true,
            'ppnRate' => 0,
            'pphRate' => 2,
            'pphBaseType' => 'order',
        ]);
        $invoice->setRelation('customer', $customer);
        $invoice->setRelation('details', new Collection([$detail1, $detail2]));

        $totals = app(InvoiceService::class)->calculateInvoiceAmount($invoice);

        $this->assertSame(2_300_000, $totals['pphBaseAmount']);
        $this->assertSame(46_000, $totals['pph']);
    }

    private function invoiceWithTaxBasis(string $basis): Invoice
    {
        $onCharge = new OrderCost([
            'type' => 'On Charge',
            'nominal' => 200_000,
        ]);

        $ignoredCost = new OrderCost([
            'type' => 'Operational',
            'nominal' => 50_000,
        ]);

        $order = new Order(['routeAmount' => 1_000_000]);
        $order->setRelation('cost', new Collection([$onCharge, $ignoredCost]));

        $detail = new InvoiceDetail();
        $detail->setRelation('order', $order);

        $invoice = new Invoice([
            'usePpn' => true,
            'usePph' => true,
            'ppnRate' => 11,
            'pphRate' => 2,
            'pphBaseType' => $basis,
        ]);
        $invoice->setRelation('details', new Collection([$detail]));

        return $invoice;
    }
}
