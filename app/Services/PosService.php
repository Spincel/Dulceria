<?php

namespace App\Services;

use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\ProductPresentation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PosService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
    ) {}

    public function openSession(int $locationId, int $userId, float $openingAmount = 0, ?string $notes = null): PosSession
    {
        $existingOpen = PosSession::where('location_id', $locationId)
            ->where('status', 'open')
            ->first();

        if ($existingOpen) {
            throw new InvalidArgumentException('Ya existe una caja abierta en esta sucursal.');
        }

        $opening = round(max(0, $openingAmount), 2);

        return PosSession::create([
            'location_id' => $locationId,
            'user_id' => $userId,
            'status' => 'open',
            'opening_amount' => $opening,
            'expected_cash_amount' => $opening,
            'notes' => $notes,
            'opened_at' => now(),
        ]);
    }

    public function registerSale(PosSession $session, array $data, int $userId): PosSale
    {
        if ($session->status !== 'open') {
            throw new InvalidArgumentException('La caja está cerrada. Abre turno primero.');
        }

        return DB::transaction(function () use ($session, $data, $userId) {
            $tier = $data['price_tier'] ?? 'public';
            $folio = 'VTA-'.now()->format('Ymd').'-'.Str::upper(Str::random(4));

            $sale = PosSale::create([
                'folio' => $folio,
                'pos_session_id' => $session->id,
                'location_id' => $session->location_id,
                'user_id' => $userId,
                'customer_id' => $data['customer_id'] ?? null,
                'price_tier' => $tier,
                'payment_method' => $data['payment_method'] ?? 'cash',
                'total_amount' => 0,
                'cash_amount' => 0,
                'card_amount' => 0,
                'transfer_amount' => 0,
                'tendered_amount' => 0,
                'change_amount' => 0,
                'payment_reference' => $data['payment_reference'] ?? null,
                'status' => 'completed',
                'notes' => $data['notes'] ?? null,
                'sold_at' => now(),
            ]);

            $total = 0.0;

            foreach ($data['items'] as $row) {
                $product = Product::findOrFail($row['product_id']);
                $presentation = ProductPresentation::where('product_id', $product->id)
                    ->findOrFail($row['presentation_id']);

                $qty = max(1, (int) $row['quantity']);
                $factor = $presentation->conversion_factor;
                $baseQty = $qty * $factor;

                $unitPrice = match ($tier) {
                    'wholesale' => (float) $presentation->price_wholesale,
                    'zone' => (float) $presentation->price_zone,
                    default => (float) $presentation->price_public,
                };

                $subtotal = round($qty * $unitPrice, 2);
                $total += $subtotal;

                $sale->items()->create([
                    'product_id' => $product->id,
                    'presentation_id' => $presentation->id,
                    'quantity' => $qty,
                    'conversion_factor' => $factor,
                    'base_quantity' => $baseQty,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                ]);

                $this->inventoryService->applyMovement(
                    locationId: (int) $session->location_id,
                    product: $product,
                    presentation: $presentation,
                    presentationQty: $qty,
                    movementType: 'sale',
                    userId: $userId,
                    unitBaseCost: (float) $product->base_cost,
                    referenceType: PosSale::class,
                    referenceId: $sale->id,
                    notes: "Venta POS {$folio}",
                    allowNegative: true,
                );
            }

            $total = round($total, 2);
            $method = $data['payment_method'] ?? 'cash';

            $cardAmt = $method === 'card' ? $total : round((float) ($data['card_amount'] ?? 0), 2);
            $transferAmt = $method === 'transfer' ? $total : round((float) ($data['transfer_amount'] ?? 0), 2);
            $nonCash = $cardAmt + $transferAmt;

            $tendered = match ($method) {
                'card', 'transfer' => $total,
                'mixed' => round((float) ($data['tendered_amount'] ?? max(0, $total - $nonCash)), 2) + $nonCash,
                default => round((float) ($data['tendered_amount'] ?? $total), 2),
            };

            if ($method === 'cash' && $tendered < $total) {
                throw new InvalidArgumentException('El efectivo recibido no cubre el total de la venta.');
            }
            if ($method === 'mixed' && $tendered < $total) {
                throw new InvalidArgumentException('La suma de pagos no cubre el total de la venta.');
            }

            $cashNet = match ($method) {
                'card', 'transfer' => 0.0,
                default => max(0, round($total - $nonCash, 2)),
            };
            $change = max(0, round($tendered - $total, 2));

            $sale->update([
                'total_amount' => $total,
                'cash_amount' => $cashNet,
                'card_amount' => $cardAmt,
                'transfer_amount' => $transferAmt,
                'tendered_amount' => $tendered,
                'change_amount' => $change,
            ]);

            $newCashTotal = round((float) $session->cash_sales_total + $cashNet, 2);
            $session->increment('sales_count');
            $session->update([
                'cash_sales_total' => $newCashTotal,
                'card_sales_total' => round((float) $session->card_sales_total + $cardAmt, 2),
                'transfer_sales_total' => round((float) $session->transfer_sales_total + $transferAmt, 2),
                'expected_cash_amount' => round((float) $session->opening_amount + $newCashTotal, 2),
            ]);

            return $sale->fresh(['location', 'customer', 'items.product', 'items.presentation']);
        });
    }

    public function closeSession(PosSession $session, float $countedCash, ?string $notes = null): PosSession
    {
        if ($session->status !== 'open') {
            throw new InvalidArgumentException('Esta caja ya fue cerrada.');
        }

        $counted = round(max(0, $countedCash), 2);
        $expected = round((float) $session->expected_cash_amount, 2);
        $diff = round($counted - $expected, 2);

        $session->update([
            'status' => 'closed',
            'closing_counted_amount' => $counted,
            'difference_amount' => $diff,
            'notes' => $notes ?: $session->notes,
            'closed_at' => now(),
        ]);

        return $session->fresh(['location', 'user']);
    }
}
