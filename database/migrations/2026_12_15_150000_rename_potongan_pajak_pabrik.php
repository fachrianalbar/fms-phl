<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('menu')
            ->where('code', 'FACTORY_TAX_REPORT')
            ->update(['nama' => 'Potongan Pajak Pabrik', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('menu')
            ->where('code', 'FACTORY_TAX_REPORT')
            ->update(['nama' => 'Potongan Pajak', 'updated_at' => now()]);
    }
};
