<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Pilihan per order: biaya ditagihkan (on charge) ikut kena PPh atau tidak.
     * Default 1 (kena) mengikuti perilaku basis subtotal yang berjalan.
     */
    public function up(): void
    {
        Schema::table('order', function (Blueprint $table) {
            if (! Schema::hasColumn('order', 'pph_include_on_charge')) {
                $table->boolean('pph_include_on_charge')->default(true);
            }
        });
    }

    public function down(): void
    {
        Schema::table('order', function (Blueprint $table) {
            $table->dropColumn('pph_include_on_charge');
        });
    }
};
