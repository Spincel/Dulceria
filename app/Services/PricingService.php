<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductCostHistory;
use Illuminate\Support\Facades\DB;

class PricingService
{
    /**
     * Actualiza el costo maestro del producto y los precios de todas sus presentaciones en un solo paso.
     *
     * @param  array<int, array{id: int, price_public: float|string, price_wholesale: float|string, price_zone: float|string}>  $presentationPrices
     */
    public function updateMasterCostAndPrices(
        Product $product,
        float $newBaseCost,
        array $presentationPrices = [],
        ?int $userId = null,
        string $sourceType = 'manual',
        ?int $sourceId = null,
        ?string $reason = null,
        bool $scaleExistingPricesWhenOmitted = false,
    ): Product {
        return DB::transaction(function () use (
            $product,
            $newBaseCost,
            $presentationPrices,
            $userId,
            $sourceType,
            $sourceId,
            $reason,
            $scaleExistingPricesWhenOmitted
        ) {
            $oldBaseCost = (float) $product->base_cost;

            $product->update([
                'base_cost' => round($newBaseCost, 4),
            ]);

            $product->load('presentations');

            if (! empty($presentationPrices)) {
                $byId = collect($presentationPrices)->keyBy('id');
                foreach ($product->presentations as $presentation) {
                    if ($byId->has($presentation->id)) {
                        $row = $byId->get($presentation->id);
                        $presentation->update([
                            'price_public' => round((float) $row['price_public'], 2),
                            'price_wholesale' => round((float) $row['price_wholesale'], 2),
                            'price_zone' => round((float) $row['price_zone'], 2),
                        ]);
                    }
                }
            } elseif ($scaleExistingPricesWhenOmitted && $oldBaseCost > 0 && $newBaseCost > 0 && abs($newBaseCost - $oldBaseCost) > 0.0001) {
                $ratio = $newBaseCost / $oldBaseCost;
                foreach ($product->presentations as $presentation) {
                    $presentation->update([
                        'price_public' => round((float) $presentation->price_public * $ratio, 2),
                        'price_wholesale' => round((float) $presentation->price_wholesale * $ratio, 2),
                        'price_zone' => round((float) $presentation->price_zone * $ratio, 2),
                    ]);
                }
            }

            $product->refresh()->load('presentations');

            ProductCostHistory::create([
                'product_id' => $product->id,
                'user_id' => $userId,
                'old_base_cost' => $oldBaseCost,
                'new_base_cost' => round($newBaseCost, 4),
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'reason' => $reason ?: 'Actualización centralizada de costo y precios',
                'prices_snapshot' => $product->presentations->map(fn ($p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'factor' => $p->conversion_factor,
                    'price_public' => $p->price_public,
                    'price_wholesale' => $p->price_wholesale,
                    'price_zone' => $p->price_zone,
                ])->values()->all(),
            ]);

            return $product;
        });
    }
}
