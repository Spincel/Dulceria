<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PricingRule extends Model
{
    protected $fillable = [
        'scope',
        'category_id',
        'margin_public',
        'margin_wholesale',
        'margin_zone',
        'rounding_mode',
    ];

    protected function casts(): array
    {
        return [
            'margin_public' => 'float',
            'margin_wholesale' => 'float',
            'margin_zone' => 'float',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    public static function applyRounding(float $price, string $mode = 'none'): float
    {
        return match ($mode) {
            'half' => round($price * 2) / 2,
            'integer' => round($price),
            default => round($price, 2),
        };
    }

    /**
     * Obtiene la regla global y las reglas específicas por categoría.
     *
     * @return array{global: array<string, mixed>, by_category: array<int, array<string, mixed>>}
     */
    public static function getStructuredRules(): array
    {
        $rules = static::query()->get();
        $global = $rules->firstWhere('scope', 'global');

        $globalPayload = [
            'margin_public' => $global?->margin_public ?? 28.0,
            'margin_wholesale' => $global?->margin_wholesale ?? 20.0,
            'margin_zone' => $global?->margin_zone ?? 15.0,
            'rounding_mode' => $global?->rounding_mode ?? 'none',
        ];

        $byCategory = [];
        foreach ($rules->where('scope', 'category') as $rule) {
            if ($rule->category_id) {
                $byCategory[$rule->category_id] = [
                    'id' => $rule->id,
                    'margin_public' => $rule->margin_public,
                    'margin_wholesale' => $rule->margin_wholesale,
                    'margin_zone' => $rule->margin_zone,
                    'rounding_mode' => $rule->rounding_mode,
                ];
            }
        }

        return [
            'global' => $globalPayload,
            'by_category' => $byCategory,
        ];
    }
}
