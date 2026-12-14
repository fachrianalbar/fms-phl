<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Menu "Laporan Pajak Pabrik" diganti nama menjadi "Potongan Pajak",
     * dan menu input "Potongan Pajak" (report/tax-deduction) dihapus karena
     * input bukti potong sudah tersedia di laporan tersebut (tombol Input Pajak).
     * Route/controller tax-deduction tidak dihapus, hanya menunya.
     */
    public function up(): void
    {
        DB::table('menu')
            ->where('code', 'FACTORY_TAX_REPORT')
            ->update(['nama' => 'Potongan Pajak', 'sort' => 1, 'updated_at' => now()]);

        DB::table('role_menu')->where('menuCode', 'TAX_DEDUCTION')->delete();
        DB::table('menu')->where('code', 'TAX_DEDUCTION')->delete();
    }

    public function down(): void
    {
        // Menu yang dihapus tidak dibuat ulang otomatis; jalankan MenuSeeder bila perlu.
        DB::table('menu')
            ->where('code', 'FACTORY_TAX_REPORT')
            ->update(['nama' => 'Laporan Pajak Pabrik', 'sort' => 3, 'updated_at' => now()]);
    }
};
