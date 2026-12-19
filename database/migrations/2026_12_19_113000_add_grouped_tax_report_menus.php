<?php

use App\Helpers\GenerateCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const MENUS = [
        [
            'code' => 'REPORT_FACTORY_TAX',
            'name' => 'Factory Tax Report',
            'nama' => 'Laporan Pajak Pabrik',
            'url' => 'report/factory-tax-report',
            'source_menu' => 'FACTORY_TAX_REPORT',
            'sort' => 15,
        ],
        [
            'code' => 'REPORT_VENDOR_TAX',
            'name' => 'Vendor Tax Report',
            'nama' => 'Laporan Pajak Vendor',
            'url' => 'report/vendor-tax-report',
            'source_menu' => 'VENDOR_TAX_REPORT',
            'sort' => 16,
        ],
    ];

    public function up(): void
    {
        $now = Carbon::now();

        foreach (self::MENUS as $menu) {
            if (! DB::table('menu')->where('code', $menu['code'])->exists()) {
                DB::table('menu')->insert([
                    'id' => (string) Str::uuid(),
                    'code' => $menu['code'],
                    'name' => $menu['name'],
                    'nama' => $menu['nama'],
                    'parentCode' => 'REPORT',
                    'url' => $menu['url'],
                    'icon' => null,
                    'sort' => $menu['sort'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $roleCodes = DB::table('role_menu')
                ->where('menuCode', $menu['source_menu'])
                ->whereNull('deleted_at')
                ->pluck('roleCode')
                ->push('SPRADMIN')
                ->unique()
                ->values();

            foreach ($roleCodes as $roleCode) {
                $this->ensureRoleMenu($roleCode, $menu['code'], $now);
                $this->ensureRoleMenu($roleCode, 'REPORT', $now);
            }
        }
    }

    public function down(): void
    {
        $codes = array_column(self::MENUS, 'code');

        DB::table('role_menu')->whereIn('menuCode', $codes)->delete();
        DB::table('menu')->whereIn('code', $codes)->delete();
    }

    private function ensureRoleMenu(string $roleCode, string $menuCode, Carbon $now): void
    {
        $existing = DB::table('role_menu')
            ->where('roleCode', $roleCode)
            ->where('menuCode', $menuCode)
            ->first();

        if ($existing) {
            if ($existing->deleted_at !== null) {
                DB::table('role_menu')
                    ->where('id', $existing->id)
                    ->update(['deleted_at' => null, 'updated_at' => $now]);
            }

            return;
        }

        DB::table('role_menu')->insert([
            'id' => (string) Str::uuid(),
            'code' => GenerateCode::generateUniqueCode('TRL', 'role_menu'),
            'roleCode' => $roleCode,
            'menuCode' => $menuCode,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }
};
