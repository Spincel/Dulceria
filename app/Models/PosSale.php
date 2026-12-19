<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PosSale extends Model
{
    protected $fillable = [
        'client_uuid',
        'folio',
        'pos_session_id',
        'location_id',
        'pos_terminal_id',
        'user_id',
        'customer_id',
        'price_tier',
        'payment_method',
        'total_amount',
        'cash_amount',
        'card_amount',
        'transfer_amount',
        'tendered_amount',
        'change_amount',
        'payment_reference',
        'payment_verification_status',
        'verified_by_user_id',
        'verified_at',
        'card_last4',
        'auth_code',
        'bank_name',
        'transfer_reference',
        'should_open_drawer',
        'has_stock_discrepancy',
        'status',
        'notes',
        'sold_at',
        'synced_at',
        'sync_source',
    ];

    protected function casts(): array
    {
        return [
            'total_amount' => 'decimal:2',
            'cash_amount' => 'decimal:2',
            'card_amount' => 'decimal:2',
            'transfer_amount' => 'decimal:2',
            'tendered_amount' => 'decimal:2',
            'change_amount' => 'decimal:2',
            'should_open_drawer' => 'boolean',
            'has_stock_discrepancy' => 'boolean',
            'verified_at' => 'datetime',
            'sold_at' => 'datetime',
            'synced_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(PosSession::class, 'pos_session_id');
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(PosTerminal::class, 'pos_terminal_id');
    }

    public function verifiedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'verified_by_user_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(PosSaleItem::class);
    }
}
