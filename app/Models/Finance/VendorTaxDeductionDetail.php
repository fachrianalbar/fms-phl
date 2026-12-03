<?php

namespace App\Models\Finance;

use App\Traits\Uuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class VendorTaxDeductionDetail extends Model
{
    use SoftDeletes, Uuid;

    public $incrementing = false;

    protected $table = 'vendor_tax_deduction_detail';

    protected $fillable = [
        'code',
        'vendorTaxDeductionCode',
        'vendorPaymentId',
        'pph_amount',
    ];

    protected function casts(): array
    {
        return [
            'pph_amount' => 'integer',
        ];
    }

    public function vendorTaxDeduction(): BelongsTo
    {
        return $this->belongsTo(VendorTaxDeduction::class, 'vendorTaxDeductionCode', 'code');
    }

    public function vendorPayment(): BelongsTo
    {
        return $this->belongsTo(VendorPayment::class, 'vendorPaymentId', 'id');
    }
}
