<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ZoneOrder extends Model
{
    protected $fillable = [
        'folio',
        'client_uuid',
        'customer_id',
        'zone_id',
        'seller_assigned_zone_id',
        'is_cross_zone',
        'cross_zone_reason',
        'warehouse_location_id',
        'seller_user_id',
        'picker_user_id',
        'vehicle_id',
        'driver_name',
        'vehicle_snapshot',
        'status',
        'payment_terms',
        'payment_status',
        'total_amount',
        'paid_amount',
        'balance_due',
        'inventory_reserved',
        'inventory_deducted',
        'notes',
        'received_by_name',
        'delivery_signature',
        'ordered_at',
        'synced_at',
        'picking_started_at',
        'ready_at',
        'dispatched_at',
        'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'balance_due' => 'decimal:2',
            'inventory_reserved' => 'boolean',
            'inventory_deducted' => 'boolean',
            'is_cross_zone' => 'boolean',
            'ordered_at' => 'datetime',
            'synced_at' => 'datetime',
            'picking_started_at' => 'datetime',
            'ready_at' => 'datetime',
            'dispatched_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function sellerAssignedZone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'seller_assigned_zone_id');
    }

    public function warehouseLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'warehouse_location_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'seller_user_id');
    }

    public function picker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'picker_user_id');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(ZoneOrderItem::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(OrderPayment::class)->latest('paid_at');
    }
}
