<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('vendor_tax_deduction')) {
            Schema::create('vendor_tax_deduction', function (Blueprint $table) {
                $table->charset('utf8mb4');
                $table->collation('utf8mb4_0900_ai_ci');
                $table->uuid('id')->primary();
                $table->string('code', 30)->unique();
                $table->string('fleetCompanyCode', 30)->index();
                $table->string('withholding_tax_number', 100)->nullable();
                $table->bigInteger('withholding_tax_amount')->default(0);
                $table->date('withholding_tax_date')->nullable();
                $table->string('file_name')->nullable();
                $table->text('description')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (! Schema::hasTable('vendor_tax_deduction_detail')) {
            Schema::create('vendor_tax_deduction_detail', function (Blueprint $table) {
                $table->charset('utf8mb4');
                $table->collation('utf8mb4_0900_ai_ci');
                $table->uuid('id')->primary();
                $table->string('code', 30)->unique();
                $table->string('vendorTaxDeductionCode', 30)->index();
                $table->string('vendorPaymentId', 30)->index();
                $table->bigInteger('pph_amount')->nullable();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        // Menu Potongan Pajak Vendor di bawah REPORT (idempotent) + salin akses role dari menu Laporan Pajak Vendor.
        $menuExists = DB::table('menu')->where('code', 'VENDOR_TAX_DEDUCTION')->exists();
        if (! $menuExists) {
            DB::table('menu')->insert([
                'id' => (string) Str::uuid(),
                'code' => 'VENDOR_TAX_DEDUCTION',
                'name' => 'Vendor Tax Deduction',
                'nama' => 'Potongan Pajak Vendor',
                'parentCode' => 'REPORT',
                'url' => 'report/vendor-tax-deduction',
                'sort' => 17,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $roleCodes = DB::table('role_menu')
            ->where('menuCode', 'VENDOR_TAX_REPORT')
            ->whereNull('deleted_at')
            ->pluck('roleCode');

        foreach ($roleCodes as $roleCode) {
            $exists = DB::table('role_menu')
                ->where('roleCode', $roleCode)
                ->where('menuCode', 'VENDOR_TAX_DEDUCTION')
                ->exists();
            if (! $exists) {
                DB::table('role_menu')->insert([
                    'id' => (string) Str::uuid(),
                    'roleCode' => $roleCode,
                    'menuCode' => 'VENDOR_TAX_DEDUCTION',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('role_menu')->where('menuCode', 'VENDOR_TAX_DEDUCTION')->delete();
        DB::table('menu')->where('code', 'VENDOR_TAX_DEDUCTION')->delete();
        Schema::dropIfExists('vendor_tax_deduction_detail');
        Schema::dropIfExists('vendor_tax_deduction');
    }
};
