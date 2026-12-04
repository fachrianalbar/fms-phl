<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Backfill snapshot PPh dari setting master customer.
 *
 * Latar: modal generate nota pembayaran langsung sebelumnya selalu mulai dari
 * tarif PPh 0 (tidak mengambil setting customer), sehingga banyak nota
 * tersimpan dengan PPh 0 padahal customer-nya disetting potong PPh.
 * Hal yang sama terjadi pada sebagian invoice (usePph/pphRate tidak terisi).
 *
 * Migration ini mengisi ulang snapshot PPh untuk nota & invoice yang PPh-nya
 * masih 0 tetapi customer-nya memiliki tarif PPh > 0, lalu menghitung ulang
 * totalnya. Idempotent: baris yang sudah terisi PPh tidak disentuh lagi.
 * down() sengaja no-op (perbaikan data historis tidak dibatalkan).
 */
return new class extends Migration
{
    public function up(): void
    {
        // 1) Nota pembayaran langsung (order_payment): snapshot per order.
        $notas = DB::table('order_payment as op')
            ->join('order as o', 'o.code', '=', 'op.orderCode')
            ->join('customer as c', 'c.code', '=', 'o.customerCode')
            ->where(function ($q) {
                $q->whereNull('op.pph')->orWhere('op.pph', 0);
            })
            ->where('c.pph', '>', 0)
            ->select('op.id', 'op.cost', 'op.additional_cost', 'op.ppn', 'op.claim', 'c.pph as rate')
            ->get();

        foreach ($notas as $nota) {
            $subtotal = (float) ($nota->cost ?? 0) + (float) ($nota->additional_cost ?? 0);
            if ($subtotal <= 0) {
                continue;
            }

            $pph = round($subtotal * ((float) $nota->rate / 100), 2);
            $total = $subtotal + (float) ($nota->ppn ?? 0) - $pph - (float) ($nota->claim ?? 0);

            DB::table('order_payment')->where('id', $nota->id)->update([
                'pph' => $pph,
                'pph_percent' => (float) $nota->rate,
                'total' => round($total, 2),
            ]);
        }

        // 2) Invoice: snapshot per invoice, rumus sama dengan
        //    InvoiceService::calculateInvoiceAmount().
        $invoices = DB::table('invoice as i')
            ->join('customer as c', 'c.code', '=', 'i.customerCode')
            ->where(function ($q) {
                $q->whereNull('i.pphAmount')->orWhere('i.pphAmount', 0);
            })
            ->where('c.pph', '>', 0)
            ->whereNull('i.deleted_at')
            ->select('i.id', 'i.code', 'c.pph as rate', 'c.pphBaseType as cust_base')
            ->get();

        foreach ($invoices as $invoice) {
            $routeTotal = 0.0;
            $onChargeTotal = 0.0;

            $details = DB::table('invoice_detail')->where('invoiceCode', $invoice->code)->get();
            foreach ($details as $detail) {
                $order = DB::table('order')->where('code', $detail->orderCode)->first();
                if (! $order) {
                    continue;
                }
                $routeTotal += (float) ($order->routeAmount ?? 0);
                $onChargeTotal += (float) DB::table('order_cost')
                    ->where('orderCode', $detail->orderCode)
                    ->whereRaw('LOWER(type) = ?', ['on charge'])
                    ->sum('nominal');
            }

            $subtotal = $routeTotal + $onChargeTotal;
            if ($subtotal <= 0) {
                continue;
            }

            $baseType = $invoice->cust_base === 'route' ? 'route' : 'subtotal';
            $base = $baseType === 'route' ? $routeTotal : $subtotal;
            $pph = (int) round($base * ((float) $invoice->rate / 100));

            DB::table('invoice')->where('id', $invoice->id)->update([
                'usePph' => 1,
                'pphRate' => (float) $invoice->rate,
                'pphBaseType' => $baseType,
                'pphBaseAmount' => (int) round($base),
                'pphAmount' => $pph,
                'routeAmount' => (int) round($routeTotal),
                'onChargeAmount' => (int) round($onChargeTotal),
                'invoiceAmount' => (int) round($subtotal),
            ]);
        }
    }

    public function down(): void
    {
        // Perbaikan data historis: tidak dibatalkan.
    }
};
