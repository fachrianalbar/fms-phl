<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('vendor_tax_deduction_detail') && Schema::hasColumn('vendor_tax_deduction_detail', 'vendorPaymentId')) {
            Schema::table('vendor_tax_deduction_detail', function (Blueprint $table): void {
                // vendor_payment.id bertipe UUID (36 karakter), sebelumnya kolom ini terlalu sempit (30).
                $table->string('vendorPaymentId', 36)->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('vendor_tax_deduction_detail') && Schema::hasColumn('vendor_tax_deduction_detail', 'vendorPaymentId')) {
            Schema::table('vendor_tax_deduction_detail', function (Blueprint $table): void {
                $table->string('vendorPaymentId', 30)->change();
            });
        }
    }
};
