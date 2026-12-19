<?php

use App\Helpers\GenerateCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $now = Carbon::now();

        // "Laporan Supplier" menjadi "Laporan Pembelian Supplier" dan
        // pindah dari grup Supplier ke grup Laporan.
        DB::table('menu')
            ->where('code', 'SUPPLIER_PURCHASE')
            ->update([
                'nama' => 'Laporan Pembelian Supplier',
                'parentCode' => 'REPORT',
                'sort' => 17,
                'updated_at' => $now,
            ]);

        // Role yang punya menu ini harus juga punya grup Laporan agar
        // menunya tetap terlihat setelah pindah grup.
        $roleCodes = DB::table('role_menu')
            ->where('menuCode', 'SUPPLIER_PURCHASE')
            ->whereNull('deleted_at')
            ->pluck('roleCode')
            ->push('SPRADMIN')
            ->unique();

        foreach ($roleCodes as $roleCode) {
            $existing = DB::table('role_menu')
                ->where('roleCode', $roleCode)
                ->where('menuCode', 'REPORT')
                ->first();

            if ($existing) {
                if ($existing->deleted_at !== null) {
                    DB::table('role_menu')
                        ->where('id', $existing->id)
                        ->update(['deleted_at' => null, 'updated_at' => $now]);
                }
                continue;
            }

            DB::table('role_menu')->insert([
                'id' => (string) Str::uuid(),
                'code' => GenerateCode::generateUniqueCode('TRL', 'role_menu'),
                'roleCode' => $roleCode,
                'menuCode' => 'REPORT',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('menu')
            ->where('code', 'SUPPLIER_PURCHASE')
            ->update([
                'nama' => 'Laporan Supplier',
                'parentCode' => 'SUPPLIER_GROUP',
                'sort' => 6,
                'updated_at' => Carbon::now(),
            ]);
    }
};
