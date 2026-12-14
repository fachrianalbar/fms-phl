<?php

use App\Helpers\GenerateCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Bersihkan 10 PO yang masih muncul di pilihan PO perawatan padahal
     * sudah terpakai maintenance pasangannya (laporan staff 12 Des 2026).
     *
     * Penyebab: purchase_detail.qtyUsed masih NULL (data lama) sehingga
     * sisa kuantitas terbaca penuh. Di sini qtyUsed disamakan dengan qty
     * untuk baris terkait, dan alokasi maintenance_fifo dibuat bila
     * maintenance pasangannya memang memakai item yang sama.
     *
     * Empat baris itemnya tidak sama dengan yang tercatat di maintenance
     * (ITM-620 vs ITM-393, JASA-24 vs JASA-19, ITM-0035 di PO-26081400013,
     * ITM-607 vs ITM-139); sesuai permintaan staff PO tetap dibersihkan,
     * tanpa alokasi FIFO untuk baris tersebut.
     *
     * @var array<string, array{maintenance: string, items: array<int, string>}>
     */
    private array $pairs = [
        'PO-26050200013' => ['maintenance' => 'MNT-26050200013', 'items' => ['ITM-620']],
        'PO-26050400011' => ['maintenance' => 'MNT-26050400011', 'items' => ['ITM-205']],
        'PO-26051200012' => ['maintenance' => 'MNT-26051300001', 'items' => ['ITM-205']],
        'PO-26060800008' => ['maintenance' => 'MNT-26060800006', 'items' => ['JASA-24']],
        'PO-26081200010' => ['maintenance' => 'MNT-26081200004', 'items' => ['ITM-0001']],
        'PO-26081200013' => ['maintenance' => 'MNT-26081200002', 'items' => ['ITM-0001', 'ITM-0035']],
        'PO-26081300004' => ['maintenance' => 'MNT-26081300003', 'items' => ['ITM-0001', 'ITM-0035']],
        'PO-26081400013' => ['maintenance' => 'MNT-26081400022', 'items' => ['ITM-0001', 'ITM-0035']],
        'PO-26081500003' => ['maintenance' => 'MNT-26081500007', 'items' => ['ITM-0001', 'ITM-0002']],
        'PO-26081500011' => ['maintenance' => 'MNT-26081500012', 'items' => ['ITM-607']],
    ];

    public function up(): void
    {
        foreach ($this->pairs as $purchaseCode => $pair) {
            foreach ($pair['items'] as $itemCode) {
                $detail = DB::table('purchase_detail')
                    ->where('purchaseCode', $purchaseCode)
                    ->where('itemCode', $itemCode)
                    ->whereNull('deleted_at')
                    ->first();

                if (! $detail) {
                    continue;
                }

                $qty = (float) $detail->qty;

                DB::table('purchase_detail')
                    ->where('id', $detail->id)
                    ->update(['qtyUsed' => $qty, 'updated_at' => now()]);

                $maintenanceDetail = DB::table('maintenance_detail')
                    ->where('maintenanceCode', $pair['maintenance'])
                    ->where('itemCode', $itemCode)
                    ->whereNull('deleted_at')
                    ->first();

                if (! $maintenanceDetail) {
                    continue;
                }

                $fifoExists = DB::table('maintenance_fifo')
                    ->where('maintenanceDetailCode', $maintenanceDetail->code)
                    ->where('purchaseDetailCode', $detail->code)
                    ->exists();

                if ($fifoExists) {
                    continue;
                }

                DB::table('maintenance_fifo')->insert([
                    'id' => (string) \Illuminate\Support\Str::uuid(),
                    'code' => GenerateCode::generateUniqueCode('FF', 'maintenance_fifo'),
                    'maintenanceDetailCode' => $maintenanceDetail->code,
                    'purchaseDetailCode' => $detail->code,
                    'qty' => min($qty, (float) $maintenanceDetail->qty),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Pembersihan data satu arah; tidak dikembalikan otomatis.
    }
};
