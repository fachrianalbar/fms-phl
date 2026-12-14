<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Info rekening pembayaran supplier (bank, nomor rekening, nama pemilik)
     * agar Laporan Pembayaran Supplier menunjukkan harus bayar ke mana.
     */
    public function up(): void
    {
        Schema::table('supplier', function (Blueprint $table) {
            if (! Schema::hasColumn('supplier', 'bank_name')) {
                $table->string('bank_name', 100)->nullable();
            }
            if (! Schema::hasColumn('supplier', 'bank_account_number')) {
                $table->string('bank_account_number', 50)->nullable();
            }
            if (! Schema::hasColumn('supplier', 'bank_account_name')) {
                $table->string('bank_account_name', 150)->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('supplier', function (Blueprint $table) {
            $table->dropColumn(['bank_name', 'bank_account_number', 'bank_account_name']);
        });
    }
};
