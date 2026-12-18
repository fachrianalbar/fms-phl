<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Invoice lama tersimpan dengan jatuh tempo invoiceDate + 2 hari karena
     * InvoiceService::store mengabaikan durasi master pelanggan. Hitung ulang
     * jatuh tempo invoice yang belum lunas mengikuti dueDateDuration master.
     */
    public function up(): void
    {
        $customers = DB::table('customer')
            ->whereNotNull('dueDateDuration')
            ->whereNull('deleted_at')
            ->pluck('dueDateDuration', 'code');

        if ($customers->isEmpty()) {
            return;
        }

        DB::table('invoice')
            ->whereNull('deleted_at')
            ->where('status', '!=', 3) // STATUS_FULL (lunas) tidak diubah
            ->whereIn('customerCode', $customers->keys()->all())
            ->orderBy('id')
            ->chunkById(200, function ($invoices) use ($customers) {
                foreach ($invoices as $invoice) {
                    if (! $invoice->invoiceDate) {
                        continue;
                    }

                    $duration = (int) $customers[$invoice->customerCode];
                    $due = Carbon::parse($invoice->invoiceDate)->addDays($duration)->toDateString();

                    if ($invoice->overdueDate !== $due) {
                        DB::table('invoice')
                            ->where('id', $invoice->id)
                            ->update(['overdueDate' => $due]);
                    }
                }
            }, 'id');
    }

    public function down(): void
    {
        // Nilai jatuh tempo lama (+2 hari) adalah hasil bug; tidak dikembalikan.
    }
};
