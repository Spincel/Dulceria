<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductPresentation;
use App\Models\StockTransfer;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class StockTransferService
{
    public function __construct(
        private readonly InventoryService $inventoryService,
    ) {}

    public function createTransfer(array $data, int $userId): StockTransfer
    {
        if ((int) $data['from_location_id'] === (int) $data['to_location_id']) {
            throw new InvalidArgumentException('La ubicación de origen y destino deben ser distintas.');
        }

        return DB::transaction(function () use ($data, $userId) {
            $folio = 'TR-'.now()->format('Ymd').'-'.Str::upper(Str::random(4));
            [$vehicleId, $vehicleSnapshot, $driverName] = $this->resolveVehicleMeta($data);

            $transfer = StockTransfer::create([
                'client_uuid' => $data['client_uuid'] ?? null,
                'folio' => $folio,
                'from_location_id' => $data['from_location_id'],
                'to_location_id' => $data['to_location_id'],
                'vehicle_id' => $vehicleId,
                'driver_name' => $driverName,
                'vehicle_snapshot' => $vehicleSnapshot,
                'requested_by_user_id' => $userId,
                'status' => 'requested',
                'is_partial' => false,
                'request_source' => $data['request_source'] ?? 'online',
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($data['items'] as $row) {
                $product = Product::findOrFail($row['product_id']);
                $presentation = ProductPresentation::where('product_id', $product->id)
                    ->findOrFail($row['presentation_id']);

                $qty = (int) $row['quantity'];
                $factor = $presentation->conversion_factor;

                $transfer->items()->create([
                    'product_id' => $product->id,
                    'presentation_id' => $presentation->id,
                    'quantity_requested' => $qty,
                    'quantity_dispatched' => null,
                    'quantity' => $qty,
                    'factor_used' => $factor,
                    'base_quantity' => $qty * $factor,
                ]);
            }

            if (! empty($data['dispatch_immediately'])) {
                return $this->dispatch($transfer, $userId, $data);
            }

            return $transfer->load(['fromLocation', 'toLocation', 'vehicle', 'items.product', 'items.presentation']);
        });
    }

    public function dispatch(StockTransfer $transfer, int $userId, array $meta = []): StockTransfer
    {
        if ($transfer->status !== 'requested') {
            throw new InvalidArgumentException('Solo se pueden enviar traspasos en estatus Solicitado.');
        }

        return DB::transaction(function () use ($transfer, $userId, $meta) {
            $transfer->load(['items.product', 'items.presentation', 'toLocation']);

            $partialOverrides = collect($meta['dispatched_items'] ?? [])->keyBy('item_id');
            $isPartial = false;

            foreach ($transfer->items as $item) {
                $requested = (int) ($item->quantity_requested ?: $item->quantity);
                $override = $partialOverrides->get($item->id);
                $dispatchQty = $override !== null ? max(0, (int) $override['quantity']) : (int) $item->quantity;

                if ($dispatchQty < $requested) {
                    $isPartial = true;
                }

                $item->update([
                    'quantity_requested' => $requested,
                    'quantity_dispatched' => $dispatchQty,
                    'quantity' => $dispatchQty,
                    'base_quantity' => $dispatchQty * $item->factor_used,
                ]);

                if ($dispatchQty <= 0) {
                    continue;
                }

                $this->inventoryService->applyMovement(
                    locationId: (int) $transfer->from_location_id,
                    product: $item->product,
                    presentation: $item->presentation,
                    presentationQty: $dispatchQty,
                    movementType: 'transfer_out',
                    userId: $userId,
                    unitBaseCost: (float) $item->product->base_cost,
                    referenceType: StockTransfer::class,
                    referenceId: $transfer->id,
                    notes: ($isPartial ? "Envío parcial {$transfer->folio}" : "Envío {$transfer->folio}")." hacia {$transfer->toLocation->name}",
                );
            }

            [$vehicleId, $vehicleSnapshot, $driverName] = $this->resolveVehicleMeta($meta, $transfer);

            $transfer->update([
                'status' => 'in_transit',
                'is_partial' => $isPartial,
                'vehicle_id' => $vehicleId,
                'vehicle_snapshot' => $vehicleSnapshot,
                'driver_name' => $driverName,
                'dispatched_by_user_id' => $userId,
                'dispatched_at' => ! empty($meta['dispatched_at']) ? $meta['dispatched_at'] : now(),
            ]);

            return $transfer->fresh(['fromLocation', 'toLocation', 'vehicle', 'items.product', 'items.presentation']);
        });
    }

    public function receive(StockTransfer $transfer, int $userId): StockTransfer
    {
        if ($transfer->status !== 'in_transit') {
            throw new InvalidArgumentException('Solo se pueden recibir traspasos que estén En Tránsito.');
        }

        return DB::transaction(function () use ($transfer, $userId) {
            $transfer->load(['items.product', 'items.presentation', 'fromLocation']);

            foreach ($transfer->items as $item) {
                if ((int) $item->quantity <= 0) {
                    continue;
                }

                $this->inventoryService->applyMovement(
                    locationId: (int) $transfer->to_location_id,
                    product: $item->product,
                    presentation: $item->presentation,
                    presentationQty: (int) $item->quantity,
                    movementType: 'transfer_in',
                    userId: $userId,
                    unitBaseCost: (float) $item->product->base_cost,
                    referenceType: StockTransfer::class,
                    referenceId: $transfer->id,
                    notes: "Recepción {$transfer->folio} desde {$transfer->fromLocation->name}",
                );
            }

            $transfer->update([
                'status' => 'received',
                'received_by_user_id' => $userId,
                'received_at' => now(),
            ]);

            return $transfer->fresh(['fromLocation', 'toLocation', 'vehicle', 'items.product', 'items.presentation']);
        });
    }

    /**
     * @return array{0: int|null, 1: string|null, 2: string|null}
     */
    private function resolveVehicleMeta(array $data, ?StockTransfer $fallback = null): array
    {
        $vehicleId = ! empty($data['vehicle_id']) ? (int) $data['vehicle_id'] : $fallback?->vehicle_id;
        $vehicleSnapshot = ! empty($data['vehicle_snapshot']) ? trim((string) $data['vehicle_snapshot']) : $fallback?->vehicle_snapshot;
        $driverName = ! empty($data['driver_name']) ? trim((string) $data['driver_name']) : $fallback?->driver_name;

        if ($vehicleId) {
            $vehicle = Vehicle::find($vehicleId);
            if ($vehicle) {
                $modelText = trim(($vehicle->brand ?? '').' '.($vehicle->model ?? ''));
                $vehicleSnapshot = $vehicleSnapshot ?: trim("{$vehicle->name} ({$modelText} • Placas {$vehicle->plate})");
                $driverName = $driverName ?: $vehicle->driver_default;
            }
        }

        return [$vehicleId, $vehicleSnapshot, $driverName];
    }
}
