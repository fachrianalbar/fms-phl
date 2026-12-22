<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pembayaran nota per perusahaan mobil: satu nota dapat dibayar dalam
 * beberapa batch (satu per perusahaan) dengan tanggal bayar dan rekening
 * sumber dana masing-masing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('supplier_payment_nota_payment')) {
            Schema::create('supplier_payment_nota_payment', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('notaCode', 32)->index();
                $table->string('groupKey', 32);
                $table->string('groupLabel', 64);
                $table->unsignedBigInteger('amount')->default(0);
                $table->date('paidDate')->nullable();
                $table->string('userBankCode', 64)->nullable();
                $table->string('batchCode', 64)->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_payment_nota_payment');
    }
};
