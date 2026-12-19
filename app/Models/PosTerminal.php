<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PosTerminal extends Model
{
    protected $fillable = [
        'location_id',
        'code',
        'name',
        'device_type',
        'device_uuid',
        'is_backup',
        'last_seen_at',
        'last_synced_at',
        'pending_sync_count',
        'current_user_id',
        'current_session_status',
        'app_version',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_backup' => 'boolean',
            'is_active' => 'boolean',
            'last_seen_at' => 'datetime',
            'last_synced_at' => 'datetime',
        ];
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function currentUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'current_user_id');
    }

    public function sessions(): HasMany
    {
        return $this->hasMany(PosSession::class);
    }

    public function connectionStatus(): string
    {
        if (! $this->last_seen_at || $this->last_seen_at->lt(now()->subMinutes(2))) {
            return 'offline';
        }

        if ($this->pending_sync_count > 0) {
            return 'syncing';
        }

        return 'online';
    }
}
