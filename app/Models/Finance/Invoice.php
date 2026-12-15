<?php

namespace App\Models\Finance;

use App\Models\Master\Customer;
use App\Traits\Uuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Invoice extends Model
{
    use HasFactory, SoftDeletes, Uuid;

    protected $table = 'invoice';

    public $incrementing = false;

    public const STATUS_CREATE = 1;

    public const STATUS_PARTIAL = 2;

    public const STATUS_FULL = 3;

    protected $fillable = [
        'code',
        'invoiceNumber',
        'poNumber',
        'receiptNumber',
        'invoiceDate',
        'overdueDate',
        'notes',
        'invoiceAmount',
        'routeAmount',
        'onChargeAmount',
        'ppnAmount',
        'pphAmount',
        'usePpn',
        'usePph',
        'ppnRate',
        'pphRate',
        'pphBaseType',
        'pphBaseAmount',
        'customerCode',
        'status',
        'tax_invoice_number',
        'tax_invoice_file_name',
        'withholding_tax_number',
        'withholding_tax_amount',
        'withholding_tax_date',
    ];

    protected $casts = [
        'invoiceAmount' => 'integer',
        'routeAmount' => 'integer',
        'onChargeAmount' => 'integer',
        'ppnAmount' => 'integer',
        'pphAmount' => 'integer',
        'usePpn' => 'boolean',
        'usePph' => 'boolean',
        'ppnRate' => 'float',
        'pphRate' => 'float',
        'pphBaseAmount' => 'integer',
        'status' => 'integer',
        'withholding_tax_amount' => 'decimal:2',
        'withholding_tax_date' => 'date',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customerCode', 'code');
    }

    public function details()
    {
        return $this->hasMany(InvoiceDetail::class, 'invoiceCode', 'code');
    }

    public function payments()
    {
        return $this->hasMany(InvoicePayment::class, 'invoiceCode', 'code');
    }

    /**
     * Claim (biaya lain-lain) yang mengurangi tagihan invoice ini.
     */
    public function claims()
    {
        return $this->hasMany(InvoicePaymentClaim::class, 'invoiceCode', 'code');
    }
}
