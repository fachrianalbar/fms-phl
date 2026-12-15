<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * File PDF bukti faktur pajak per invoice / pembayaran vendor.
     */
    public function up(): void
    {
        Schema::table('invoice', function (Blueprint $table) {
            if (! Schema::hasColumn('invoice', 'tax_invoice_file_name')) {
                $table->string('tax_invoice_file_name')->nullable();
            }
        });

        Schema::table('vendor_payment', function (Blueprint $table) {
            if (! Schema::hasColumn('vendor_payment', 'tax_invoice_file_name')) {
                $table->string('tax_invoice_file_name')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('invoice', function (Blueprint $table) {
            $table->dropColumn('tax_invoice_file_name');
        });

        Schema::table('vendor_payment', function (Blueprint $table) {
            $table->dropColumn('tax_invoice_file_name');
        });
    }
};
