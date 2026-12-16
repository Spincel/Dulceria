<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductCostHistory extends Model
{
    protected $fillable = [
        'product_id',
        'user_id',
        'old_base_cost',
        'new_base_cost',
        'source_type',
        'source_id',
        'reason',
        'prices_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'old_base_cost' => 'decimal:4',
            'new_base_cost' => 'decimal:4',
            'prices_snapshot' => 'array',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
