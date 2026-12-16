<?php

namespace App\Services;

use App\Events\ZoneOrderUpdated;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\ProductPresentation;
use App\Models\Vehicle;
use App\Models\ZoneOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ZoneOrderService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
    ) {}

    /**
     * Crea o sincroniza un pedido de vendedor de zona de forma idempotente (vía client_uuid).
     *
     * @return array{order: ZoneOrder, created: bool, warnings: array<int, string>}
     */
    public function createOrSyncOrder(array $data, int $userId): array
    {
        $existing = ZoneOrder::query()
            ->with(['customer', 'zone', 'items.product', 'items.presentation', 'payments'])
            ->where('client_uuid', $data['client_uuid'])
            ->first();

        if ($existing) {
            return [
                'order' => $existing,
                'created' => false,
                'warnings' => [],
            ];
        }

        $warnings = [];

        $order = DB::transaction(function () use ($data, $userId, &$warnings) {
            $customer = Customer::findOrFail($data['customer_id']);
            $warehouseId = ! empty($data['warehouse_location_id'])
                ? (int) $data['warehouse_location_id']
                : (int) (Location::where('is_central_warehouse', true)->value('id') ?? Location::value('id'));

            $folio = 'PED-'.now()->format('Ymd').'-'.Str::upper(Str::random(4));
            $sellerAssignedZoneId = ! empty($data['seller_assigned_zone_id'])
                ? (int) $data['seller_assigned_zone_id']
                : null;
            $isCrossZone = (bool) ($data['is_cross_zone'] ?? false);
            if ($sellerAssignedZoneId && $customer->zone_id && $sellerAssignedZoneId !== (int) $customer->zone_id) {
                $isCrossZone = true;
            }

            $order = ZoneOrder::create([
                'folio' => $folio,
                'client_uuid' => $data['client_uuid'],
                'customer_id' => $customer->id,
                'zone_id' => $data['zone_id'] ?? $customer->zone_id,
                'seller_assigned_zone_id' => $sellerAssignedZoneId,
                'is_cross_zone' => $isCrossZone,
                'cross_zone_reason' => $isCrossZone ? ($data['cross_zone_reason'] ?? 'Cobertura de otra zona') : null,
                'warehouse_location_id' => $warehouseId,
                'seller_user_id' => $userId,
                'status' => 'confirmed',
                'payment_terms' => $data['payment_terms'] ?? 'cash',
                'payment_status' => 'pending',
                'total_amount' => 0,
                'paid_amount' => 0,
                'balance_due' => 0,
                'inventory_reserved' => true,
                'inventory_deducted' => false,
                'notes' => $data['notes'] ?? null,
                'ordered_at' => ! empty($data['ordered_at']) ? $data['ordered_at'] : now(),
                'synced_at' => now(),
            ]);

            $total = 0;

            foreach ($data['items'] as $row) {
                $product = Product::findOrFail($row['product_id']);
                $presentation = ProductPresentation::where('product_id', $product->id)
                    ->findOrFail($row['presentation_id']);

                $qty = (int) $row['quantity'];
                $factor = $presentation->conversion_factor;
                $baseQty = $qty * $factor;

                $unitPrice = isset($row['unit_price'])
                    ? (float) $row['unit_price']
                    : $this->resolvePriceForCustomer($presentation, $customer->price_tier);

                $subtotal = round($qty * $unitPrice, 2);
                $total += $subtotal;

                $stock = InventoryStock::where('location_id', $warehouseId)
                    ->where('product_id', $product->id)
                    ->first();
                $available = $stock ? $stock->available_quantity : 0;

                if ($available < $baseQty) {
                    $warnings[] = "{$product->name}: pedido offline ({$baseQty} {$product->base_unit_name}) supera disponible actual ({$available}). Revisar en surtido.";
                }

                $order->items()->create([
                    'product_id' => $product->id,
                    'presentation_id' => $presentation->id,
                    'quantity_ordered' => $qty,
                    'quantity_picked' => 0,
                    'factor_used' => $factor,
                    'base_quantity_ordered' => $baseQty,
                    'base_quantity_picked' => 0,
                    'unit_price' => $unitPrice,
                    'subtotal' => $subtotal,
                    'is_picked' => false,
                ]);

                $this->inventoryService->reserveStock($warehouseId, $product, $baseQty);
            }

            $total = round($total, 2);
            $order->update([
                'total_amount' => $total,
                'balance_due' => $total,
            ]);

            if (! empty($data['initial_payment']) && (float) $data['initial_payment'] > 0) {
                $this->recordPayment($order, [
                    'client_uuid' => $data['payment_uuid'] ?? null,
                    'amount' => (float) $data['initial_payment'],
                    'method' => $data['payment_method'] ?? ($data['payment_terms'] === 'transfer' ? 'transfer' : 'cash'),
                    'reference' => $data['payment_reference'] ?? null,
                    'notes' => 'Anticipo / pago al levantar pedido',
                    'paid_at' => $data['ordered_at'] ?? now(),
                ], $userId, false);
            } else {
                $this->recalculateCustomerBalance($customer);
            }

            return $order->fresh(['customer', 'zone', 'sellerAssignedZone', 'warehouseLocation', 'items.product', 'items.presentation', 'payments']);
        });

        $this->broadcastOrderEvent($order, 'created');

        return [
            'order' => $order,
            'created' => true,
            'warnings' => $warnings,
        ];
    }

    public function startPicking(ZoneOrder $order, int $userId): ZoneOrder
    {
        if (! in_array($order->status, ['confirmed', 'picking'], true)) {
            throw new InvalidArgumentException('Este pedido ya no está pendiente de surtido.');
        }

        if ($order->status === 'confirmed') {
            $order->update([
                'status' => 'picking',
                'picker_user_id' => $userId,
                'picking_started_at' => now(),
            ]);
            $this->broadcastOrderEvent($order->fresh(), 'picking');
        }

        return $order->fresh(['customer', 'zone', 'sellerAssignedZone', 'warehouseLocation', 'items.product', 'items.presentation']);
    }

    /**
     * Completa el surtido en Almacén General, libera el apartado y descuenta físico en Kardex.
     *
     * @param  array<int, array{id: int, quantity_picked: int}>  $pickedItems
     */
    public function completePicking(ZoneOrder $order, int $userId, array $pickedItems = []): ZoneOrder
    {
        if (! in_array($order->status, ['confirmed', 'picking'], true)) {
            throw new InvalidArgumentException('Solo se pueden surtir pedidos Confirmados o En Surtido.');
        }

        $updated = DB::transaction(function () use ($order, $userId, $pickedItems) {
            $order->load(['items.product', 'items.presentation', 'customer']);
            $byId = collect($pickedItems)->keyBy('id');
            $newTotal = 0;

            foreach ($order->items as $item) {
                $pickedQty = $byId->has($item->id)
                    ? max(0, (int) $byId->get($item->id)['quantity_picked'])
                    : (int) $item->quantity_ordered;

                $pickedBaseQty = $pickedQty * $item->factor_used;
                $subtotal = round($pickedQty * (float) $item->unit_price, 2);
                $newTotal += $subtotal;

                $item->update([
                    'quantity_picked' => $pickedQty,
                    'base_quantity_picked' => $pickedBaseQty,
                    'subtotal' => $subtotal,
                    'is_picked' => $pickedQty > 0,
                ]);

                if ($order->inventory_reserved) {
                    $this->inventoryService->releaseReservedStock(
                        (int) $order->warehouse_location_id,
                        (int) $item->product_id,
                        (int) $item->base_quantity_ordered
                    );
                }

                if ($pickedQty > 0 && ! $order->inventory_deducted) {
                    $this->inventoryService->applyMovement(
                        locationId: (int) $order->warehouse_location_id,
                        product: $item->product,
                        presentation: $item->presentation,
                        presentationQty: $pickedQty,
                        movementType: 'sale',
                        userId: $userId,
                        unitBaseCost: (float) $item->product->base_cost,
                        referenceType: ZoneOrder::class,
                        referenceId: $order->id,
                        notes: "Surtido pedido zona {$order->folio} ({$order->customer->name})",
                        allowNegative: true,
                    );
                }
            }

            $newTotal = round($newTotal, 2);
            $paid = (float) $order->paid_amount;
            $balance = max(0, round($newTotal - $paid, 2));
            $paymentStatus = $balance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'pending');

            $order->update([
                'status' => 'ready_for_route',
                'picker_user_id' => $order->picker_user_id ?? $userId,
                'picking_started_at' => $order->picking_started_at ?? now(),
                'ready_at' => now(),
                'inventory_reserved' => false,
                'inventory_deducted' => true,
                'total_amount' => $newTotal,
                'balance_due' => $balance,
                'payment_status' => $paymentStatus,
            ]);

            $this->recalculateCustomerBalance($order->customer);

            return $order->fresh(['customer', 'zone', 'sellerAssignedZone', 'warehouseLocation', 'items.product', 'items.presentation']);
        });

        $this->broadcastOrderEvent($updated, 'ready_for_route');

        return $updated;
    }

    public function dispatchToRoute(ZoneOrder $order, array $meta, int $userId): ZoneOrder
    {
        if (! in_array($order->status, ['ready_for_route', 'confirmed', 'picking'], true)) {
            throw new InvalidArgumentException('El pedido no está listo para salir a ruta.');
        }

        if (in_array($order->status, ['confirmed', 'picking'], true)) {
            $order = $this->completePicking($order, $userId);
        }

        $vehicleId = ! empty($meta['vehicle_id']) ? (int) $meta['vehicle_id'] : $order->vehicle_id;
        $vehicleSnapshot = ! empty($meta['vehicle_snapshot']) ? trim((string) $meta['vehicle_snapshot']) : $order->vehicle_snapshot;
        $driverName = ! empty($meta['driver_name']) ? trim((string) $meta['driver_name']) : $order->driver_name;

        if ($vehicleId) {
            $vehicle = Vehicle::find($vehicleId);
            if ($vehicle) {
                $modelText = trim(($vehicle->brand ?? '').' '.($vehicle->model ?? ''));
                $vehicleSnapshot = $vehicleSnapshot ?: trim("{$vehicle->name} ({$modelText} • Placas {$vehicle->plate})");
                $driverName = $driverName ?: $vehicle->driver_default;
            }
        }

        $order->update([
            'status' => 'in_delivery',
            'vehicle_id' => $vehicleId,
            'vehicle_snapshot' => $vehicleSnapshot,
            'driver_name' => $driverName,
            'dispatched_at' => ! empty($meta['dispatched_at']) ? $meta['dispatched_at'] : now(),
        ]);

        $fresh = $order->fresh(['customer', 'zone', 'vehicle', 'items.product', 'items.presentation']);
        $this->broadcastOrderEvent($fresh, 'in_delivery');

        return $fresh;
    }

    public function markDelivered(ZoneOrder $order, array $data, int $userId): ZoneOrder
    {
        if (! in_array($order->status, ['in_delivery', 'ready_for_route'], true)) {
            throw new InvalidArgumentException('El pedido debe estar En Ruta o Listo para entregarse.');
        }

        $updated = DB::transaction(function () use ($order, $data, $userId) {
            $order->update([
                'status' => 'delivered',
                'received_by_name' => $data['received_by_name'],
                'delivery_signature' => $data['delivery_signature'] ?? null,
                'delivered_at' => now(),
            ]);

            if (! empty($data['payment_amount']) && (float) $data['payment_amount'] > 0) {
                $this->recordPayment($order, [
                    'amount' => (float) $data['payment_amount'],
                    'method' => $data['payment_method'] ?? 'cash',
                    'reference' => $data['payment_reference'] ?? null,
                    'notes' => 'Cobro contra entrega',
                    'paid_at' => now(),
                ], $userId, false);
            }

            return $order->fresh(['customer', 'zone', 'sellerAssignedZone', 'warehouseLocation', 'items.product', 'items.presentation', 'payments']);
        });

        $this->broadcastOrderEvent($updated, 'delivered');

        return $updated;
    }

    public function recordPayment(ZoneOrder $order, array $data, int $userId, bool $broadcast = true): OrderPayment
    {
        if (! empty($data['client_uuid'])) {
            $existing = OrderPayment::where('client_uuid', $data['client_uuid'])->first();
            if ($existing) {
                return $existing;
            }
        }

        $amount = round((float) $data['amount'], 2);
        if ($amount <= 0) {
            throw new InvalidArgumentException('El monto del pago debe ser mayor a cero.');
        }

        $payment = DB::transaction(function () use ($order, $data, $userId, $amount) {
            $order->load('customer');

            $payment = OrderPayment::create([
                'client_uuid' => $data['client_uuid'] ?? null,
                'zone_order_id' => $order->id,
                'customer_id' => $order->customer_id,
                'user_id' => $userId,
                'method' => $data['method'] ?? 'cash',
                'amount' => $amount,
                'reference' => $data['reference'] ?? null,
                'notes' => $data['notes'] ?? null,
                'paid_at' => ! empty($data['paid_at']) ? $data['paid_at'] : now(),
            ]);

            $totalPaid = (float) $order->payments()->sum('amount');
            $totalAmount = (float) $order->total_amount;
            $balanceDue = max(0, round($totalAmount - $totalPaid, 2));
            $paymentStatus = $balanceDue <= 0 ? 'paid' : ($totalPaid > 0 ? 'partial' : 'pending');

            $order->update([
                'paid_amount' => round($totalPaid, 2),
                'balance_due' => $balanceDue,
                'payment_status' => $paymentStatus,
            ]);

            $this->recalculateCustomerBalance($order->customer);

            return $payment;
        });

        if ($broadcast) {
            $this->broadcastOrderEvent($order->fresh(), 'payment');
        }

        return $payment;
    }

    public function cancelOrder(ZoneOrder $order, int $userId): ZoneOrder
    {
        if (in_array($order->status, ['delivered', 'cancelled'], true)) {
            throw new InvalidArgumentException('No se puede cancelar un pedido ya entregado o cancelado.');
        }

        $cancelled = DB::transaction(function () use ($order, $userId) {
            $order->load(['items.product', 'items.presentation', 'customer']);

            if ($order->inventory_reserved && ! $order->inventory_deducted) {
                foreach ($order->items as $item) {
                    $this->inventoryService->releaseReservedStock(
                        (int) $order->warehouse_location_id,
                        (int) $item->product_id,
                        (int) $item->base_quantity_ordered
                    );
                }
            } elseif ($order->inventory_deducted) {
                foreach ($order->items as $item) {
                    if ($item->quantity_picked > 0) {
                        $this->inventoryService->applyMovement(
                            locationId: (int) $order->warehouse_location_id,
                            product: $item->product,
                            presentation: $item->presentation,
                            presentationQty: (int) $item->quantity_picked,
                            movementType: 'adjustment_in',
                            userId: $userId,
                            unitBaseCost: (float) $item->product->base_cost,
                            referenceType: ZoneOrder::class,
                            referenceId: $order->id,
                            notes: "Devolución por cancelación pedido {$order->folio}",
                        );
                    }
                }
            }

            $order->update([
                'status' => 'cancelled',
                'inventory_reserved' => false,
                'balance_due' => 0,
            ]);

            $this->recalculateCustomerBalance($order->customer);

            return $order->fresh(['customer', 'zone']);
        });

        $this->broadcastOrderEvent($cancelled, 'cancelled');

        return $cancelled;
    }

    private function resolvePriceForCustomer(ProductPresentation $presentation, string $tier): float
    {
        return match ($tier) {
            'wholesale' => (float) $presentation->price_wholesale,
            'public' => (float) $presentation->price_public,
            default => (float) $presentation->price_zone,
        };
    }

    private function recalculateCustomerBalance(Customer $customer): void
    {
        $balance = (float) ZoneOrder::query()
            ->where('customer_id', $customer->id)
            ->where('status', '!=', 'cancelled')
            ->sum('balance_due');

        $customer->update(['current_balance' => round($balance, 2)]);
    }

    private function broadcastOrderEvent(ZoneOrder $order, string $action): void
    {
        try {
            broadcast(new ZoneOrderUpdated($order, $action));
        } catch (\Throwable) {
            // No bloquear transacción si Reverb no está disponible en tests/local sin daemon
        }
    }
}
