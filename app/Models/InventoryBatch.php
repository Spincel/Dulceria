<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryBatch extends Model
{
    protected $fillable = [
        'location_id',
        'product_id',
        'batch_code',
        'expires_at',
        'quantity_remaining',
        'unit_base_cost',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'date',
            'quantity_remaining' => 'integer',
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
}
