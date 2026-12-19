<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\User;
use App\Models\Zone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\Models\Role;

class UserController extends Controller
{
    public const ROLE_LABELS = [
        'admin' => 'Admin del Sistema (Soporte / IT)',
        'gerente_general' => 'Gerente General (Matriz / Dirección)',
        'gerente_sucursal' => 'Gerente / Encargado Sucursal',
        'estadisticas_pedidos' => 'Estadísticas y Pedidos (Matriz)',
        'compras' => 'Compras (Legado)',
        'almacen_jefe' => 'Jefe de Almacén',
        'surtidor' => 'Surtidor',
        'cajero' => 'Cajero(a) (POS)',
        'vendedor_zona' => 'Vendedor de Zona',
        'repartidor' => 'Repartidor',
    ];

    public function index(Request $request): Response
    {
        /** @var User $actor */
        $actor = $request->user();
        $assignable = $actor->assignableRoles();

        $users = User::query()
            ->with(['roles', 'location', 'assignedZone'])
            ->when(! $actor->isAdmin(), fn ($q) => $q->whereDoesntHave('roles', fn ($r) => $r->where('name', 'admin')))
            ->orderBy('name')
            ->get()
            ->map(function (User $u) use ($actor) {
                $role = $u->roles->first()?->name ?? 'cajero';

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'email' => $u->email,
                    'role' => $role,
                    'role_label' => self::ROLE_LABELS[$role] ?? $role,
                    'location_id' => $u->location_id,
                    'location_name' => $u->location?->name,
                    'assigned_zone_id' => $u->assigned_zone_id,
                    'assigned_zone_name' => $u->assignedZone?->name,
                    'is_active' => (bool) $u->is_active,
                    'has_offline_pin' => ! empty($u->offline_pin_hash),
                    'last_login_at' => $u->last_login_at?->format('d/m/Y H:i'),
                    'can_edit' => $actor->isAdmin() || ! $u->isAdmin(),
                ];
            });

        $roles = Role::query()
            ->whereIn('name', $assignable)
            ->orderBy('name')
            ->get(['name'])
            ->map(fn (Role $r) => [
                'name' => $r->name,
                'label' => self::ROLE_LABELS[$r->name] ?? $r->name,
            ]);

        return Inertia::render('Users/Index', [
            'users' => $users,
            'roles' => $roles,
            'locations' => Location::where('is_active', true)->orderByDesc('is_central_warehouse')->orderBy('name')->get(['id', 'code', 'name', 'type']),
            'zones' => Zone::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $assignable = $actor->assignableRoles();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'password' => ['required', 'string', 'min:6'],
            'role' => ['required', 'string', 'exists:roles,name'],
            'location_id' => ['nullable', 'exists:locations,id'],
            'assigned_zone_id' => ['nullable', 'exists:zones,id'],
            'offline_pin' => ['nullable', 'regex:/^\d{4,6}$/'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        if (! in_array($validated['role'], $assignable, true)) {
            abort(403, 'No tienes permiso para asignar el rol '.$validated['role'].'.');
        }

        $user = new User([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'password' => Hash::make($validated['password']),
            'location_id' => $validated['location_id'] ?? null,
            'assigned_zone_id' => $validated['assigned_zone_id'] ?? null,
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        if (! empty($validated['offline_pin'])) {
            $user->setOfflinePin($validated['offline_pin']);
        }

        $user->save();
        $user->syncRoles([$validated['role']]);

        $label = self::ROLE_LABELS[$validated['role']] ?? $validated['role'];

        return back()->with('success', "Usuario {$user->name} creado con rol {$label}.");
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $assignable = $actor->assignableRoles();

        if (! $actor->isAdmin() && $user->isAdmin()) {
            abort(403, 'Solo el Admin del Sistema puede modificar cuentas de administrador.');
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => ['nullable', 'string', 'min:6'],
            'role' => ['required', 'string', 'exists:roles,name'],
            'location_id' => ['nullable', 'exists:locations,id'],
            'assigned_zone_id' => ['nullable', 'exists:zones,id'],
            'offline_pin' => ['nullable', 'regex:/^\d{4,6}$/'],
            'is_active' => ['required', 'boolean'],
        ]);

        if (! in_array($validated['role'], $assignable, true)) {
            abort(403, 'No tienes permiso para asignar el rol '.$validated['role'].'.');
        }

        $user->fill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'location_id' => $validated['location_id'] ?? null,
            'assigned_zone_id' => $validated['assigned_zone_id'] ?? null,
            'is_active' => (bool) $validated['is_active'],
        ]);

        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }

        if (! empty($validated['offline_pin'])) {
            $user->setOfflinePin($validated['offline_pin']);
        }

        $user->save();
        $user->syncRoles([$validated['role']]);

        return back()->with('success', "Usuario {$user->name} actualizado correctamente.");
    }

    public function updateOwnPin(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'offline_pin' => ['required', 'regex:/^\d{4,6}$/'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $user->setOfflinePin($validated['offline_pin']);
        $user->save();

        return back()->with('success', 'Tu PIN offline ha sido actualizado.');
    }
}
