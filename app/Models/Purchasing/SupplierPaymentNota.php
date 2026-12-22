<?php

namespace App\Models\Purchasing;

use App\Models\Inventory\Supplier;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SupplierPaymentNota extends Model
{
    protected $table = 'supplier_payment_nota';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'code',
        'supplierCode',
        'status',
        'totalAmount',
        'paidDate',
        'userBankCode',
        'batchCode',
        'description',
        'createdBy',
        'paidBy',
    ];

    protected $casts = [
        'totalAmount' => 'int',
        'paidDate' => 'date',
    ];

    protected static function booted(): void
    {
        static::creating(function (SupplierPaymentNota $nota) {
            if (empty($nota->id)) {
                $nota->id = (string) Str::uuid();
            }
        });
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class, 'supplierCode', 'code');
    }

    public function details()
    {
        return $this->hasMany(SupplierPaymentNotaDetail::class, 'notaCode', 'code');
    }

    public function payments()
    {
        return $this->hasMany(SupplierPaymentNotaPayment::class, 'notaCode', 'code')
            ->orderBy('created_at');
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }
}
