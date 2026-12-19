<?php

namespace App\Models\Purchasing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SupplierPaymentNotaDetail extends Model
{
    protected $table = 'supplier_payment_nota_detail';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'notaCode',
        'purchaseCode',
        'amount',
        'expectedRemaining',
    ];

    protected $casts = [
        'amount' => 'int',
        'expectedRemaining' => 'int',
    ];

    protected static function booted(): void
    {
        static::creating(function (SupplierPaymentNotaDetail $detail) {
            if (empty($detail->id)) {
                $detail->id = (string) Str::uuid();
            }
        });
    }

    public function nota()
    {
        return $this->belongsTo(SupplierPaymentNota::class, 'notaCode', 'code');
    }

    public function purchase()
    {
        return $this->belongsTo(Purchase::class, 'purchaseCode', 'code');
    }
}
