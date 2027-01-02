<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Staff confirmed 2027-01-02: the Minyak Rem (ITM-0035) 1 pcs on each of
     * these three August 2026 CITRA MOTOR POs is physically exhausted, but
     * qtyUsed stayed NULL (legacy data), so the POs kept showing in the
     * Perawatan PO dropdown. Mark them used; idempotent.
     */
    public function up(): void
    {
        DB::table('purchase_detail')
            ->whereIn('purchaseCode', ['PO-26081200004', 'PO-26081400010', 'PO-26081500001'])
            ->where('itemCode', 'ITM-0035')
            ->whereNull('deleted_at')
            ->where(function ($q) {
                $q->whereNull('qtyUsed')
                    ->orWhereRaw('qtyUsed < COALESCE(receivedQty, qty, 0)');
            })
            ->update(['qtyUsed' => DB::raw('COALESCE(receivedQty, qty, 0)')]);
    }

    public function down(): void
    {
        // Data repair; no safe reversal (original qtyUsed was NULL).
    }
};
