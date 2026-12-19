<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductPresentation extends Model
{
    protected $fillable = [
        'product_id',
        'name',
        'barcode',
        'conversion_factor',
        'is_base',
        'is_default_purchase',
        'is_default_sale',
        'price_public',
        'price_wholesale',
        'price_zone',
        'promo_active',
        'promo_badge',
        'promo_message',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'conversion_factor' => 'integer',
            'is_base' => 'boolean',
            'is_default_purchase' => 'boolean',
            'is_default_sale' => 'boolean',
            'price_public' => 'decimal:2',
            'price_wholesale' => 'decimal:2',
            'price_zone' => 'decimal:2',
            'promo_active' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
