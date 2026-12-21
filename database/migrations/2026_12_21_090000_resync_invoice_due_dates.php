<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Sinkronisasi ulang jatuh tempo invoice belum lunas ke Durasi Jatuh Tempo
 * master pelanggan.
 *
 * Invoice hasil sinkronisasi kode lama (FKS→FRI, beenfood01→BDS pada
 * 2026_12_19_093500) terlewat perhitungan ulang karena migrasi sinkronisasi
 * kode berjalan sesudah migrasi perhitungan jatuh tempo
 * (2026_12_18_163000): 5 invoice belum lunas masih memakai cadangan 2 hari
 * padahal master FRI/BDS 60 hari. Migrasi ini menghitung ulang seluruh
 * invoice belum lunas milik pelanggan berdurasi master — idempotent,
 * invoice lunas tidak disentuh (aturan yang sama dengan
 * InvoiceService::synchronizeCustomerDueDates).
 */
return new class extends Migration
{
    public function up(): void
    {
        $customers = DB::table('customer')
            ->whereNotNull('dueDateDuration')
            ->whereNull('deleted_at')
            ->get(['code', 'dueDateDuration']);

        foreach ($customers as $customer) {
            $duration = (int) $customer->dueDateDuration;

            $invoices = DB::table('invoice')
                ->where('customerCode', $customer->code)
                ->where('status', '!=', 3)
                ->whereNull('deleted_at')
                ->get(['id', 'invoiceDate', 'overdueDate']);

            foreach ($invoices as $invoice) {
                if (! $invoice->invoiceDate) {
                    continue;
                }

                $due = Carbon::parse($invoice->invoiceDate)->addDays($duration)->toDateString();
                if ($invoice->overdueDate !== $due) {
                    DB::table('invoice')
                        ->where('id', $invoice->id)
                        ->update(['overdueDate' => $due]);
                }
            }
        }
    }

    public function down(): void
    {
        // Perbaikan data satu arah; tidak ada rollback nilai lama.
    }
};
