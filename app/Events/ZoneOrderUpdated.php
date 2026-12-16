<?php

namespace App\Events;

use App\Models\ZoneOrder;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class ZoneOrderUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public array $order;

    public function __construct(ZoneOrder $zoneOrder, public string $action = 'updated')
    {
        $zoneOrder->loadMissing(['customer', 'zone', 'sellerAssignedZone', 'warehouseLocation']);

        $this->order = [
            'id' => $zoneOrder->id,
            'folio' => $zoneOrder->folio,
            'status' => $zoneOrder->status,
            'customer_name' => $zoneOrder->customer?->name,
            'customer_contact' => $zoneOrder->customer?->contact_name,
            'customer_phone' => $zoneOrder->customer?->phone,
            'customer_address' => $zoneOrder->customer?->address,
            'customer_latitude' => $zoneOrder->customer?->latitude !== null ? (float) $zoneOrder->customer->latitude : null,
            'customer_longitude' => $zoneOrder->customer?->longitude !== null ? (float) $zoneOrder->customer->longitude : null,
            'warehouse_name' => $zoneOrder->warehouseLocation?->name,
            'warehouse_latitude' => $zoneOrder->warehouseLocation?->latitude !== null ? (float) $zoneOrder->warehouseLocation->latitude : null,
            'warehouse_longitude' => $zoneOrder->warehouseLocation?->longitude !== null ? (float) $zoneOrder->warehouseLocation->longitude : null,
            'zone_name' => $zoneOrder->zone?->name,
            'seller_assigned_zone_name' => $zoneOrder->sellerAssignedZone?->name,
            'is_cross_zone' => (bool) $zoneOrder->is_cross_zone,
            'cross_zone_reason' => $zoneOrder->cross_zone_reason,
            'driver_name' => $zoneOrder->driver_name,
            'vehicle_snapshot' => $zoneOrder->vehicle_snapshot,
            'total_amount' => (float) $zoneOrder->total_amount,
            'action' => $this->action,
            'updated_at' => now()->format('H:i:s'),
        ];
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('warehouse.fulfillment'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'zone.order.updated';
    }
}
