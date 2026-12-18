<?php

namespace App\Models\Data;

use App\Models\Master\Customer;
use App\Models\Master\FleetType;
use App\Models\Master\Location;
use App\Models\Master\Material;
use App\Models\Master\RouteType;
use App\Traits\Uuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Route extends Model
{
    use HasFactory, SoftDeletes, Uuid;

    protected $table = 'route';

    public $incrementing = false;

    protected $fillable = [
        'code',
        'name',
        'customerCode',
        'originLocationCode',
        'destinationLocationCode',
        'fleetTypeCode',
        'price',
        'vendorPrice',
        'personalVendorPrice',
        'routeTypeCode',
        'description',
        'materialCode',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'vendorPrice' => 'decimal:2',
        'personalVendorPrice' => 'decimal:2',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class, 'customerCode', 'code');
    }

    /**
     * Cari rute setara milik customer tertentu (nama, asal, tujuan, tipe rute,
     * dan material sama). Dipakai saat order menunjuk rute milik customer lain
     * agar harga master mengikuti master rute customer order tersebut.
     */
    public function resolveForCustomer(?string $customerCode): ?Route
    {
        if (! $customerCode || $this->customerCode === $customerCode) {
            return null;
        }

        $query = static::query()
            ->where('customerCode', $customerCode)
            ->where('name', $this->name)
            ->where('originLocationCode', $this->originLocationCode)
            ->where('destinationLocationCode', $this->destinationLocationCode)
            ->where('routeTypeCode', $this->routeTypeCode);

        $exact = (clone $query)
            ->where('materialCode', $this->materialCode ?? '')
            ->first();

        if ($exact) {
            return $exact;
        }

        $candidates = $query->get();

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    public function originLocation()
    {
        return $this->belongsTo(Location::class, 'originLocationCode', 'code');
    }

    public function destinationLocation()
    {
        return $this->belongsTo(Location::class, 'destinationLocationCode', 'code');
    }

    public function fleetType()
    {
        return $this->belongsTo(FleetType::class, 'fleetTypeCode', 'code');
    }

    public function routeDetail()
    {
        return $this->hasMany(RouteDetail::class, 'routeCode', 'code');
    }

    public function routeType()
    {
        return $this->belongsTo(RouteType::class, 'routeTypeCode', 'code');
    }

    public function routePriceExternal()
    {
        return $this->hasMany(\App\Models\Data\RoutePriceExternal::class, 'route_id', 'id');
    }

    public function material()
    {
        return $this->belongsTo(Material::class, 'materialCode', 'code');
    }

    /**
     * Keterangan rute yang ditampilkan: nama material dari Master Material,
     * fallback ke teks keterangan lama (description) bila belum terpetakan.
     */
    public function getMaterialLabelAttribute(): ?string
    {
        return $this->material?->name ?? $this->description;
    }
}
