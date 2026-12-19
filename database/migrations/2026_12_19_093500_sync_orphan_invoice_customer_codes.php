<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sinkronkan kode pelanggan lama pada invoice ke kode master yang baru.
     *
     * Beberapa invoice masih memakai kode pelanggan lama yang sudah tidak ada
     * di master (mis. FKS, beenfood01) sehingga muncul sebagai baris terpisah
     * di Laporan Umur Piutang. Kode tujuan diambil dari customerCode order
     * pada invoice tersebut; sinkronisasi hanya berjalan bila seluruh order
     * sepakat pada satu kode yang ada di master pelanggan.
     */
    public function up(): void
    {
        $masterCodes = DB::table('customer')->pluck('code')->all();
        $masterSet = array_flip($masterCodes);

        $orphanCodes = DB::table('invoice')
            ->whereNull('deleted_at')
            ->whereNotIn('customerCode', $masterCodes)
            ->distinct()
            ->pluck('customerCode');

        foreach ($orphanCodes as $oldCode) {
            $orderCodes = DB::table('invoice_detail as d')
                ->join('invoice as i', 'i.code', '=', 'd.invoiceCode')
                ->join('order as o', 'o.code', '=', 'd.orderCode')
                ->where('i.customerCode', $oldCode)
                ->whereNull('i.deleted_at')
                ->whereNull('d.deleted_at')
                ->distinct()
                ->pluck('o.customerCode');

            if ($orderCodes->count() !== 1) {
                continue;
            }

            $newCode = $orderCodes->first();
            if (! isset($masterSet[$newCode])) {
                continue;
            }

            foreach (['invoice', 'invoice_payment_transaction', 'commission_report', 'route', 'customer_detail', 'customer_pic'] as $table) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'customerCode')) {
                    continue;
                }

                DB::table($table)
                    ->where('customerCode', $oldCode)
                    ->update(['customerCode' => $newCode]);
            }
        }
    }

    public function down(): void
    {
        // Kode lama adalah sisa sebelum master diganti; tidak dikembalikan.
    }
};
