<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InventoryStock extends Model
{
    protected $fillable = [
        'location_id',
        'product_id',
        'quantity_on_hand',
        'quantity_reserved',
        'min_stock',
        'max_stock',
        'aisle_location',
    ];

    protected $appends = ['available_quantity'];

    protected function casts(): array
    {
        return [
            'quantity_on_hand' => 'integer',
            'quantity_reserved' => 'integer',
            'min_stock' => 'integer',
            'max_stock' => 'integer',
        ];
    }

    protected function availableQuantity(): Attribute
    {
        return Attribute::get(fn () => max(0, $this->quantity_on_hand - $this->quantity_reserved));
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
