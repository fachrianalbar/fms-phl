<?php

namespace App\Models\Finance;

use App\Traits\Uuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class TaxDeductionDetail extends Model
{
    use SoftDeletes, Uuid;

    public $incrementing = false;

    protected $table = 'tax_deduction_detail';

    protected $fillable = [
        'code',
        'taxDeductionCode',
        'invoiceCode',
        'pph_amount',
    ];

    protected function casts(): array
    {
        return [
            'pph_amount' => 'integer',
        ];
    }

    public function taxDeduction(): BelongsTo
    {
        return $this->belongsTo(TaxDeduction::class, 'taxDeductionCode', 'code');
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoiceCode', 'code');
    }
}
