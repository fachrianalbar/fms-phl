<?php

use App\Helpers\GenerateCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('supplier_payment_nota')) {
            Schema::create('supplier_payment_nota', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('code')->unique();
                $table->string('supplierCode');
                $table->string('status')->default('pending');
                $table->bigInteger('totalAmount')->default(0);
                $table->date('paidDate')->nullable();
                $table->string('userBankCode')->nullable();
                $table->string('batchCode')->nullable();
                $table->string('description')->nullable();
                $table->string('createdBy')->nullable();
                $table->string('paidBy')->nullable();
                $table->timestamps();
                $table->index(['supplierCode', 'status']);
            });
        }

        if (! Schema::hasTable('supplier_payment_nota_detail')) {
            Schema::create('supplier_payment_nota_detail', function (Blueprint $table) {
                $table->uuid('id')->primary();
                $table->string('notaCode');
                $table->string('purchaseCode');
                $table->bigInteger('amount')->default(0);
                $table->bigInteger('expectedRemaining')->default(0);
                $table->timestamps();
                $table->index(['notaCode']);
                $table->index(['purchaseCode']);
            });
        }

        $now = Carbon::now();

        if (! DB::table('menu')->where('code', 'SUPPLIER_PAYMENT_NOTA')->exists()) {
            DB::table('menu')->insert([
                'id' => (string) Str::uuid(),
                'code' => 'SUPPLIER_PAYMENT_NOTA',
                'name' => 'Supplier Payment Nota',
                'nama' => 'Nota Pembayaran Supplier',
                'parentCode' => 'SUPPLIER_GROUP',
                'url' => 'purchasing/supplier-payment-nota',
                'icon' => null,
                'sort' => 6,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roleCodes = DB::table('role_menu')
            ->where('menuCode', 'PURCHASE_PAYMENT')
            ->whereNull('deleted_at')
            ->pluck('roleCode')
            ->push('SPRADMIN')
            ->unique();

        foreach ($roleCodes as $roleCode) {
            $existing = DB::table('role_menu')
                ->where('roleCode', $roleCode)
                ->where('menuCode', 'SUPPLIER_PAYMENT_NOTA')
                ->first();

            if ($existing) {
                if ($existing->deleted_at !== null) {
                    DB::table('role_menu')
                        ->where('id', $existing->id)
                        ->update(['deleted_at' => null, 'updated_at' => $now]);
                }
                continue;
            }

            DB::table('role_menu')->insert([
                'id' => (string) Str::uuid(),
                'code' => GenerateCode::generateUniqueCode('TRL', 'role_menu'),
                'roleCode' => $roleCode,
                'menuCode' => 'SUPPLIER_PAYMENT_NOTA',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('role_menu')->where('menuCode', 'SUPPLIER_PAYMENT_NOTA')->delete();
        DB::table('menu')->where('code', 'SUPPLIER_PAYMENT_NOTA')->delete();
        Schema::dropIfExists('supplier_payment_nota_detail');
        Schema::dropIfExists('supplier_payment_nota');
    }
};
