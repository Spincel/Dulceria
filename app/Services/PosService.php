<?php

namespace App\Services;

use App\Events\PosTerminalUpdated;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\PosTerminal;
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

    public function openSession(
        int $locationId,
        int $userId,
        float $openingAmount = 0,
        ?string $notes = null,
        ?int $posTerminalId = null,
        ?int $parentSessionId = null,
        string $sessionMode = 'standard',
        ?string $clientUuid = null,
        string $syncSource = 'online',
        ?string $openedAt = null,
    ): PosSession {
        if ($clientUuid) {
            $existingByUuid = PosSession::where('client_uuid', $clientUuid)->first();
            if ($existingByUuid) {
                return $existingByUuid;
            }
        }

        $query = PosSession::where('location_id', $locationId)->where('status', 'open');
        if ($posTerminalId) {
            $query->where('pos_terminal_id', $posTerminalId);
        } else {
            $query->whereNull('pos_terminal_id');
        }

        if ($query->exists()) {
            throw new InvalidArgumentException(
                $posTerminalId
                    ? 'Ya existe un turno abierto en esta terminal.'
                    : 'Ya existe una caja abierta en esta sucursal.'
            );
        }

        return DB::transaction(function () use (
            $locationId,
            $userId,
            $openingAmount,
            $notes,
            $posTerminalId,
            $parentSessionId,
            $sessionMode,
            $clientUuid,
            $syncSource,
            $openedAt
        ) {
            $opening = round(max(0, $openingAmount), 2);
            $isBackup = $sessionMode === 'mobile_backup' || $parentSessionId !== null;

            $session = PosSession::create([
                'client_uuid' => $clientUuid,
                'location_id' => $locationId,
                'pos_terminal_id' => $posTerminalId,
                'parent_session_id' => $parentSessionId,
                'user_id' => $userId,
                'status' => 'open',
                'session_mode' => $isBackup ? 'mobile_backup' : 'standard',
                'is_contingency' => $isBackup,
                'opening_amount' => $opening,
                'expected_cash_amount' => $opening,
                'notes' => $notes,
                'opened_at' => $openedAt ?: now(),
                'synced_at' => now(),
                'sync_source' => $syncSource,
            ]);

            if ($parentSessionId) {
                PosSession::where('id', $parentSessionId)->update(['is_contingency' => true]);
            }

            if ($posTerminalId) {
                PosTerminal::where('id', $posTerminalId)->update([
                    'current_user_id' => $userId,
                    'current_session_status' => $isBackup ? 'contingency' : 'open',
                    'last_seen_at' => now(),
                ]);
            }

            try {
                broadcast(new PosTerminalUpdated($locationId, $posTerminalId, $isBackup ? 'contingency_opened' : 'session_opened'));
            } catch (\Throwable) {
            }

            return $session->load(['location', 'terminal', 'parentSession', 'user']);
        });
    }

    public function registerSale(PosSession $session, array $data, int $userId): PosSale
    {
        if (! empty($data['client_uuid'])) {
            $existing = PosSale::with(['location', 'customer', 'items.product', 'items.presentation'])
                ->where('client_uuid', $data['client_uuid'])
                ->first();
            if ($existing) {
                return $existing;
            }
        }

        if ($session->status !== 'open' && empty($data['allow_closed_sync'])) {
            throw new InvalidArgumentException('La caja está cerrada. Abre turno primero.');
        }

        return DB::transaction(function () use ($session, $data, $userId) {
            $tier = $data['price_tier'] ?? 'public';
            $folio = $data['folio'] ?? ('VTA-'.now()->format('Ymd').'-'.Str::upper(Str::random(4)));
            $method = $data['payment_method'] ?? 'cash';

            $sale = PosSale::create([
                'client_uuid' => $data['client_uuid'] ?? null,
                'folio' => $folio,
                'pos_session_id' => $session->id,
                'location_id' => $session->location_id,
                'pos_terminal_id' => $session->pos_terminal_id,
                'user_id' => $userId,
                'customer_id' => $data['customer_id'] ?? null,
                'price_tier' => $tier,
                'payment_method' => $method,
                'total_amount' => 0,
                'cash_amount' => 0,
                'card_amount' => 0,
                'transfer_amount' => 0,
                'tendered_amount' => 0,
                'change_amount' => 0,
                'payment_reference' => $data['payment_reference'] ?? null,
                'card_last4' => $data['card_last4'] ?? null,
                'auth_code' => $data['auth_code'] ?? null,
                'bank_name' => $data['bank_name'] ?? null,
                'transfer_reference' => $data['transfer_reference'] ?? null,
                'payment_verification_status' => 'verified',
                'should_open_drawer' => false,
                'has_stock_discrepancy' => false,
                'status' => 'completed',
                'notes' => $data['notes'] ?? null,
                'sold_at' => $data['sold_at'] ?? now(),
                'synced_at' => now(),
                'sync_source' => $data['sync_source'] ?? 'online',
            ]);

            $total = 0.0;
            $hasDiscrepancy = false;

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

                $movement = $this->inventoryService->applyMovement(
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

                if ($movement->balance_after < 0) {
                    $hasDiscrepancy = true;
                }
            }

            $total = round($total, 2);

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

            // Regla cajón RJ11: solo abre cuando entra/sale efectivo físico
            $shouldOpenDrawer = $cashNet > 0;

            // Transferencias quedan por verificar salvo confirmación explícita
            $verificationStatus = 'verified';
            if ($transferAmt > 0 && empty($data['transfer_verified'])) {
                $verificationStatus = 'pending_verification';
            }

            $reference = $data['payment_reference'] ?? null;
            if (! $reference) {
                $parts = array_filter([
                    $data['auth_code'] ?? null ? "AUT:{$data['auth_code']}" : null,
                    $data['card_last4'] ?? null ? "****{$data['card_last4']}" : null,
                    $data['transfer_reference'] ?? null ? "SPEI:{$data['transfer_reference']}" : null,
                ]);
                $reference = $parts ? implode(' • ', $parts) : null;
            }

            $sale->update([
                'total_amount' => $total,
                'cash_amount' => $cashNet,
                'card_amount' => $cardAmt,
                'transfer_amount' => $transferAmt,
                'tendered_amount' => $tendered,
                'change_amount' => $change,
                'payment_reference' => $reference,
                'payment_verification_status' => $verificationStatus,
                'should_open_drawer' => $shouldOpenDrawer,
                'has_stock_discrepancy' => $hasDiscrepancy,
            ]);

            $newCashTotal = round((float) $session->cash_sales_total + $cashNet, 2);
            $session->increment('sales_count');
            $session->update([
                'cash_sales_total' => $newCashTotal,
                'card_sales_total' => round((float) $session->card_sales_total + $cardAmt, 2),
                'transfer_sales_total' => round((float) $session->transfer_sales_total + $transferAmt, 2),
                'expected_cash_amount' => round((float) $session->opening_amount + $newCashTotal, 2),
            ]);

            try {
                broadcast(new PosTerminalUpdated((int) $session->location_id, $session->pos_terminal_id, 'sale_registered'));
            } catch (\Throwable) {
            }

            return $sale->fresh(['location', 'customer', 'items.product', 'items.presentation']);
        });
    }

    public function closeSession(PosSession $session, float $countedCash, ?string $notes = null, ?string $closedAt = null): PosSession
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
            'closed_at' => $closedAt ?: now(),
        ]);

        if ($session->pos_terminal_id) {
            PosTerminal::where('id', $session->pos_terminal_id)->update([
                'current_session_status' => 'closed',
                'current_user_id' => null,
                'last_seen_at' => now(),
            ]);
        }

        try {
            broadcast(new PosTerminalUpdated((int) $session->location_id, $session->pos_terminal_id, 'session_closed'));
        } catch (\Throwable) {
        }

        return $session->fresh(['location', 'terminal', 'user']);
    }
}
