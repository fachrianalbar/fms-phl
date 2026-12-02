<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Petakan keterangan rute (route.description, teks bebas) ke Master Material
     * untuk rute yang teks keterangannya cocok persis dengan nama material.
     * Idempoten: hanya mengisi route yang materialCode-nya masih kosong.
     * Keterangan lama (description) tidak diubah/dihapus.
     */
    public function up(): void
    {
        DB::statement(
            "UPDATE route r
             JOIN material m
               ON m.name COLLATE utf8mb4_unicode_ci = r.description
              AND m.deleted_at IS NULL
             SET r.materialCode = m.code
             WHERE r.materialCode IS NULL
               AND r.description IS NOT NULL
               AND r.description <> ''"
        );
    }

    public function down(): void
    {
        // Sengaja kosong: backfill ini tidak membedakan materialCode hasil
        // pemetaan otomatis vs yang diisi manual sesudahnya, jadi tidak
        // aman untuk di-rollback otomatis.
    }
};
