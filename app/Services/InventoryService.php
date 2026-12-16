<?php

namespace App\Services;

use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\ProductPresentation;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class InventoryService
{
    /**
     * Registra un movimiento de inventario atómico en unidades base y deja rastro en Kardex.
     */
    public function applyMovement(
        int $locationId,
        Product $product,
        ?ProductPresentation $presentation,
        int $presentationQty,
        string $movementType,
        ?int $userId = null,
        ?float $unitBaseCost = null,
        ?string $referenceType = null,
        ?int $referenceId = null,
        ?string $notes = null,
        ?string $batchCode = null,
        ?string $expiresAt = null,
        bool $allowNegative = false,
    ): InventoryMovement {
        if ($presentationQty <= 0) {
            throw new InvalidArgumentException('La cantidad del movimiento debe ser mayor a cero.');
        }

        $factor = $presentation?->conversion_factor ?? 1;
        $baseQty = $presentationQty * $factor;
        $isOutgoing = in_array($movementType, ['transfer_out', 'sale', 'adjustment_out'], true);
        $delta = $isOutgoing ? -$baseQty : $baseQty;

        return DB::transaction(function () use (
            $locationId,
            $product,
            $presentation,
            $presentationQty,
            $factor,
            $movementType,
            $delta,
            $baseQty,
            $isOutgoing,
            $userId,
            $unitBaseCost,
            $referenceType,
            $referenceId,
            $notes,
            $batchCode,
            $expiresAt,
            $allowNegative
        ) {
            $stock = InventoryStock::query()
                ->where('location_id', $locationId)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if (! $stock) {
                $stock = InventoryStock::create([
                    'location_id' => $locationId,
                    'product_id' => $product->id,
                    'quantity_on_hand' => 0,
                    'quantity_reserved' => 0,
                    'min_stock' => (int) ($product->min_stock_global ?? 0),
                    'max_stock' => 0,
                ]);
                $stock = InventoryStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
            }

            $newBalance = $stock->quantity_on_hand + $delta;
            $availableBefore = $stock->quantity_on_hand - $stock->quantity_reserved;

            if ($isOutgoing && ! $allowNegative && $availableBefore < $baseQty) {
                throw new InvalidArgumentException(
                    "Existencia insuficiente para {$product->name}. Disponible: {$availableBefore} {$product->base_unit_name}, requerido: {$baseQty}."
                );
            }

            $stock->update(['quantity_on_hand' => $newBalance]);

            if (! $isOutgoing && ($batchCode || $expiresAt)) {
                InventoryBatch::create([
                    'location_id' => $locationId,
                    'product_id' => $product->id,
                    'batch_code' => $batchCode ?: 'LOTE-'.now()->format('Ymd'),
                    'expires_at' => $expiresAt,
                    'quantity_remaining' => $baseQty,
                    'unit_base_cost' => $unitBaseCost ?? $product->base_cost,
                ]);
            }

            return InventoryMovement::create([
                'location_id' => $locationId,
                'product_id' => $product->id,
                'presentation_id' => $presentation?->id,
                'user_id' => $userId,
                'movement_type' => $movementType,
                'presentation_qty' => $presentationQty,
                'factor_used' => $factor,
                'base_qty_delta' => $delta,
                'balance_after' => $newBalance,
                'unit_base_cost' => $unitBaseCost ?? $product->base_cost,
                'reference_type' => $referenceType,
                'reference_id' => $referenceId,
                'notes' => $notes,
            ]);
        });
    }

    /**
     * Aparta inventario en Almacén General para un pedido de zona (sin descontar físico aún).
     */
    public function reserveStock(int $locationId, Product $product, int $baseQty): void
    {
        if ($baseQty <= 0) {
            return;
        }

        DB::transaction(function () use ($locationId, $product, $baseQty) {
            $stock = InventoryStock::query()
                ->where('location_id', $locationId)
                ->where('product_id', $product->id)
                ->lockForUpdate()
                ->first();

            if (! $stock) {
                $stock = InventoryStock::create([
                    'location_id' => $locationId,
                    'product_id' => $product->id,
                    'quantity_on_hand' => 0,
                    'quantity_reserved' => 0,
                    'min_stock' => (int) ($product->min_stock_global ?? 0),
                    'max_stock' => 0,
                ]);
                $stock = InventoryStock::query()->whereKey($stock->id)->lockForUpdate()->firstOrFail();
            }

            $stock->increment('quantity_reserved', $baseQty);
        });
    }

    /**
     * Libera inventario apartado (al surtir definitivamente o cancelar un pedido).
     */
    public function releaseReservedStock(int $locationId, int $productId, int $baseQty): void
    {
        if ($baseQty <= 0) {
            return;
        }

        DB::transaction(function () use ($locationId, $productId, $baseQty) {
            $stock = InventoryStock::query()
                ->where('location_id', $locationId)
                ->where('product_id', $productId)
                ->lockForUpdate()
                ->first();

            if ($stock) {
                $stock->update([
                    'quantity_reserved' => max(0, $stock->quantity_reserved - $baseQty),
                ]);
            }
        });
    }
}
