<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Backfill PPh invoice yang terlewat migration 2026_12_04_170000.
 *
 * Latar: 15 invoice lama (Jun-Agu 2026) memiliki customerCode lama
 * (AMS, FKS001, 001Stfood) yang tidak lagi cocok dengan master customer
 * (AM, FKS, SF) akibat perubahan kode customer, sehingga join ke customer
 * pada backfill sebelumnya tidak menemukan tarif PPh-nya dan PPh invoice
 * tetap 0 padahal customer-nya disetting potong PPh 2%. Akibatnya kolom
 * PPh di Laporan Keseluruhan tampil 0 untuk 40 order pada invoice tsb.
 *
 * Migration ini mengambil tarif dari customer milik order pada
 * invoice_detail (kode order selalu mutakhir), lalu mengisi snapshot PPh
 * dengan rumus yang sama seperti InvoiceService::calculateInvoiceAmount()
 * dan backfill sebelumnya. customerCode invoice TIDAK diubah.
 * Idempotent: invoice yang PPh-nya sudah terisi tidak disentuh.
 * down() sengaja no-op (perbaikan data historis tidak dibatalkan).
 */
return new class extends Migration
{
    public function up(): void
    {
        $invoices = DB::table('invoice as i')
            ->where(function ($q) {
                $q->whereNull('i.pphAmount')->orWhere('i.pphAmount', 0);
            })
            ->whereNull('i.deleted_at')
            ->select('i.id', 'i.code')
            ->get();

        foreach ($invoices as $invoice) {
            $routeTotal = 0.0;
            $onChargeTotal = 0.0;
            $rate = null;
            $baseType = 'subtotal';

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

                if ($rate === null) {
                    $customer = DB::table('customer')->where('code', $order->customerCode)->first();
                    if ($customer) {
                        $rate = (float) ($customer->pph ?? 0);
                        $baseType = $customer->pphBaseType === 'route' ? 'route' : 'subtotal';
                    }
                }
            }

            if (! $rate || $rate <= 0) {
                continue;
            }

            $subtotal = $routeTotal + $onChargeTotal;
            if ($subtotal <= 0) {
                continue;
            }

            $base = $baseType === 'route' ? $routeTotal : $subtotal;
            $pph = (int) round($base * ($rate / 100));

            DB::table('invoice')->where('id', $invoice->id)->update([
                'usePph' => 1,
                'pphRate' => $rate,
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
