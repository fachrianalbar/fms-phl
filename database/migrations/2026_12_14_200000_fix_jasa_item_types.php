<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * JASA-42/43/44 masih bertipe 'part' sehingga muncul di menu Barang.
     * Samakan dengan item JASA lain: tipe 'jasa'.
     */
    public function up(): void
    {
        DB::table('item')
            ->whereIn('code', ['JASA-42', 'JASA-43', 'JASA-44'])
            ->where('type', 'part')
            ->update(['type' => 'jasa', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('item')
            ->whereIn('code', ['JASA-42', 'JASA-43', 'JASA-44'])
            ->update(['type' => 'part', 'updated_at' => now()]);
    }
};
