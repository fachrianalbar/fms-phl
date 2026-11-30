<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tambah kolom tanggal berhenti kerja (resignDate) pada master karyawan.
     *
     * Nullable: karyawan yang masih aktif tidak memiliki tanggal berhenti.
     * Idempotent: dilewati bila kolom sudah ada.
     */
    public function up(): void
    {
        if (! Schema::hasTable('employee') || Schema::hasColumn('employee', 'resignDate')) {
            return;
        }

        Schema::table('employee', function (Blueprint $table) {
            $table->date('resignDate')->nullable()->after('joinDate');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('employee') && Schema::hasColumn('employee', 'resignDate')) {
            Schema::table('employee', function (Blueprint $table) {
                $table->dropColumn('resignDate');
            });
        }
    }
};
