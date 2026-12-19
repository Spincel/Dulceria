<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable([
    'name',
    'email',
    'password',
    'offline_pin_hash',
    'offline_pin_salt',
    'offline_pin_verifier',
    'location_id',
    'assigned_zone_id',
    'is_active',
    'last_login_at',
])]
#[Hidden(['password', 'remember_token', 'offline_pin_hash', 'offline_pin_verifier'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function assignedZone(): BelongsTo
    {
        return $this->belongsTo(Zone::class, 'assigned_zone_id');
    }

    public function isAdmin(): bool
    {
        return $this->hasRole('admin');
    }

    public function isGeneralManager(): bool
    {
        return $this->hasRole('gerente_general');
    }

    public function isBranchManager(): bool
    {
        return $this->hasRole('gerente_sucursal');
    }

    public function isStatsAndOrders(): bool
    {
        return $this->hasAnyRole(['estadisticas_pedidos', 'compras']);
    }

    public function canManageUsers(): bool
    {
        return $this->hasAnyRole(['admin', 'gerente_general']);
    }

    public function canManageLocations(): bool
    {
        return $this->hasAnyRole(['admin', 'gerente_general']);
    }

    public function canSupervise(): bool
    {
        return $this->hasAnyRole(['admin', 'gerente_general', 'gerente_sucursal', 'estadisticas_pedidos', 'compras']);
    }

    public function canViewAllLocations(): bool
    {
        return $this->hasAnyRole(['admin', 'gerente_general', 'estadisticas_pedidos', 'compras', 'almacen_jefe', 'surtidor']);
    }

    public function primaryRole(): string
    {
        return $this->roles->first()?->name ?? 'cajero';
    }

    /**
     * Roles que este usuario tiene permitido asignar al crear o editar cuentas.
     * - Admin del sistema: todos.
     * - Gerente General: todos excepto `admin`.
     *
     * @return array<int, string>
     */
    public function assignableRoles(): array
    {
        if ($this->isAdmin()) {
            return [
                'admin',
                'gerente_general',
                'gerente_sucursal',
                'estadisticas_pedidos',
                'compras',
                'almacen_jefe',
                'surtidor',
                'cajero',
                'vendedor_zona',
                'repartidor',
            ];
        }

        if ($this->isGeneralManager()) {
            return [
                'gerente_sucursal',
                'estadisticas_pedidos',
                'compras',
                'almacen_jefe',
                'surtidor',
                'cajero',
                'vendedor_zona',
                'repartidor',
            ];
        }

        return [];
    }

    public function setOfflinePin(string $pin): void
    {
        $clean = trim($pin);
        $salt = Str::random(32);

        $this->offline_pin_hash = Hash::make($clean);
        $this->offline_pin_salt = $salt;
        // Verificador SHA-256 compatible con WebCrypto para desbloqueo local sin internet
        $this->offline_pin_verifier = hash('sha256', "{$salt}:{$clean}");
    }

    public function verifyOfflinePin(string $pin): bool
    {
        if (! $this->offline_pin_hash) {
            return false;
        }

        return Hash::check(trim($pin), $this->offline_pin_hash);
    }

    /**
     * Representación segura para Inertia / API.
     *
     * @return array<string, mixed>
     */
    public function toAuthArray(bool $includeOfflineVerifier = false): array
    {
        $roles = $this->getRoleNames()->values()->all();
        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $roles[0] ?? 'cajero',
            'roles' => $roles,
            'location_id' => $this->location_id,
            'location_name' => $this->location?->name,
            'location_code' => $this->location?->code,
            'assigned_zone_id' => $this->assigned_zone_id,
            'assigned_zone_name' => $this->assignedZone?->name,
            'is_active' => (bool) $this->is_active,
            'has_offline_pin' => ! empty($this->offline_pin_hash),
            'can_view_all_locations' => $this->canViewAllLocations(),
            'can_manage_users' => $this->canManageUsers(),
            'can_manage_locations' => $this->canManageLocations(),
            'can_supervise' => $this->canSupervise(),
            'is_admin' => $this->isAdmin(),
            'is_general_manager' => $this->isGeneralManager(),
            'is_branch_manager' => $this->isBranchManager(),
            'is_stats_and_orders' => $this->isStatsAndOrders(),
            'assignable_roles' => $this->assignableRoles(),
        ];

        if ($includeOfflineVerifier && $this->offline_pin_salt && $this->offline_pin_verifier) {
            $data['offline_pin_salt'] = $this->offline_pin_salt;
            $data['offline_pin_verifier'] = $this->offline_pin_verifier;
        }

        return $data;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }
}
