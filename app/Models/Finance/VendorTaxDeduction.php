<?php

namespace App\Models\Finance;

use App\Models\Master\FleetCompany;
use App\Traits\Uuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class VendorTaxDeduction extends Model
{
    use SoftDeletes, Uuid;

    public $incrementing = false;

    protected $table = 'vendor_tax_deduction';

    protected $fillable = [
        'code',
        'fleetCompanyCode',
        'withholding_tax_number',
        'withholding_tax_amount',
        'withholding_tax_date',
        'file_name',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'withholding_tax_date' => 'date',
            'withholding_tax_amount' => 'integer',
        ];
    }

    public function fleetCompany(): BelongsTo
    {
        return $this->belongsTo(FleetCompany::class, 'fleetCompanyCode', 'code');
    }

    public function details(): HasMany
    {
        return $this->hasMany(VendorTaxDeductionDetail::class, 'vendorTaxDeductionCode', 'code');
    }
}
