<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockTransfer extends Model
{
    protected $fillable = [
        'client_uuid',
        'folio',
        'from_location_id',
        'to_location_id',
        'vehicle_id',
        'driver_name',
        'vehicle_snapshot',
        'requested_by_user_id',
        'dispatched_by_user_id',
        'received_by_user_id',
        'status',
        'is_partial',
        'request_source',
        'notes',
        'dispatched_at',
        'received_at',
    ];

    protected function casts(): array
    {
        return [
            'is_partial' => 'boolean',
            'dispatched_at' => 'datetime',
            'received_at' => 'datetime',
        ];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'to_location_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    public function dispatchedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'dispatched_by_user_id');
    }

    public function receivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(StockTransferItem::class);
    }
}
