<?php

namespace App\Http\Controllers;

use App\Events\PosTerminalUpdated;
use App\Models\Location;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\PosTerminal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class PosTerminalController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $scopedLocationId = (! $user->canViewAllLocations() && $user->location_id)
            ? (int) $user->location_id
            : ($request->integer('location_id') ?: null);

        $locations = Location::query()
            ->where('is_active', true)
            ->where('allows_pos', true)
            ->when(! $user->canViewAllLocations() && $user->location_id, fn ($q) => $q->where('id', $user->location_id))
            ->orderBy('name')
            ->get(['id', 'code', 'name']);

        $terminals = PosTerminal::query()
            ->with(['location', 'currentUser'])
            ->when($scopedLocationId, fn ($q) => $q->where('location_id', $scopedLocationId))
            ->orderBy('location_id')
            ->orderBy('is_backup')
            ->orderBy('code')
            ->get()
            ->map(function (PosTerminal $t) {
                $openSession = PosSession::where('pos_terminal_id', $t->id)
                    ->where('status', 'open')
                    ->with(['user', 'parentSession'])
                    ->latest('id')
                    ->first();

                return [
                    'id' => $t->id,
                    'location_id' => $t->location_id,
                    'location_name' => $t->location?->name,
                    'code' => $t->code,
                    'name' => $t->name,
                    'device_type' => $t->device_type,
                    'is_backup' => (bool) $t->is_backup,
                    'is_active' => (bool) $t->is_active,
                    'connection_status' => $t->connectionStatus(),
                    'pending_sync_count' => (int) $t->pending_sync_count,
                    'last_seen_at' => $t->last_seen_at?->format('d/m/Y H:i:s'),
                    'last_seen_human' => $t->last_seen_at?->diffForHumans(),
                    'last_synced_at' => $t->last_synced_at?->format('d/m/Y H:i'),
                    'current_user_name' => $openSession?->user?->name ?? $t->currentUser?->name,
                    'current_session_status' => $t->current_session_status,
                    'open_session' => $openSession ? [
                        'id' => $openSession->id,
                        'session_mode' => $openSession->session_mode,
                        'is_contingency' => (bool) $openSession->is_contingency,
                        'parent_session_id' => $openSession->parent_session_id,
                        'sales_count' => $openSession->sales_count,
                        'expected_cash_amount' => (float) $openSession->expected_cash_amount,
                        'card_sales_total' => (float) $openSession->card_sales_total,
                        'transfer_sales_total' => (float) $openSession->transfer_sales_total,
                        'opened_at' => $openSession->opened_at?->format('d/m/Y H:i'),
                    ] : null,
                ];
            });

        $pendingTransfers = PosSale::query()
            ->with(['location', 'terminal', 'customer'])
            ->where('payment_verification_status', 'pending_verification')
            ->when($scopedLocationId, fn ($q) => $q->where('location_id', $scopedLocationId))
            ->latest('sold_at')
            ->limit(25)
            ->get()
            ->map(fn (PosSale $s) => [
                'id' => $s->id,
                'folio' => $s->folio,
                'location_name' => $s->location?->name,
                'terminal_name' => $s->terminal?->name,
                'customer_name' => $s->customer?->name ?? 'Público en General',
                'transfer_amount' => (float) $s->transfer_amount,
                'total_amount' => (float) $s->total_amount,
                'bank_name' => $s->bank_name,
                'transfer_reference' => $s->transfer_reference ?: $s->payment_reference,
                'sold_at' => $s->sold_at?->format('d/m/Y H:i'),
            ]);

        $discrepancies = PosSale::query()
            ->with(['location', 'terminal'])
            ->where('has_stock_discrepancy', true)
            ->when($scopedLocationId, fn ($q) => $q->where('location_id', $scopedLocationId))
            ->latest('sold_at')
            ->limit(15)
            ->get()
            ->map(fn (PosSale $s) => [
                'id' => $s->id,
                'folio' => $s->folio,
                'location_name' => $s->location?->name,
                'terminal_name' => $s->terminal?->name,
                'total_amount' => (float) $s->total_amount,
                'sync_source' => $s->sync_source,
                'sold_at' => $s->sold_at?->format('d/m/Y H:i'),
            ]);

        return Inertia::render('PosTerminals/Index', [
            'locations' => $locations,
            'selectedLocationId' => $scopedLocationId,
            'terminals' => $terminals,
            'pendingTransfers' => $pendingTransfers,
            'discrepancies' => $discrepancies,
            'summary' => [
                'online' => $terminals->where('connection_status', 'online')->count(),
                'syncing' => $terminals->where('connection_status', 'syncing')->count(),
                'offline' => $terminals->where('connection_status', 'offline')->count(),
                'contingency' => $terminals->where('current_session_status', 'contingency')->count(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'location_id' => ['required', 'exists:locations,id'],
            'code' => ['required', 'string', 'max:30', 'unique:pos_terminals,code'],
            'name' => ['required', 'string', 'max:80'],
            'device_type' => ['required', 'in:pc,tablet,mobile'],
            'is_backup' => ['nullable', 'boolean'],
        ]);

        PosTerminal::create([
            'location_id' => $validated['location_id'],
            'code' => strtoupper(trim($validated['code'])),
            'name' => trim($validated['name']),
            'device_type' => $validated['device_type'],
            'is_backup' => (bool) ($validated['is_backup'] ?? false),
            'is_active' => true,
        ]);

        return back()->with('success', 'Terminal registrada correctamente.');
    }

    public function update(Request $request, PosTerminal $terminal): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'device_type' => ['required', 'in:pc,tablet,mobile'],
            'is_backup' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
        ]);

        $terminal->update($validated);

        return back()->with('success', "Terminal {$terminal->name} actualizada.");
    }

    public function verifyTransfer(Request $request, PosSale $sale): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'in:verified,rejected'],
        ]);

        $sale->update([
            'payment_verification_status' => $validated['status'],
            'verified_by_user_id' => $request->user()->id,
            'verified_at' => now(),
        ]);

        $label = $validated['status'] === 'verified' ? 'verificada' : 'marcada como rechazada';

        return back()->with('success', "Transferencia de {$sale->folio} {$label}.");
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pos_terminal_id' => ['required', 'exists:pos_terminals,id'],
            'pending_sync_count' => ['nullable', 'integer', 'min:0'],
            'device_uuid' => ['nullable', 'uuid'],
            'app_version' => ['nullable', 'string', 'max:40'],
            'closing' => ['nullable', 'boolean'],
        ]);

        $terminal = PosTerminal::findOrFail($validated['pos_terminal_id']);
        $isClosing = (bool) ($validated['closing'] ?? false);

        $updates = [
            // Si la pestaña/ventana reporta cierre, marcar como desconectada al instante
            'last_seen_at' => $isClosing ? now()->subMinutes(3) : now(),
            'pending_sync_count' => (int) ($validated['pending_sync_count'] ?? 0),
            'current_user_id' => $request->user()?->id ?? $terminal->current_user_id,
        ];

        if (! empty($validated['app_version'])) {
            $updates['app_version'] = $validated['app_version'];
        }
        if (! empty($validated['device_uuid']) && ! $terminal->device_uuid) {
            $updates['device_uuid'] = $validated['device_uuid'];
        }

        $terminal->update($updates);

        try {
            broadcast(new PosTerminalUpdated(
                $terminal->location_id,
                $terminal->id,
                $isClosing ? 'window_closed' : 'heartbeat'
            ));
        } catch (\Throwable) {
            // No bloquear el latido si Reverb no está disponible
        }

        return response()->json([
            'ok' => true,
            'server_time' => now()->toIso8601String(),
            'connection_status' => $terminal->fresh()->connectionStatus(),
        ]);
    }

    public function bindDevice(Request $request, PosTerminal $terminal): RedirectResponse
    {
        $user = $request->user();
        if (! $user->hasAnyRole(['admin', 'gerente_general', 'gerente_sucursal'])) {
            abort(403, 'Solo Admin o Gerente puede vincular equipos a una caja.');
        }

        $validated = $request->validate([
            'device_uuid' => ['required', 'uuid'],
        ]);

        // Si otro terminal tenía este mismo UUID, liberarlo primero
        PosTerminal::where('device_uuid', $validated['device_uuid'])
            ->where('id', '!=', $terminal->id)
            ->update(['device_uuid' => null]);

        $terminal->update([
            'device_uuid' => $validated['device_uuid'],
            'last_seen_at' => now(),
        ]);

        $cookie = cookie('dulceria_device_uuid', $validated['device_uuid'], 60 * 24 * 365 * 5, '/', null, false, false);

        return redirect()
            ->route('pos.index', ['location_id' => $terminal->location_id, 'terminal_id' => $terminal->id])
            ->withCookie($cookie)
            ->with('success', "Este equipo quedó vinculado permanentemente a {$terminal->name} ({$terminal->code}).");
    }

    public function unbindDevice(Request $request, PosTerminal $terminal): RedirectResponse
    {
        $user = $request->user();
        if (! $user->hasAnyRole(['admin', 'gerente_general', 'gerente_sucursal'])) {
            abort(403, 'Solo Admin o Gerente puede desvincular equipos.');
        }

        $terminal->update(['device_uuid' => null]);

        return back()
            ->withCookie(cookie()->forget('dulceria_device_uuid'))
            ->with('success', "Equipo desvinculado de {$terminal->name}.");
    }
}
