<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ZoneOrderItem extends Model
{
    protected $fillable = [
        'zone_order_id',
        'product_id',
        'presentation_id',
        'quantity_ordered',
        'quantity_picked',
        'factor_used',
        'base_quantity_ordered',
        'base_quantity_picked',
        'unit_price',
        'subtotal',
        'is_picked',
    ];

    protected function casts(): array
    {
        return [
            'quantity_ordered' => 'integer',
            'quantity_picked' => 'integer',
            'factor_used' => 'integer',
            'base_quantity_ordered' => 'integer',
            'base_quantity_picked' => 'integer',
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'is_picked' => 'boolean',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ZoneOrder::class, 'zone_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function presentation(): BelongsTo
    {
        return $this->belongsTo(ProductPresentation::class);
    }
}
