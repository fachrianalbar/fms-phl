<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Selaraskan flag PPh order lama dengan setting customer:
     * customer basis 'route' -> biaya ditagihkan tidak kena PPh (0);
     * selain itu kena PPh (1).
     */
    public function up(): void
    {
        DB::statement("
            UPDATE `order` o
            JOIN customer c ON c.code = o.customerCode
            SET o.pph_include_on_charge = CASE WHEN c.pphBaseType = 'route' THEN 0 ELSE 1 END
        ");
    }

    public function down(): void
    {
        // Tidak ada rollback data; flag dapat diubah manual per order.
    }
};
