<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('menu')->where('code', 'PROFIT_LOSS')->update([
            'nama' => 'Laporan Laba Rugi Per Mobil',
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('menu')->where('code', 'PROFIT_LOSS')->update([
            'nama' => 'Laba & Rugi',
            'updated_at' => now(),
        ]);
    }
};
