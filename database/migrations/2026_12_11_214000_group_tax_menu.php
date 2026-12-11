<?php

use App\Helpers\GenerateCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Pisahkan seluruh transaksi & laporan pajak ke main menu Pajak (TAX).
     *
     * TAX (Pajak)
     * ├── Potongan Pajak           report/tax-deduction
     * ├── Potongan Pajak Vendor    report/vendor-tax-deduction
     * ├── Laporan Pajak Pabrik     report/factory-tax
     * └── Laporan Pajak Vendor     report/vendor-tax
     *
     * URL tidak diubah agar route/controller/bookmark tetap kompatibel.
     *
     * @var array<string, array{name:string,nama:string,url:string,sort:int,oldSort:int}>
     */
    private array $taxChildren = [
        'TAX_DEDUCTION' => [
            'name' => 'Tax Deduction',
            'nama' => 'Potongan Pajak',
            'url' => 'report/tax-deduction',
            'sort' => 1,
            'oldSort' => 16,
        ],
        'VENDOR_TAX_DEDUCTION' => [
            'name' => 'Vendor Tax Deduction',
            'nama' => 'Potongan Pajak Vendor',
            'url' => 'report/vendor-tax-deduction',
            'sort' => 2,
            'oldSort' => 17,
        ],
        'FACTORY_TAX_REPORT' => [
            'name' => 'Factory Tax Report',
            'nama' => 'Laporan Pajak Pabrik',
            'url' => 'report/factory-tax',
            'sort' => 3,
            'oldSort' => 11,
        ],
        'VENDOR_TAX_REPORT' => [
            'name' => 'Vendor Tax Report',
            'nama' => 'Laporan Pajak Vendor',
            'url' => 'report/vendor-tax',
            'sort' => 4,
            'oldSort' => 12,
        ],
    ];

    /**
     * Urutan sisa child menu di REPORT setelah menu pajak dipindah.
     *
     * @var array<string, array{new:int,old:int}>
     */
    private array $reportShift = [
        'FREIGHT_RATE_REPORT' => ['new' => 11, 'old' => 13],
        'ITEM_PRICE_REPORT' => ['new' => 12, 'old' => 14],
        'DRIVER_LIST_REPORT' => ['new' => 13, 'old' => 15],
        'SUPPLIER_PAYMENT_REPORT' => ['new' => 14, 'old' => 18],
    ];

    public function up(): void
    {
        $now = Carbon::now();

        $parentPayload = [
            'name' => 'Tax',
            'nama' => 'Pajak',
            'parentCode' => '0',
            'url' => '#',
            'icon' => 'percent',
            'sort' => 9,
            'deleted_at' => null,
            'updated_at' => $now,
        ];

        if (DB::table('menu')->where('code', 'TAX')->exists()) {
            DB::table('menu')->where('code', 'TAX')->update($parentPayload);
        } else {
            DB::table('menu')->insert(array_merge($parentPayload, [
                'id' => (string) Str::uuid(),
                'code' => 'TAX',
                'created_at' => $now,
            ]));
        }

        // Geser sort parent Laporan & Sistem agar Pajak berada setelah Kas & Bank (sort 8).
        DB::table('menu')
            ->where('code', 'REPORT')
            ->where('parentCode', '0')
            ->update(['sort' => 10, 'updated_at' => $now]);

        DB::table('menu')
            ->where('code', 'ADMINISTRATOR')
            ->where('parentCode', '0')
            ->update(['sort' => 11, 'updated_at' => $now]);

        foreach ($this->taxChildren as $code => $child) {
            if (DB::table('menu')->where('code', $code)->exists()) {
                DB::table('menu')->where('code', $code)->update([
                    'parentCode' => 'TAX',
                    'sort' => $child['sort'],
                    'deleted_at' => null,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('menu')->insert([
                    'id' => (string) Str::uuid(),
                    'code' => $code,
                    'name' => $child['name'],
                    'nama' => $child['nama'],
                    'parentCode' => 'TAX',
                    'url' => $child['url'],
                    'icon' => null,
                    'sort' => $child['sort'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }

        foreach ($this->reportShift as $code => $sorts) {
            DB::table('menu')
                ->where('code', $code)
                ->where('parentCode', 'REPORT')
                ->update(['sort' => $sorts['new'], 'updated_at' => $now]);
        }

        // Pastikan semua role yang memiliki minimal satu child menu pajak juga mendapat parent TAX.
        $roleCodes = DB::table('role_menu')
            ->whereIn('menuCode', array_keys($this->taxChildren))
            ->whereNull('deleted_at')
            ->pluck('roleCode')
            ->push('SPRADMIN')
            ->unique()
            ->values()
            ->all();

        foreach ($roleCodes as $roleCode) {
            $hasAccess = DB::table('role_menu')
                ->where('roleCode', $roleCode)
                ->where('menuCode', 'TAX')
                ->whereNull('deleted_at')
                ->exists();

            if ($hasAccess) {
                continue;
            }

            DB::table('role_menu')->insert([
                'id' => (string) Str::uuid(),
                'code' => GenerateCode::generateUniqueCode('TRL', 'role_menu'),
                'roleCode' => $roleCode,
                'menuCode' => 'TAX',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $now = Carbon::now();

        foreach ($this->taxChildren as $code => $child) {
            DB::table('menu')->where('code', $code)->update([
                'parentCode' => 'REPORT',
                'sort' => $child['oldSort'],
                'updated_at' => $now,
            ]);
        }

        foreach ($this->reportShift as $code => $sorts) {
            DB::table('menu')
                ->where('code', $code)
                ->where('parentCode', 'REPORT')
                ->update(['sort' => $sorts['old'], 'updated_at' => $now]);
        }

        DB::table('menu')
            ->where('code', 'REPORT')
            ->where('parentCode', '0')
            ->update(['sort' => 9, 'updated_at' => $now]);

        DB::table('menu')
            ->where('code', 'ADMINISTRATOR')
            ->where('parentCode', '0')
            ->update(['sort' => 10, 'updated_at' => $now]);

        DB::table('role_menu')->where('menuCode', 'TAX')->delete();
        DB::table('menu')->where('code', 'TAX')->delete();
    }
};
