<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Menu "Laporan Pajak Vendor" diganti nama menjadi "Potongan Pajak Vendor",
     * dan menu input "Potongan Pajak Vendor" (report/vendor-tax-deduction) dihapus
     * karena input bukti potong vendor sudah tersedia di laporan tersebut.
     * Route/controller vendor-tax-deduction tidak dihapus, hanya menunya.
     */
    public function up(): void
    {
        DB::table('menu')
            ->where('code', 'VENDOR_TAX_REPORT')
            ->update(['nama' => 'Potongan Pajak Vendor', 'sort' => 2, 'updated_at' => now()]);

        DB::table('role_menu')->where('menuCode', 'VENDOR_TAX_DEDUCTION')->delete();
        DB::table('menu')->where('code', 'VENDOR_TAX_DEDUCTION')->delete();
    }

    public function down(): void
    {
        DB::table('menu')
            ->where('code', 'VENDOR_TAX_REPORT')
            ->update(['nama' => 'Laporan Pajak Vendor', 'sort' => 4, 'updated_at' => now()]);
    }
};
