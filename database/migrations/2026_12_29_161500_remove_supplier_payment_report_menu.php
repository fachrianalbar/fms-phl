<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Hapus menu Laporan Pembayaran Supplier (permintaan staff 29-12-2026).
 * Halaman, route, dan export-nya sudah dihapus dari kode; migrasi ini
 * membersihkan baris menu + akses role-nya. Pengelompokan per perusahaan
 * yang dipakai Nota Pembayaran Supplier tidak terpengaruh.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('role_menu')->where('menuCode', 'SUPPLIER_PAYMENT_REPORT')->delete();
        DB::table('menu')->where('code', 'SUPPLIER_PAYMENT_REPORT')->delete();
    }

    public function down(): void
    {
        if (! DB::table('menu')->where('code', 'SUPPLIER_PAYMENT_REPORT')->exists()) {
            $now = Carbon::now();

            DB::table('menu')->insert([
                'id' => (string) Str::uuid(),
                'code' => 'SUPPLIER_PAYMENT_REPORT',
                'name' => 'Supplier Payment Report',
                'nama' => 'Laporan Pembayaran Supplier',
                'parentCode' => 'REPORT',
                'url' => 'report/supplier-payment',
                'icon' => null,
                'sort' => 14,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
};
