<?php

use App\Helpers\GenerateCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Menu Laporan Pembayaran Supplier (rekap tagihan supplier per perusahaan
 * armada seperti Excel manual staf). Hak akses mengikuti menu
 * Maintenance Per Supplier.
 */
return new class extends Migration
{
    private const MENU_CODE = 'SUPPLIER_PAYMENT_REPORT';

    public function up(): void
    {
        $now = Carbon::now();

        if (! DB::table('menu')->where('code', self::MENU_CODE)->exists()) {
            $sort = (int) DB::table('menu')->where('parentCode', 'REPORT')->max('sort') + 1;

            DB::table('menu')->insert([
                'id' => (string) Str::uuid(),
                'code' => self::MENU_CODE,
                'name' => 'Supplier Payment Report',
                'nama' => 'Laporan Pembayaran Supplier',
                'parentCode' => 'REPORT',
                'url' => 'report/supplier-payment',
                'icon' => null,
                'sort' => $sort,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleCodes = DB::table('role_menu')
            ->where('menuCode', 'MAINTENANCE_SUPPLIER')
            ->pluck('roleCode')
            ->push('SPRADMIN')
            ->unique()
            ->values();

        foreach ($roleCodes as $roleCode) {
            if (DB::table('role_menu')->where('roleCode', $roleCode)->where('menuCode', self::MENU_CODE)->exists()) {
                continue;
            }

            DB::table('role_menu')->insert([
                'id' => (string) Str::uuid(),
                'code' => GenerateCode::generateCode('TRL', true),
                'roleCode' => $roleCode,
                'menuCode' => self::MENU_CODE,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_menu')->where('menuCode', self::MENU_CODE)->delete();
        DB::table('menu')->where('code', self::MENU_CODE)->delete();
    }
};
