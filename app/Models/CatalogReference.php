<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CatalogReference extends Model
{
    protected $fillable = [
        'barcode',
        'sku',
        'name',
        'brand',
        'category_name',
        'base_unit_name',
        'base_cost',
        'price_public',
        'price_wholesale',
        'price_zone',
        'source_name',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'base_cost' => 'decimal:4',
            'price_public' => 'decimal:2',
            'price_wholesale' => 'decimal:2',
            'price_zone' => 'decimal:2',
            'raw_payload' => 'array',
        ];
    }
}
