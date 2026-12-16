<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductPresentation;
use App\Models\PurchaseReceipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PurchaseReceiptService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly PricingService $pricingService,
    ) {}

    /**
     * Registra y confirma la entrada de un tráiler/compra al Almacén General.
     */
    public function createAndConfirm(array $data, int $userId): PurchaseReceipt
    {
        return DB::transaction(function () use ($data, $userId) {
            $folio = 'REC-'.now()->format('Ymd').'-'.Str::upper(Str::random(4));

            $receipt = PurchaseReceipt::create([
                'folio' => $folio,
                'supplier_id' => $data['supplier_id'] ?? null,
                'location_id' => $data['location_id'],
                'user_id' => $userId,
                'reference_document' => $data['reference_document'] ?? null,
                'received_date' => $data['received_date'],
                'status' => 'received',
                'update_master_cost' => (bool) ($data['update_master_cost'] ?? true),
                'notes' => $data['notes'] ?? null,
                'confirmed_at' => now(),
                'total_amount' => 0,
            ]);

            $total = 0;

            foreach ($data['items'] as $row) {
                /** @var Product $product */
                $product = Product::findOrFail($row['product_id']);
                /** @var ProductPresentation $presentation */
                $presentation = ProductPresentation::where('product_id', $product->id)
                    ->findOrFail($row['presentation_id']);

                $qty = (int) $row['quantity'];
                $factor = $presentation->conversion_factor;
                $baseQty = $qty * $factor;
                $presentationCost = (float) $row['presentation_cost'];
                $unitBaseCost = $presentationCost / $factor;
                $subtotal = round($qty * $presentationCost, 2);
                $total += $subtotal;

                $receipt->items()->create([
                    'product_id' => $product->id,
                    'presentation_id' => $presentation->id,
                    'quantity' => $qty,
                    'factor_used' => $factor,
                    'base_quantity' => $baseQty,
                    'presentation_cost' => $presentationCost,
                    'unit_base_cost' => $unitBaseCost,
                    'subtotal' => $subtotal,
                    'batch_code' => $row['batch_code'] ?? null,
                    'expires_at' => $row['expires_at'] ?? null,
                ]);

                $this->inventoryService->applyMovement(
                    locationId: (int) $receipt->location_id,
                    product: $product,
                    presentation: $presentation,
                    presentationQty: $qty,
                    movementType: 'purchase_receipt',
                    userId: $userId,
                    unitBaseCost: $unitBaseCost,
                    referenceType: PurchaseReceipt::class,
                    referenceId: $receipt->id,
                    notes: "Recepción {$receipt->folio}".($receipt->reference_document ? " ({$receipt->reference_document})" : ''),
                    batchCode: $row['batch_code'] ?? null,
                    expiresAt: $row['expires_at'] ?? null,
                );

                if ($receipt->update_master_cost && abs((float) $product->base_cost - $unitBaseCost) > 0.0001) {
                    $this->pricingService->updateMasterCostAndPrices(
                        product: $product,
                        newBaseCost: $unitBaseCost,
                        presentationPrices: [],
                        userId: $userId,
                        sourceType: 'purchase_receipt',
                        sourceId: $receipt->id,
                        reason: "Actualización automática desde recepción {$receipt->folio}",
                        scaleExistingPricesWhenOmitted: (bool) ($data['auto_scale_prices'] ?? false),
                    );
                }
            }

            $receipt->update(['total_amount' => round($total, 2)]);

            return $receipt->load(['supplier', 'location', 'items.product', 'items.presentation']);
        });
    }
}
