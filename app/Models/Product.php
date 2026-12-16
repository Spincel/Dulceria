<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $fillable = [
        'category_id',
        'sku',
        'name',
        'brand',
        'base_unit_name',
        'base_cost',
        'track_expiry',
        'min_stock_global',
        'description',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'base_cost' => 'decimal:4',
            'track_expiry' => 'boolean',
            'min_stock_global' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public function presentations(): HasMany
    {
        return $this->hasMany(ProductPresentation::class)->orderBy('conversion_factor');
    }

    public function stocks(): HasMany
    {
        return $this->hasMany(InventoryStock::class);
    }

    public function batches(): HasMany
    {
        return $this->hasMany(InventoryBatch::class);
    }

    public function costHistories(): HasMany
    {
        return $this->hasMany(ProductCostHistory::class)->latest('id');
    }

    /**
     * Convierte una cantidad en unidades base a texto legible usando la presentación mayor (ej. Cartones + Bolsas).
     */
    public function formatBreakdown(int $baseQuantity): string
    {
        $presentations = $this->relationLoaded('presentations')
            ? $this->presentations
            : $this->presentations()->get();

        $largest = $presentations
            ->where('is_active', true)
            ->where('conversion_factor', '>', 1)
            ->sortByDesc('conversion_factor')
            ->first();

        if (! $largest || $baseQuantity === 0) {
            return "{$baseQuantity} {$this->base_unit_name}";
        }

        $sign = $baseQuantity < 0 ? '-' : '';
        $abs = abs($baseQuantity);
        $boxes = intdiv($abs, $largest->conversion_factor);
        $remainder = $abs % $largest->conversion_factor;

        $parts = [];
        if ($boxes > 0) {
            $parts[] = "{$boxes} × {$largest->name}";
        }
        if ($remainder > 0 || empty($parts)) {
            $parts[] = "{$remainder} × {$this->base_unit_name}";
        }

        return $sign.implode(' + ', $parts);
    }
}
