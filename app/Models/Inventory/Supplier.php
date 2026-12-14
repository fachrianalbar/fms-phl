<?php

namespace App\Models\Inventory;

use App\Traits\Uuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Supplier extends Model
{
    use HasFactory, SoftDeletes, Uuid;

    protected $table = 'supplier';

    public $incrementing = false;

    protected $fillable = [
        'code',
        'name',
        'address',
        'pic',
        'phone',
        'email',
        'ppn',
        'pph',
        'payment_term_days',
        'bank_name',
        'bank_account_number',
        'bank_account_name',
    ];

    protected $casts = [
        'payment_term_days' => 'integer',
    ];
}
