<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PosTerminalUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public array $payload;

    public function __construct(
        public ?int $locationId = null,
        public ?int $terminalId = null,
        public string $event = 'updated',
    ) {
        $this->payload = [
            'location_id' => $locationId,
            'terminal_id' => $terminalId,
            'event' => $event,
            'updated_at' => now()->toIso8601String(),
        ];
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('pos.monitor'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'terminal.updated';
    }
}
