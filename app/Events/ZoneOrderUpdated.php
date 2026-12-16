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
        $zoneOrder->loadMissing(['customer', 'zone']);

        $this->order = [
            'id' => $zoneOrder->id,
            'folio' => $zoneOrder->folio,
            'status' => $zoneOrder->status,
            'customer_name' => $zoneOrder->customer?->name,
            'zone_name' => $zoneOrder->zone?->name,
            'total_amount' => (float) $zoneOrder->total_amount,
            'action' => $this->action,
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
