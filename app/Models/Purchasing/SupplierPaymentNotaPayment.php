<?php

namespace App\Models\Purchasing;

use App\Models\Bank\UserBank;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SupplierPaymentNotaPayment extends Model
{
    protected $table = 'supplier_payment_nota_payment';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'notaCode',
        'groupKey',
        'groupLabel',
        'amount',
        'paidDate',
        'userBankCode',
        'batchCode',
    ];

    protected $casts = [
        'amount' => 'int',
        'paidDate' => 'date',
    ];

    protected static function booted(): void
    {
        static::creating(function (SupplierPaymentNotaPayment $payment) {
            if (empty($payment->id)) {
                $payment->id = (string) Str::uuid();
            }
        });
    }

    public function nota()
    {
        return $this->belongsTo(SupplierPaymentNota::class, 'notaCode', 'code');
    }

    public function userBank()
    {
        return $this->belongsTo(UserBank::class, 'userBankCode', 'code');
    }
}
