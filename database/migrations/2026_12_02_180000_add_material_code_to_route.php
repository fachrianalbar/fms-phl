<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('route', function (Blueprint $table) {
            $table->string('materialCode', 30)->nullable()->after('customerCode')->index();
        });
    }

    public function down(): void
    {
        Schema::table('route', function (Blueprint $table) {
            $table->dropIndex(['materialCode']);
            $table->dropColumn('materialCode');
        });
    }
};
