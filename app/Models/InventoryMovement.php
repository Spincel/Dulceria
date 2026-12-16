<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryMovement extends Model
{
    protected $fillable = [
        'location_id',
        'product_id',
        'presentation_id',
        'user_id',
        'movement_type',
        'presentation_qty',
        'factor_used',
        'base_qty_delta',
        'balance_after',
        'unit_base_cost',
        'reference_type',
        'reference_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'presentation_qty' => 'integer',
            'factor_used' => 'integer',
            'base_qty_delta' => 'integer',
            'balance_after' => 'integer',
            'unit_base_cost' => 'decimal:4',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function presentation(): BelongsTo
    {
        return $this->belongsTo(ProductPresentation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
