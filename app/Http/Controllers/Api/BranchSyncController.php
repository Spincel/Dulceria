<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Services\PosService;
use App\Services\StockTransferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BranchSyncController extends Controller
{
    /**
     * Descarga snapshot completo para operación offline en POS de sucursal o consulta gerencial.
     */
    public function bootstrap(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['roles', 'location', 'assignedZone']);
        $locationId = $request->integer('location_id')
            ?: ($user->location_id ?: Location::where('allows_pos', true)->value('id'));

        $location = $locationId ? Location::find($locationId) : null;

        $stocks = $locationId
            ? InventoryStock::where('location_id', $locationId)->get()->keyBy('product_id')
            : collect();

        $products = Product::query()
            ->with(['category', 'presentations'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function (Product $p) use ($stocks) {
                $stock = $stocks->get($p->id);

                return [
                    'id' => $p->id,
                    'sku' => $p->sku,
                    'name' => $p->name,
                    'brand' => $p->brand,
                    'category_id' => $p->category_id,
                    'category_name' => $p->category?->name,
                    'base_unit_name' => $p->base_unit_name,
                    'available_base_stock' => $stock ? $stock->available_quantity : 0,
                    'aisle_location' => $stock?->aisle_location,
                    'min_stock' => $stock ? (int) $stock->min_stock : 0,
                    'max_stock' => $stock ? (int) $stock->max_stock : 0,
                    'updated_at' => $p->updated_at?->toIso8601String(),
                    'presentations' => $p->presentations->where('is_active', true)->map(fn ($pr) => [
                        'id' => $pr->id,
                        'name' => $pr->name,
                        'barcode' => $pr->barcode,
                        'conversion_factor' => $pr->conversion_factor,
                        'price_public' => (float) $pr->price_public,
                        'price_wholesale' => (float) $pr->price_wholesale,
                        'price_zone' => (float) $pr->price_zone,
                        'promo_active' => (bool) $pr->promo_active,
                        'promo_badge' => $pr->promo_badge,
                        'promo_message' => $pr->promo_message,
                    ])->values(),
                ];
            });

        $terminals = $locationId
            ? PosTerminal::where('location_id', $locationId)->where('is_active', true)->orderBy('is_backup')->orderBy('code')->get(['id', 'location_id', 'code', 'name', 'device_type', 'is_backup'])
            : collect();

        $incomingTransfers = $locationId
            ? StockTransfer::where('to_location_id', $locationId)
                ->whereIn('status', ['requested', 'in_transit'])
                ->with(['fromLocation', 'items.product', 'items.presentation'])
                ->latest('id')
                ->limit(15)
                ->get()
                ->map(fn (StockTransfer $t) => [
                    'id' => $t->id,
                    'folio' => $t->folio,
                    'status' => $t->status,
                    'from_location' => $t->fromLocation?->name,
                    'items_count' => $t->items->count(),
                    'created_at' => $t->created_at?->toIso8601String(),
                ])
            : collect();

        // Detecta si este usuario ya tiene un turno abierto en otro equipo (para contingencia móvil)
        $userOpenSessions = PosSession::where('user_id', $user->id)
            ->where('status', 'open')
            ->with(['terminal', 'location'])
            ->get()
            ->map(fn (PosSession $s) => [
                'id' => $s->id,
                'location_id' => $s->location_id,
                'location_name' => $s->location?->name,
                'pos_terminal_id' => $s->pos_terminal_id,
                'terminal_name' => $s->terminal?->name ?? 'Caja principal',
                'session_mode' => $s->session_mode,
                'opened_at' => $s->opened_at?->toIso8601String(),
            ]);

        return response()->json([
            'synced_at' => now()->toIso8601String(),
            'user' => $user->toAuthArray(includeOfflineVerifier: true),
            'location' => $location ? [
                'id' => $location->id,
                'code' => $location->code,
                'name' => $location->name,
                'type' => $location->type,
            ] : null,
            'terminals' => $terminals,
            'user_open_sessions' => $userOpenSessions,
            'products' => $products,
            'customers' => Customer::where('is_active', true)->orderBy('name')->get(['id', 'name', 'price_tier', 'rfc', 'phone']),
            'incoming_transfers' => $incomingTransfers,
        ]);
    }

    /**
     * Sincronización idempotente (append-only por client_uuid) de:
     * 1. Aperturas de caja (incl. mobile_backup vinculado)
     * 2. Ventas POS (calculando should_open_drawer, verificación transferencia y discrepancia stock)
     * 3. Cierres Corte Z
     * 4. Solicitudes de resurtido a Matriz
     */
    public function sync(Request $request, PosService $posService, StockTransferService $transferService): JsonResponse
    {
        $validated = $request->validate([
            'pos_terminal_id' => ['nullable', 'exists:pos_terminals,id'],
            'sessions' => ['nullable', 'array'],
            'sessions.*.client_uuid' => ['required', 'uuid'],
            'sessions.*.location_id' => ['required', 'exists:locations,id'],
            'sessions.*.pos_terminal_id' => ['nullable', 'exists:pos_terminals,id'],
            'sessions.*.parent_session_id' => ['nullable', 'exists:pos_sessions,id'],
            'sessions.*.session_mode' => ['nullable', 'in:standard,mobile_backup'],
            'sessions.*.opening_amount' => ['required', 'numeric', 'min:0'],
            'sessions.*.notes' => ['nullable', 'string', 'max:255'],
            'sessions.*.opened_at' => ['nullable', 'date'],
            'sales' => ['nullable', 'array'],
            'sales.*.client_uuid' => ['required', 'uuid'],
            'sales.*.session_uuid' => ['nullable', 'uuid'],
            'sales.*.pos_session_id' => ['nullable', 'exists:pos_sessions,id'],
            'sales.*.folio' => ['nullable', 'string', 'max:40'],
            'sales.*.customer_id' => ['nullable', 'exists:customers,id'],
            'sales.*.price_tier' => ['required', 'in:public,wholesale,zone'],
            'sales.*.payment_method' => ['required', 'in:cash,card,transfer,mixed'],
            'sales.*.tendered_amount' => ['nullable', 'numeric', 'min:0'],
            'sales.*.card_amount' => ['nullable', 'numeric', 'min:0'],
            'sales.*.transfer_amount' => ['nullable', 'numeric', 'min:0'],
            'sales.*.payment_reference' => ['nullable', 'string', 'max:120'],
            'sales.*.card_last4' => ['nullable', 'string', 'max:4'],
            'sales.*.auth_code' => ['nullable', 'string', 'max:40'],
            'sales.*.bank_name' => ['nullable', 'string', 'max:80'],
            'sales.*.transfer_reference' => ['nullable', 'string', 'max:120'],
            'sales.*.transfer_verified' => ['nullable', 'boolean'],
            'sales.*.sold_at' => ['nullable', 'date'],
            'sales.*.notes' => ['nullable', 'string', 'max:255'],
            'sales.*.items' => ['required', 'array', 'min:1'],
            'sales.*.items.*.product_id' => ['required', 'exists:products,id'],
            'sales.*.items.*.presentation_id' => ['required', 'exists:product_presentations,id'],
            'sales.*.items.*.quantity' => ['required', 'integer', 'min:1'],
            'closures' => ['nullable', 'array'],
            'closures.*.session_uuid' => ['nullable', 'uuid'],
            'closures.*.pos_session_id' => ['nullable', 'exists:pos_sessions,id'],
            'closures.*.closing_counted_amount' => ['required', 'numeric', 'min:0'],
            'closures.*.notes' => ['nullable', 'string', 'max:255'],
            'closures.*.closed_at' => ['nullable', 'date'],
            'transfer_requests' => ['nullable', 'array'],
            'transfer_requests.*.client_uuid' => ['required', 'uuid'],
            'transfer_requests.*.from_location_id' => ['nullable', 'exists:locations,id'],
            'transfer_requests.*.to_location_id' => ['required', 'exists:locations,id'],
            'transfer_requests.*.notes' => ['nullable', 'string', 'max:255'],
            'transfer_requests.*.items' => ['required', 'array', 'min:1'],
            'transfer_requests.*.items.*.product_id' => ['required', 'exists:products,id'],
            'transfer_requests.*.items.*.presentation_id' => ['required', 'exists:product_presentations,id'],
            'transfer_requests.*.items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $userId = $request->user()->id;
        $syncedSessionUuids = [];
        $syncedSaleUuids = [];
        $syncedClosureRefs = [];
        $syncedTransferUuids = [];
        $discrepancies = [];
        $warnings = [];

        foreach ($validated['sessions'] ?? [] as $sData) {
            try {
                $posService->openSession(
                    locationId: (int) $sData['location_id'],
                    userId: $userId,
                    openingAmount: (float) $sData['opening_amount'],
                    notes: $sData['notes'] ?? null,
                    posTerminalId: ! empty($sData['pos_terminal_id']) ? (int) $sData['pos_terminal_id'] : null,
                    parentSessionId: ! empty($sData['parent_session_id']) ? (int) $sData['parent_session_id'] : null,
                    sessionMode: $sData['session_mode'] ?? 'standard',
                    clientUuid: $sData['client_uuid'],
                    syncSource: 'offline_pwa',
                    openedAt: $sData['opened_at'] ?? null,
                );
                $syncedSessionUuids[] = $sData['client_uuid'];
            } catch (\Throwable $e) {
                $warnings[] = "Sesión {$sData['client_uuid']}: {$e->getMessage()}";
            }
        }

        foreach ($validated['sales'] ?? [] as $saleData) {
            try {
                $session = null;
                if (! empty($saleData['pos_session_id'])) {
                    $session = PosSession::find($saleData['pos_session_id']);
                } elseif (! empty($saleData['session_uuid'])) {
                    $session = PosSession::where('client_uuid', $saleData['session_uuid'])->first();
                }

                if (! $session) {
                    $warnings[] = "Venta {$saleData['client_uuid']}: no se encontró la sesión de caja.";
                    continue;
                }

                $saleData['allow_closed_sync'] = true;
                $saleData['sync_source'] = 'offline_pwa';
                $sale = $posService->registerSale($session, $saleData, $userId);
                $syncedSaleUuids[] = $saleData['client_uuid'];

                if ($sale->has_stock_discrepancy) {
                    $discrepancies[] = "Venta {$sale->folio} dejó stock negativo (requiere conciliación).";
                }
            } catch (\Throwable $e) {
                $warnings[] = "Venta {$saleData['client_uuid']}: {$e->getMessage()}";
            }
        }

        foreach ($validated['closures'] ?? [] as $cData) {
            $session = ! empty($cData['pos_session_id'])
                ? PosSession::find($cData['pos_session_id'])
                : (! empty($cData['session_uuid']) ? PosSession::where('client_uuid', $cData['session_uuid'])->first() : null);

            if ($session && $session->status === 'open') {
                $posService->closeSession(
                    $session,
                    (float) $cData['closing_counted_amount'],
                    $cData['notes'] ?? null,
                    $cData['closed_at'] ?? null,
                );
            }
            if ($session) {
                $syncedClosureRefs[] = $cData['session_uuid'] ?? (string) $cData['pos_session_id'];
            }
        }

        $centralId = Location::where('is_central_warehouse', true)->value('id');
        foreach ($validated['transfer_requests'] ?? [] as $trData) {
            $existing = StockTransfer::where('client_uuid', $trData['client_uuid'])->first();
            if ($existing) {
                $syncedTransferUuids[] = $trData['client_uuid'];
                continue;
            }

            try {
                $fromId = (int) ($trData['from_location_id'] ?? $centralId);
                $transfer = $transferService->createTransfer([
                    'from_location_id' => $fromId,
                    'to_location_id' => (int) $trData['to_location_id'],
                    'notes' => $trData['notes'] ?? 'Pedido de resurtido offline',
                    'items' => $trData['items'],
                    'client_uuid' => $trData['client_uuid'],
                    'request_source' => 'offline_pwa',
                ], $userId);
                if ($transfer) {
                    $syncedTransferUuids[] = $trData['client_uuid'];
                }
            } catch (\Throwable $e) {
                $warnings[] = "Resurtido {$trData['client_uuid']}: {$e->getMessage()}";
            }
        }

        if (! empty($validated['pos_terminal_id'])) {
            PosTerminal::where('id', $validated['pos_terminal_id'])->update([
                'last_seen_at' => now(),
                'last_synced_at' => now(),
                'pending_sync_count' => 0,
            ]);
        }

        return response()->json([
            'server_time' => now()->toIso8601String(),
            'synced_session_uuids' => $syncedSessionUuids,
            'synced_sale_uuids' => $syncedSaleUuids,
            'synced_closure_refs' => $syncedClosureRefs,
            'synced_transfer_uuids' => $syncedTransferUuids,
            'discrepancies' => $discrepancies,
            'warnings' => $warnings,
        ]);
    }
}
