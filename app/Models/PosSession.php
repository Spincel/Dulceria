<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PosSession extends Model
{
    protected $fillable = [
        'location_id',
        'user_id',
        'status',
        'opening_amount',
        'expected_cash_amount',
        'closing_counted_amount',
        'difference_amount',
        'cash_sales_total',
        'card_sales_total',
        'transfer_sales_total',
        'sales_count',
        'notes',
        'opened_at',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'opening_amount' => 'decimal:2',
            'expected_cash_amount' => 'decimal:2',
            'closing_counted_amount' => 'decimal:2',
            'difference_amount' => 'decimal:2',
            'cash_sales_total' => 'decimal:2',
            'card_sales_total' => 'decimal:2',
            'transfer_sales_total' => 'decimal:2',
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function sales(): HasMany
    {
        return $this->hasMany(PosSale::class)->latest('sold_at');
    }
}
