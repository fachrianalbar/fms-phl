<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Perbaikan data: alokasi FIFO untuk pemakaian perawatan lama.
     *
     * Sebelum Oktober 2026, pemakaian item pada perawatan dicatat di
     * maintenance_detail tanpa alokasi ke PO (tidak ada baris
     * maintenance_fifo dan purchase_detail.qtyUsed tidak bertambah).
     * Akibatnya PO lama terlihat belum terpakai dan terus muncul di
     * dropdown PO pada form perawatan.
     *
     * Migration ini mengalokasikan pemakaian lama tersebut ke PO tertua
     * per item (FIFO, sama seperti pola alokasi yang dipakai sekarang),
     * membuat baris maintenance_fifo, dan mengisi qtyUsed.
     *
     * Idempotent: detail yang sudah punya baris FIFO dilewati, sehingga
     * menjalankan migration ini lagi tidak mengubah apa pun.
     */
    public function up(): void
    {
        if (! Schema::hasTable('maintenance') || ! Schema::hasTable('maintenance_detail')
            || ! Schema::hasTable('maintenance_fifo') || ! Schema::hasTable('purchase')
            || ! Schema::hasTable('purchase_detail')) {
            return;
        }

        DB::transaction(function () {
            // Pemakaian perawatan yang belum punya alokasi FIFO sama sekali,
            // diurutkan kronologis agar alokasi FIFO konsisten.
            $legacyDetails = DB::table('maintenance_detail as md')
                ->join('maintenance as m', 'm.code', '=', 'md.maintenanceCode')
                ->whereNull('md.deleted_at')
                ->whereNull('m.deleted_at')
                ->whereNotExists(function ($query) {
                    $query->select(DB::raw(1))
                        ->from('maintenance_fifo as mf')
                        ->whereColumn('mf.maintenanceDetailCode', 'md.code');
                })
                ->select('md.code', 'md.itemCode', 'md.qty')
                ->orderBy('m.date')
                ->orderBy('md.created_at')
                ->orderBy('md.code')
                ->get();

            if ($legacyDetails->isEmpty()) {
                return;
            }

            // Semua detail PO non-direct per item, PO tertua dulu.
            $purchaseDetails = DB::table('purchase_detail as pd')
                ->join('purchase as p', 'p.code', '=', 'pd.purchaseCode')
                ->whereNull('pd.deleted_at')
                ->whereNull('p.deleted_at')
                ->where(function ($query) {
                    $query->whereNull('p.is_direct')->orWhere('p.is_direct', 0);
                })
                ->select('pd.code', 'pd.itemCode', 'pd.qty', 'pd.receivedQty', 'pd.qtyUsed')
                ->orderBy('p.date')
                ->orderBy('pd.code')
                ->get();

            $remainingByPd = [];
            $pdCodesByItem = [];
            foreach ($purchaseDetails as $pd) {
                $nominal = (float) ($pd->receivedQty ?: $pd->qty);
                $remainingByPd[$pd->code] = max(0.0, $nominal - (float) ($pd->qtyUsed ?? 0));
                $pdCodesByItem[$pd->itemCode][] = $pd->code;
            }

            $now = now();
            $fifoRows = [];
            $usedDeltaByPd = [];
            // GenerateCode berbasis timestamp bisa menghasilkan kode yang
            // sama bila dipanggil beruntun dalam milidetik yang sama,
            // jadi kode FIFO di sini memakai nomor urut agar unik.
            $codeSeq = 0;

            foreach ($legacyDetails as $detail) {
                $need = round((float) $detail->qty, 1);

                foreach ($pdCodesByItem[$detail->itemCode] ?? [] as $pdCode) {
                    if ($need <= 0) {
                        break;
                    }

                    $available = round($remainingByPd[$pdCode] ?? 0, 1);
                    if ($available <= 0) {
                        continue;
                    }

                    $alloc = round(min($available, $need), 1);
                    if ($alloc <= 0) {
                        continue;
                    }

                    $fifoRows[] = [
                        'id' => (string) Str::uuid(),
                        'code' => 'MF'.$now->format('ymdHis').str_pad((string) (++$codeSeq), 6, '0', STR_PAD_LEFT),
                        'maintenanceDetailCode' => $detail->code,
                        'purchaseDetailCode' => $pdCode,
                        'qty' => $alloc,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];

                    $remainingByPd[$pdCode] = round($available - $alloc, 1);
                    $usedDeltaByPd[$pdCode] = round(($usedDeltaByPd[$pdCode] ?? 0) + $alloc, 1);
                    $need = round($need - $alloc, 1);
                }
            }

            foreach (array_chunk($fifoRows, 500) as $chunk) {
                DB::table('maintenance_fifo')->insert($chunk);
            }

            foreach ($usedDeltaByPd as $pdCode => $delta) {
                DB::table('purchase_detail')
                    ->where('code', $pdCode)
                    ->update(['qtyUsed' => DB::raw('COALESCE(qtyUsed, 0) + '.number_format($delta, 1, '.', ''))]);
            }
        });
    }

    /**
     * Perbaikan data satu arah: alokasi yang dibuat tidak dapat dibedakan
     * dari alokasi asli setelah migration berjalan, sehingga down()
     * sengaja tidak melakukan apa-apa. Gunakan backup database bila
     * perlu mengembalikan keadaan sebelum migration ini.
     */
    public function down(): void
    {
        //
    }
};
