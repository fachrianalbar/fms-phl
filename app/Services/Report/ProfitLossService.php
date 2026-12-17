<?php

namespace App\Services\Report;

use App\Models\Data\TonaseBonus;
use App\Models\Master\Fleet;
use App\Models\Operational\Order;
use App\Models\Warehouse\Maintenance;
use App\Traits\LogActivity;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProfitLossService
{
    use LogActivity;

    protected $order;

    protected $maintenance;

    protected ?Collection $tonaseBonuses = null;

    public function __construct(Order $order, Maintenance $maintenance)
    {
        $this->order = $order;
        $this->maintenance = $maintenance;
    }

    /**
     * Standard eager-loading relations for profit & loss fleet queries.
     */
    public function fleetReportRelations(?string $startDate = null, ?string $endDate = null): array
    {
        $start = $this->normalizeDate($startDate);
        $end = $this->normalizeDate($endDate);

        return [
            'company',
            'orders' => function ($query) use ($start, $end) {
                if ($start) {
                    $query->where('orderDate', '>=', $start);
                }
                if ($end) {
                    $query->where('orderDate', '<=', $end);
                }
            },
            'maintenances' => function ($query) use ($start, $end) {
                if ($start) {
                    $query->where('date', '>=', $start);
                }
                if ($end) {
                    $query->where('date', '<=', $end);
                }
            },
            'orders.customer',
            'orders.route.routeDetail.costComponent',
            'orders.cost.costComponent',
            'orders.invoiceDetail.invoice.details.order.cost',
            'orders.orderPayment',
            'maintenances.details.item',
        ];
    }

    /**
     * Resolve basic sales for an order using vendorPrice or personalVendorPrice fallback.
     */
    public function resolveOrderVendorSales(Order $order): float
    {
        $vendorPrice = (float) ($order->vendorPrice ?? 0);
        $personalVendorPrice = (float) ($order->personalVendorPrice ?? 0);

        return $vendorPrice > 0 ? $vendorPrice : $personalVendorPrice;
    }

    /**
     * Resolve PPh tax for an order from its invoice (prorated for multi-order invoices),
     * direct payment nota, or customer master fallback when unbilled.
     */
    public function resolveOrderTax(Order $order, array &$invoiceWeightCache = []): float
    {
        return $this->resolveOrderTaxDetails($order, $invoiceWeightCache)['amount'];
    }

    /**
     * Resolve PPh tax amount along with its source metadata ('invoice', 'direct_payment', 'customer_estimate', 'none').
     *
     * @return array{amount: float, source: string, rate: ?float}
     */
    public function resolveOrderTaxDetails(Order $order, array &$invoiceWeightCache = []): array
    {
        $invoice = $order->invoiceDetail?->invoice;
        if ($invoice) {
            $invoicePph = (float) ($invoice->pphAmount ?? 0);
            if ($invoicePph <= 0) {
                return ['amount' => 0.0, 'source' => 'invoice', 'rate' => null];
            }

            $details = $invoice->details ?? collect();
            if ($details->count() <= 1) {
                return [
                    'amount' => $invoicePph,
                    'source' => 'invoice',
                    'rate' => $invoice->pphRate !== null ? (float) $invoice->pphRate : null,
                ];
            }

            $baseType = in_array($invoice->pphBaseType, ['order', 'route', 'subtotal'], true)
                ? $invoice->pphBaseType
                : 'subtotal';
            $orderWeight = $this->resolveOrderInvoiceWeight($order, $baseType);

            $cacheKey = spl_object_id($invoice).'|'.$baseType.'|'.$details->count();
            if (! array_key_exists($cacheKey, $invoiceWeightCache)) {
                $totalWeight = 0.0;
                foreach ($details as $detail) {
                    if ($detail->order) {
                        $totalWeight += $this->resolveOrderInvoiceWeight($detail->order, $baseType);
                    }
                }
                $invoiceWeightCache[$cacheKey] = $totalWeight;
            }

            $totalWeight = $invoiceWeightCache[$cacheKey];
            $prorated = $totalWeight > 0 ? round($invoicePph * ($orderWeight / $totalWeight), 2) : 0.0;

            return [
                'amount' => $prorated,
                'source' => 'invoice',
                'rate' => $invoice->pphRate !== null ? (float) $invoice->pphRate : null,
            ];
        }

        if ($order->orderPayment && $order->orderPayment->pph !== null) {
            return [
                'amount' => (float) $order->orderPayment->pph,
                'source' => 'direct_payment',
                'rate' => $order->orderPayment->pph_percent !== null ? (float) $order->orderPayment->pph_percent : null,
            ];
        }

        $estimated = $this->resolveEstimatedCustomerTax($order);
        if ($estimated > 0) {
            return [
                'amount' => $estimated,
                'source' => 'customer_estimate',
                'rate' => (float) ($order->customer?->pph ?? 0),
            ];
        }

        return ['amount' => 0.0, 'source' => 'none', 'rate' => null];
    }

    /**
     * Estimate PPh tax from master customer configuration when an order has neither an invoice
     * nor a direct-payment PPh snapshot.
     */
    public function resolveEstimatedCustomerTax(Order $order): float
    {
        $customer = $order->customer;
        $pphRate = (float) ($customer?->pph ?? 0);
        if ($pphRate <= 0) {
            return 0.0;
        }

        $includeOnCharge = $order->resolvesPphIncludeOnCharge($customer?->pphBaseType);
        $dpp = $this->resolveOrderInvoiceWeight($order, $includeOnCharge ? 'subtotal' : 'route');
        if ($dpp <= 0) {
            return 0.0;
        }

        return round($dpp * ($pphRate / 100), 2);
    }

    /**
     * Compute the proration weight (or DPP base) of an order based on pphBaseType.
     */
    protected function resolveOrderInvoiceWeight(Order $order, string $baseType): float
    {
        $routeAmount = (float) ($order->routeAmount ?? 0);
        $weight = $routeAmount > 0
            ? $routeAmount
            : ((float) ($order->qty ?? 0) * (float) ($order->price ?? 0));

        if ($baseType !== 'route' && $order->resolvesPphIncludeOnCharge($baseType === 'order' ? null : $baseType)) {
            foreach ($order->cost ?? [] as $cost) {
                if (strtolower(trim((string) ($cost->type ?? ''))) === 'on charge') {
                    $weight += (float) ($cost->nominal ?? 0);
                }
            }
        }

        return $weight;
    }

    /**
     * Calculate basic allowance (Allowance & Allowance Office) for an order safely.
     */
    public function calculateOrderAllowance(Order $order): float
    {
        $route = $order->route;
        if (! $route) {
            return 0.0;
        }

        $allowance = 0.0;
        $routePrice = (float) ($route->price ?? 0);

        foreach ($route->routeDetail ?? [] as $itemRoute) {
            $componentType = $itemRoute->costComponent?->type;
            if (! in_array($componentType, ['Allowance', 'Allowance Office'], true)) {
                continue;
            }

            $amount = (float) ($itemRoute->amount ?? 0);
            if ($amount != 0.0) {
                $allowance += $amount;
            }

            $percentage = (float) ($itemRoute->percentage ?? 0);
            if ($percentage != 0.0) {
                $allowance += $routePrice * ($percentage / 100);
            }
        }

        return $allowance;
    }

    /**
     * Calculate full profit & loss summary metrics for a fleet.
     */
    /**
     * Kelompokkan biaya order: gaji, komisi, atau operasional.
     * Mengikuti tipe komponen master, dengan fallback nama komponen.
     */
    protected function classifyOrderCostBucket($cost): string
    {
        $masterType = strtolower(trim((string) ($cost->costComponent?->type ?? '')));
        $name = strtolower(trim((string) ($cost->componentName ?? '')));

        if ($masterType === 'commission' || str_contains($name, 'komisi')) {
            return 'commission';
        }
        if ($masterType === 'salary' || str_contains($name, 'gaji')) {
            return 'salary';
        }

        return 'other';
    }

    public function calculateFleetSummary(Fleet $fleet, ?Collection $tonaseBonuses = null): array
    {
        $tonaseBonuses ??= ($this->tonaseBonuses ??= TonaseBonus::all());

        $basicSales = 0.0;
        $basicAllowance = 0.0;
        $additionalCost = 0.0;
        $salaryCost = 0.0;
        $commissionCost = 0.0;
        $tonase = 0.0;
        $tax = 0.0;
        $invoiceWeightCache = [];

        foreach ($fleet->orders ?? [] as $order) {
            $basicSales += $this->resolveOrderVendorSales($order);
            $basicAllowance += $this->calculateOrderAllowance($order);

            // Biaya ditagihkan (on charge) hanya masuk omset. Baris Off Charge
            // kembaran komponen yang sama tidak dihitung lagi sebagai biaya.
            $onChargeNames = collect($order->cost ?? [])
                ->filter(fn ($cost) => strtolower(trim((string) ($cost->type ?? ''))) === 'on charge')
                ->map(fn ($cost) => strtolower(trim((string) ($cost->componentName ?? ''))))
                ->filter(fn (string $name) => $name !== '')
                ->all();

            foreach ($order->cost ?? [] as $cost) {
                $nominal = (float) ($cost->nominal ?? 0);
                if (strtolower(trim((string) ($cost->type ?? ''))) === 'on charge') {
                    $basicSales += $nominal;
                    continue;
                }
                if (in_array(strtolower(trim((string) ($cost->componentName ?? ''))), $onChargeNames, true)) {
                    continue;
                }
                match ($this->classifyOrderCostBucket($cost)) {
                    'salary' => $salaryCost += $nominal,
                    'commission' => $commissionCost += $nominal,
                    default => $additionalCost += $nominal,
                };
            }

            $orderQty = (float) ($order->qty ?? 0);
            $bonus = $tonaseBonuses->first(
                fn ($item) => (float) $item->min <= $orderQty && (float) $item->max >= $orderQty
            );
            if ($bonus) {
                $tonase += (float) ($bonus->value ?? 0);
            }

            $tax += $this->resolveOrderTax($order, $invoiceWeightCache);
        }

        $maintenance = 0.0;
        foreach ($fleet->maintenances ?? [] as $item) {
            foreach ($item->details ?? [] as $details) {
                $maintenance += (float) ($details->qty ?? 0) * (float) ($details->item?->price ?? 0);
            }
        }

        $operationalCost = $basicAllowance + $additionalCost + $tonase;
        $orderCost = $operationalCost + $salaryCost + $commissionCost;
        $netProfit = $basicSales - $orderCost - $maintenance - $tax;

        return [
            'basicSales' => $basicSales,
            'basicAllowance' => $basicAllowance,
            'additionalCost' => $additionalCost,
            'operationalCost' => $operationalCost,
            'salaryCost' => $salaryCost,
            'commissionCost' => $commissionCost,
            'tonase' => $tonase,
            'orderCost' => $orderCost,
            'maintenance' => $maintenance,
            'tax' => $tax,
            'netProfit' => $netProfit,
        ];
    }

    /**
     * Compute per-fleet summaries and aggregate KPI totals via lightweight SQL queries (no model hydration).
     *
     * @return array{perFleet: array<string, array<string, float>>, totals: array<string, float>}
     */
    public function calculatePerFleetSummaries(Builder $fleetQuery, ?string $startDate = null, ?string $endDate = null): array
    {
        $fleetCodeCounts = (clone $fleetQuery)
            ->pluck('fleet.code')
            ->filter()
            ->countBy();

        $emptyTotals = [
            'basicSales' => 0.0,
            'operationalCost' => 0.0,
            'salaryCost' => 0.0,
            'commissionCost' => 0.0,
            'orderCost' => 0.0,
            'maintenance' => 0.0,
            'tax' => 0.0,
            'netProfit' => 0.0,
        ];

        if ($fleetCodeCounts->isEmpty()) {
            return [
                'perFleet' => [],
                'totals' => $emptyTotals,
            ];
        }

        $fleetCodes = $fleetCodeCounts->keys()->values();
        $start = $this->normalizeDate($startDate);
        $end = $this->normalizeDate($endDate);

        $orderBaseQuery = function () use ($fleetCodes, $start, $end) {
            return DB::table('order as o')
                ->whereNull('o.deleted_at')
                ->whereIn('o.fleetCode', $fleetCodes)
                ->when($start, fn ($q) => $q->where('o.orderDate', '>=', $start))
                ->when($end, fn ($q) => $q->where('o.orderDate', '<=', $end));
        };

        $basicSalesByFleet = $orderBaseQuery()
            ->groupBy('o.fleetCode')
            ->select(
                'o.fleetCode',
                DB::raw('SUM(CASE WHEN COALESCE(o.vendorPrice, 0) > 0 THEN o.vendorPrice ELSE COALESCE(o.personalVendorPrice, 0) END) as total')
            )
            ->pluck('total', 'fleetCode');

        $twinExclusion = "(TRIM(COALESCE(order_cost.componentName, '')) = '' OR NOT EXISTS (SELECT 1 FROM order_cost oc2 WHERE oc2.orderCode = order_cost.orderCode AND LOWER(TRIM(COALESCE(oc2.componentName, ''))) = LOWER(TRIM(COALESCE(order_cost.componentName, ''))) AND LOWER(TRIM(COALESCE(oc2.type, ''))) = 'on charge'))";
        $offCharge = "LOWER(TRIM(COALESCE(order_cost.type, ''))) != 'on charge' AND {$twinExclusion}";
        $isCommission = "(LOWER(TRIM(COALESCE(cc.type, ''))) = 'commission' OR LOWER(COALESCE(order_cost.componentName, '')) LIKE '%komisi%')";
        $isSalary = "(LOWER(TRIM(COALESCE(cc.type, ''))) = 'salary' OR LOWER(COALESCE(order_cost.componentName, '')) LIKE '%gaji%')";

        $orderCostByFleet = $orderBaseQuery()
            ->join('order_cost', 'order_cost.orderCode', '=', 'o.code')
            ->leftJoin('cost_component as cc', function ($join) {
                $join->on('cc.code', '=', 'order_cost.componentType')
                    ->whereNull('cc.deleted_at');
            })
            ->groupBy('o.fleetCode')
            ->select(
                'o.fleetCode',
                DB::raw("SUM(CASE WHEN LOWER(TRIM(COALESCE(order_cost.type, ''))) = 'on charge' THEN COALESCE(order_cost.nominal, 0) ELSE 0 END) as on_charge_total"),
                DB::raw("SUM(CASE WHEN {$offCharge} AND {$isCommission} THEN COALESCE(order_cost.nominal, 0) ELSE 0 END) as commission_total"),
                DB::raw("SUM(CASE WHEN {$offCharge} AND NOT {$isCommission} AND {$isSalary} THEN COALESCE(order_cost.nominal, 0) ELSE 0 END) as salary_total"),
                DB::raw("SUM(CASE WHEN {$offCharge} AND NOT {$isCommission} AND NOT {$isSalary} THEN COALESCE(order_cost.nominal, 0) ELSE 0 END) as off_charge_total")
            )
            ->get()
            ->keyBy('fleetCode');

        $basicAllowanceByFleet = $orderBaseQuery()
            ->join('route', function ($join) {
                $join->on('route.code', '=', 'o.routeCode')
                    ->whereNull('route.deleted_at');
            })
            ->join('route_detail', function ($join) {
                $join->on('route_detail.routeCode', '=', 'route.code')
                    ->whereNull('route_detail.deleted_at');
            })
            ->join('cost_component', function ($join) {
                $join->on('cost_component.code', '=', 'route_detail.componentCode')
                    ->whereNull('cost_component.deleted_at');
            })
            ->whereIn('cost_component.type', ['Allowance', 'Allowance Office'])
            ->groupBy('o.fleetCode')
            ->select(
                'o.fleetCode',
                DB::raw('SUM(COALESCE(route_detail.amount, 0) + (COALESCE(route.price, 0) * (COALESCE(route_detail.percentage, 0) / 100))) as total')
            )
            ->pluck('total', 'fleetCode');

        $tonaseBonuses = $this->tonaseBonuses ??= TonaseBonus::all();
        $tonaseByFleet = [];
        if ($tonaseBonuses->isNotEmpty()) {
            foreach ($orderBaseQuery()->select('o.fleetCode', 'o.qty')->get() as $orderRow) {
                $orderQty = (float) ($orderRow->qty ?? 0);
                $bonus = $tonaseBonuses->first(
                    fn ($item) => (float) $item->min <= $orderQty && (float) $item->max >= $orderQty
                );
                if ($bonus) {
                    $tonaseByFleet[$orderRow->fleetCode] = ($tonaseByFleet[$orderRow->fleetCode] ?? 0.0) + (float) ($bonus->value ?? 0);
                }
            }
        }

        $maintenanceByFleet = DB::table('maintenance as m')
            ->join('maintenance_detail as md', function ($join) {
                $join->on('md.maintenanceCode', '=', 'm.code')
                    ->whereNull('md.deleted_at');
            })
            ->leftJoin('item as i', 'i.code', '=', 'md.itemCode')
            ->whereNull('m.deleted_at')
            ->whereIn('m.fleetCode', $fleetCodes)
            ->when($start, fn ($q) => $q->where('m.date', '>=', $start))
            ->when($end, fn ($q) => $q->where('m.date', '<=', $end))
            ->groupBy('m.fleetCode')
            ->select('m.fleetCode', DB::raw('SUM(COALESCE(md.qty, 0) * COALESCE(i.price, 0)) as total'))
            ->pluck('total', 'fleetCode');

        $taxByFleet = $this->calculateFilteredOrderTaxByFleet($orderBaseQuery);

        $perFleet = [];
        $totals = $emptyTotals;

        foreach ($fleetCodeCounts as $fleetCode => $count) {
            $costAgg = $orderCostByFleet->get($fleetCode);
            $onCharge = (float) ($costAgg->on_charge_total ?? 0.0);
            $basicSales = (float) ($basicSalesByFleet->get($fleetCode, 0.0)) + $onCharge;
            $basicAllowance = (float) ($basicAllowanceByFleet->get($fleetCode, 0.0));
            $additionalCost = (float) ($costAgg->off_charge_total ?? 0.0);
            $salaryCost = (float) ($costAgg->salary_total ?? 0.0);
            $commissionCost = (float) ($costAgg->commission_total ?? 0.0);
            $tonase = (float) ($tonaseByFleet[$fleetCode] ?? 0.0);
            $operationalCost = $basicAllowance + $additionalCost + $tonase;
            $orderCost = $operationalCost + $salaryCost + $commissionCost;
            $maintenance = (float) ($maintenanceByFleet->get($fleetCode, 0.0));
            $tax = (float) ($taxByFleet[$fleetCode] ?? 0.0);
            $netProfit = $basicSales - $orderCost - $maintenance - $tax;

            $perFleet[$fleetCode] = [
                'basicSales' => $basicSales,
                'basicAllowance' => $basicAllowance,
                'additionalCost' => $additionalCost,
                'operationalCost' => $operationalCost,
                'salaryCost' => $salaryCost,
                'commissionCost' => $commissionCost,
                'tonase' => $tonase,
                'orderCost' => $orderCost,
                'maintenance' => $maintenance,
                'tax' => $tax,
                'netProfit' => $netProfit,
            ];

            $totals['basicSales'] += $basicSales * $count;
            $totals['operationalCost'] += $operationalCost * $count;
            $totals['salaryCost'] += $salaryCost * $count;
            $totals['commissionCost'] += $commissionCost * $count;
            $totals['orderCost'] += $orderCost * $count;
            $totals['maintenance'] += $maintenance * $count;
            $totals['tax'] += $tax * $count;
            $totals['netProfit'] += $netProfit * $count;
        }

        return [
            'perFleet' => $perFleet,
            'totals' => $totals,
        ];
    }

    /**
     * Compute aggregate KPI totals for all filtered fleets via lightweight SQL queries.
     */
    public function calculateQuerySummaryTotals(Builder $fleetQuery, ?string $startDate = null, ?string $endDate = null): array
    {
        return $this->calculatePerFleetSummaries($fleetQuery, $startDate, $endDate)['totals'];
    }

    /**
     * Compute PPh tax per fleet for orders matching the filtered query without hydrating models.
     *
     * @return array<string, float>
     */
    protected function calculateFilteredOrderTaxByFleet(callable $orderBaseQuery): array
    {
        $taxByFleet = [];

        $directPaymentPerFleet = $orderBaseQuery()
            ->join('order_payment as op', 'op.orderCode', '=', 'o.code')
            ->leftJoin('invoice_detail as idet', function ($join) {
                $join->on('idet.orderCode', '=', 'o.code')
                    ->whereNull('idet.deleted_at');
            })
            ->leftJoin('invoice as inv', function ($join) {
                $join->on('inv.code', '=', 'idet.invoiceCode')
                    ->whereNull('inv.deleted_at');
            })
            ->whereNull('inv.id')
            ->whereNotNull('op.pph')
            ->groupBy('o.fleetCode')
            ->select('o.fleetCode', DB::raw('SUM(COALESCE(op.pph, 0)) as total'))
            ->pluck('total', 'fleetCode');

        foreach ($directPaymentPerFleet as $fleetCode => $amount) {
            $taxByFleet[$fleetCode] = ($taxByFleet[$fleetCode] ?? 0.0) + (float) $amount;
        }

        $hasOrderPphColumn = Schema::hasColumn('order', 'pph_include_on_charge');

        $estimatedSelect = [
            'o.code as orderCode',
            'o.fleetCode as fleetCode',
            'o.routeAmount',
            'o.qty',
            'o.price',
            'c.pph as customerPph',
            'c.pphBaseType as customerPphBaseType',
        ];
        if ($hasOrderPphColumn) {
            $estimatedSelect[] = 'o.pph_include_on_charge';
        }

        $estimatedOrders = $orderBaseQuery()
            ->join('customer as c', function ($join) {
                $join->on('c.code', '=', 'o.customerCode')
                    ->whereNull('c.deleted_at');
            })
            ->where('c.pph', '>', 0)
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('invoice_detail as idet')
                    ->join('invoice as inv', function ($join) {
                        $join->on('inv.code', '=', 'idet.invoiceCode')
                            ->whereNull('inv.deleted_at');
                    })
                    ->whereColumn('idet.orderCode', 'o.code')
                    ->whereNull('idet.deleted_at');
            })
            ->whereNotExists(function ($sub) {
                $sub->select(DB::raw(1))
                    ->from('order_payment as op')
                    ->whereColumn('op.orderCode', 'o.code')
                    ->whereNotNull('op.pph');
            })
            ->select($estimatedSelect)
            ->get();

        if ($estimatedOrders->isNotEmpty()) {
            $subtotalEstimatedOrderCodes = $estimatedOrders
                ->filter(function ($row) use ($hasOrderPphColumn) {
                    if ($hasOrderPphColumn && $row->pph_include_on_charge !== null) {
                        return (bool) $row->pph_include_on_charge;
                    }

                    return $row->customerPphBaseType !== 'route';
                })
                ->pluck('orderCode')
                ->filter()
                ->unique()
                ->values();

            $estimatedOnChargeByOrder = [];
            if ($subtotalEstimatedOrderCodes->isNotEmpty()) {
                $estimatedOnChargeByOrder = DB::table('order_cost')
                    ->whereIn('orderCode', $subtotalEstimatedOrderCodes)
                    ->whereRaw("LOWER(TRIM(COALESCE(type, ''))) = ?", ['on charge'])
                    ->groupBy('orderCode')
                    ->select('orderCode', DB::raw('SUM(COALESCE(nominal, 0)) as total_nominal'))
                    ->pluck('total_nominal', 'orderCode')
                    ->map(fn ($value) => (float) $value)
                    ->all();
            }

            foreach ($estimatedOrders as $row) {
                $routeAmount = (float) ($row->routeAmount ?? 0);
                $dpp = $routeAmount > 0
                    ? $routeAmount
                    : ((float) ($row->qty ?? 0) * (float) ($row->price ?? 0));

                $includeOnCharge = ($hasOrderPphColumn && $row->pph_include_on_charge !== null)
                    ? (bool) $row->pph_include_on_charge
                    : ($row->customerPphBaseType !== 'route');

                if ($includeOnCharge) {
                    $dpp += $estimatedOnChargeByOrder[$row->orderCode] ?? 0.0;
                }

                if ($dpp > 0) {
                    $taxByFleet[$row->fleetCode] = ($taxByFleet[$row->fleetCode] ?? 0.0)
                        + round($dpp * ((float) $row->customerPph / 100), 2);
                }
            }
        }

        $invoicedSelect = [
            'o.code as orderCode',
            'o.fleetCode as fleetCode',
            'o.routeAmount',
            'inv.code as invoiceCode',
            'inv.pphAmount',
            'inv.pphBaseType',
        ];
        if ($hasOrderPphColumn) {
            $invoicedSelect[] = 'o.pph_include_on_charge';
        }

        $invoicedOrders = $orderBaseQuery()
            ->join('invoice_detail as idet', function ($join) {
                $join->on('idet.orderCode', '=', 'o.code')
                    ->whereNull('idet.deleted_at');
            })
            ->join('invoice as inv', function ($join) {
                $join->on('inv.code', '=', 'idet.invoiceCode')
                    ->whereNull('inv.deleted_at');
            })
            ->where('inv.pphAmount', '>', 0)
            ->select($invoicedSelect)
            ->get();

        if ($invoicedOrders->isEmpty()) {
            return $taxByFleet;
        }

        $invoiceCodes = $invoicedOrders->pluck('invoiceCode')->unique()->values();
        $detailSelect = [
            'idet.invoiceCode',
            'idet.orderCode',
            'o.id as orderId',
            'o.routeAmount',
        ];
        if ($hasOrderPphColumn) {
            $detailSelect[] = 'o.pph_include_on_charge';
        }

        $allInvoiceDetails = DB::table('invoice_detail as idet')
            ->leftJoin('order as o', function ($join) {
                $join->on('o.code', '=', 'idet.orderCode')
                    ->whereNull('o.deleted_at');
            })
            ->whereNull('idet.deleted_at')
            ->whereIn('idet.invoiceCode', $invoiceCodes)
            ->select($detailSelect)
            ->get();

        $detailsByInvoice = $allInvoiceDetails->groupBy('invoiceCode');

        $subtotalInvoiceCodes = $invoicedOrders
            ->filter(fn ($row) => $row->pphBaseType !== 'route')
            ->pluck('invoiceCode')
            ->unique();

        $onChargeByOrder = [];
        if ($subtotalInvoiceCodes->isNotEmpty()) {
            $involvedOrderCodes = $allInvoiceDetails
                ->whereIn('invoiceCode', $subtotalInvoiceCodes)
                ->pluck('orderCode')
                ->filter()
                ->unique()
                ->values();

            if ($involvedOrderCodes->isNotEmpty()) {
                $onChargeByOrder = DB::table('order_cost')
                    ->whereIn('orderCode', $involvedOrderCodes)
                    ->whereRaw("LOWER(TRIM(COALESCE(type, ''))) = ?", ['on charge'])
                    ->groupBy('orderCode')
                    ->select('orderCode', DB::raw('SUM(COALESCE(nominal, 0)) as total_nominal'))
                    ->pluck('total_nominal', 'orderCode')
                    ->map(fn ($value) => (float) $value)
                    ->all();
            }
        }

        $invoiceTotalWeights = [];
        $seenOrders = [];

        foreach ($invoicedOrders as $row) {
            if (isset($seenOrders[$row->orderCode])) {
                continue;
            }
            $seenOrders[$row->orderCode] = true;

            $invoicePph = (float) ($row->pphAmount ?? 0);
            $details = $detailsByInvoice->get($row->invoiceCode, collect());

            if ($details->count() <= 1) {
                $taxByFleet[$row->fleetCode] = ($taxByFleet[$row->fleetCode] ?? 0.0) + $invoicePph;
                continue;
            }

            $baseType = in_array($row->pphBaseType, ['order', 'route', 'subtotal'], true)
                ? $row->pphBaseType
                : 'subtotal';
            $cacheKey = $row->invoiceCode.'|'.$baseType;

            if (! array_key_exists($cacheKey, $invoiceTotalWeights)) {
                $totalWeight = 0.0;
                foreach ($details as $detail) {
                    if ($detail->orderId === null) {
                        continue;
                    }
                    $weight = (float) ($detail->routeAmount ?? 0);
                    $detailIncludeOnCharge = ! $hasOrderPphColumn
                        || $detail->pph_include_on_charge === null
                        || (bool) $detail->pph_include_on_charge;
                    if ($baseType !== 'route' && $detailIncludeOnCharge) {
                        $weight += $onChargeByOrder[$detail->orderCode] ?? 0.0;
                    }
                    $totalWeight += $weight;
                }
                $invoiceTotalWeights[$cacheKey] = $totalWeight;
            }

            $totalWeight = $invoiceTotalWeights[$cacheKey];
            $orderWeight = (float) ($row->routeAmount ?? 0);
            $rowIncludeOnCharge = ! $hasOrderPphColumn
                || $row->pph_include_on_charge === null
                || (bool) $row->pph_include_on_charge;
            if ($baseType !== 'route' && $rowIncludeOnCharge) {
                $orderWeight += $onChargeByOrder[$row->orderCode] ?? 0.0;
            }

            if ($totalWeight > 0) {
                $taxByFleet[$row->fleetCode] = ($taxByFleet[$row->fleetCode] ?? 0.0)
                    + round($invoicePph * ($orderWeight / $totalWeight), 2);
            }
        }

        return $taxByFleet;
    }

    protected function normalizeDate(?string $date): ?string
    {
        if (! $date) {
            return null;
        }

        return Carbon::parse($date)->toDateString();
    }

    public function datatableOrder($fleetCode)
    {
        return $this->order->where('fleetCode', $fleetCode)->with([
            'driver',
            // 'fleetDriver.employee',
            'customer',
            'route.destinationLocation',
            'material',
            'route.routeDetail.costComponent',
            'cost',
            'fleet',
            'fleet.type',
        ])->latest();
    }

    public function datatableMaintenance($fleetCode)
    {
        return $this->maintenance->with([
            'fleet',
            'details',
            'details.item',
        ])->where('status', 0)->where('fleetCode', $fleetCode)->latest();
    }

    /**
     * Build per-fleet rows and grand totals for Excel and PDF exports.
     */
    public function buildFleetExportData(?string $plateNumber = null, ?string $fleetCompanyCode = null, ?string $startDate = null, ?string $endDate = null): array
    {
        $fleets = Fleet::with($this->fleetReportRelations($startDate, $endDate))
            ->when(! empty($plateNumber), function ($query) use ($plateNumber) {
                $query->where('plateNumber', $plateNumber);
            })
            ->when(! empty($fleetCompanyCode), function ($query) use ($fleetCompanyCode) {
                $query->where('fleetCompanyCode', $fleetCompanyCode);
            })
            ->orderBy('plateNumber')
            ->get();

        $tonaseBonuses = TonaseBonus::all();

        $grandTotals = [
            'basicSales' => 0.0,
            'operationalCost' => 0.0,
            'salaryCost' => 0.0,
            'commissionCost' => 0.0,
            'orderCost' => 0.0,
            'maintenance' => 0.0,
            'tax' => 0.0,
            'netProfit' => 0.0,
        ];

        $rows = $fleets->map(function (Fleet $fleet) use ($tonaseBonuses, &$grandTotals) {
            $summary = $this->calculateFleetSummary($fleet, $tonaseBonuses);

            $grandTotals['basicSales'] += $summary['basicSales'];
            $grandTotals['operationalCost'] += $summary['operationalCost'];
            $grandTotals['salaryCost'] += $summary['salaryCost'];
            $grandTotals['commissionCost'] += $summary['commissionCost'];
            $grandTotals['orderCost'] += $summary['orderCost'];
            $grandTotals['maintenance'] += $summary['maintenance'];
            $grandTotals['tax'] += $summary['tax'];
            $grandTotals['netProfit'] += $summary['netProfit'];

            return [
                'fleet' => $fleet,
                'summary' => $summary,
            ];
        });

        return [
            'fleets' => $fleets,
            'rows' => $rows,
            'grandTotals' => $grandTotals,
        ];
    }
}
