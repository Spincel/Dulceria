<?php

namespace App\Http\Controllers;

use App\Events\PosTerminalUpdated;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\User;
use App\Services\PosService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class PosController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $canSwitchLocation = $user->canViewAllLocations();
        $canManageTerminals = $user->hasAnyRole(['admin', 'gerente_general', 'gerente_sucursal']);

        $deviceUuid = $request->string('device_uuid')->trim()->toString()
            ?: (string) ($request->cookie('dulceria_device_uuid') ?? '');

        $boundTerminal = null;
        if ($deviceUuid !== '') {
            $boundTerminal = PosTerminal::with('location')
                ->where('device_uuid', $deviceUuid)
                ->where('is_active', true)
                ->first();
        }

        $posLocations = Location::where('is_active', true)
            ->where('allows_pos', true)
            ->when(! $canSwitchLocation && $user->location_id, fn ($q) => $q->where('id', $user->location_id))
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type', 'address']);

        $selectedLocationId = $boundTerminal && ! $request->integer('location_id')
            ? $boundTerminal->location_id
            : ($canSwitchLocation
                ? ($request->integer('location_id') ?: ($posLocations->first()?->id ?? Location::value('id')))
                : ($user->location_id ?: ($posLocations->first()?->id ?? Location::value('id'))));

        $terminals = $selectedLocationId
            ? PosTerminal::where('location_id', $selectedLocationId)
                ->where('is_active', true)
                ->orderBy('is_backup')
                ->orderBy('code')
                ->get(['id', 'location_id', 'code', 'name', 'device_type', 'is_backup', 'device_uuid', 'current_session_status'])
            : collect();

        $selectedTerminalId = $request->integer('terminal_id')
            ?: ($boundTerminal && $boundTerminal->location_id === (int) $selectedLocationId ? $boundTerminal->id : ($terminals->first()?->id ?? null));

        $activeTerminal = $selectedTerminalId ? $terminals->firstWhere('id', $selectedTerminalId) : null;

        $activeSession = $selectedLocationId
            ? PosSession::with(['location', 'terminal', 'parentSession'])
                ->where('location_id', $selectedLocationId)
                ->where('status', 'open')
                ->when($selectedTerminalId, fn ($q) => $q->where('pos_terminal_id', $selectedTerminalId), fn ($q) => $q->whereNull('pos_terminal_id'))
                ->latest('id')
                ->first()
            : null;

        // Detecta si este mismo usuario ya tiene una caja abierta en OTRA terminal (contingencia móvil/luz)
        $otherOpenUserSessions = PosSession::with(['location', 'terminal'])
            ->where('user_id', $user->id)
            ->where('status', 'open')
            ->when($activeSession, fn ($q) => $q->where('id', '!=', $activeSession->id))
            ->when($selectedTerminalId, fn ($q) => $q->where('pos_terminal_id', '!=', $selectedTerminalId))
            ->get()
            ->map(fn (PosSession $s) => [
                'id' => $s->id,
                'location_id' => $s->location_id,
                'location_name' => $s->location?->name,
                'pos_terminal_id' => $s->pos_terminal_id,
                'terminal_name' => $s->terminal?->name ?? 'Caja principal',
                'session_mode' => $s->session_mode,
                'opened_at' => $s->opened_at?->format('d/m/Y H:i'),
                'sales_count' => $s->sales_count,
                'expected_cash_amount' => (float) $s->expected_cash_amount,
            ]);

        $stocks = $selectedLocationId
            ? InventoryStock::where('location_id', $selectedLocationId)->get()->keyBy('product_id')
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
                    'category_name' => $p->category?->name,
                    'base_unit_name' => $p->base_unit_name,
                    'available_base_stock' => $stock ? $stock->available_quantity : 0,
                    'min_stock' => $stock ? (int) $stock->min_stock : 0,
                    'aisle_location' => $stock?->aisle_location,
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

        $recentSales = $activeSession
            ? PosSale::with(['location', 'customer', 'items.product', 'items.presentation'])
                ->where('pos_session_id', $activeSession->id)
                ->latest('id')
                ->limit(30)
                ->get()
                ->map(function (PosSale $s, int $idx) use ($stocks) {
                    $stockWarnings = [];
                    if ($idx === 0) {
                        $seen = [];
                        foreach ($s->items as $item) {
                            if (isset($seen[$item->product_id])) {
                                continue;
                            }
                            $seen[$item->product_id] = true;
                            $st = $stocks->get($item->product_id);
                            $qtyOnHand = $st ? (int) $st->quantity_on_hand : 0;
                            $minStock = $st ? (int) $st->min_stock : 0;
                            if ($qtyOnHand <= 0) {
                                $stockWarnings[] = [
                                    'product_id' => $item->product_id,
                                    'product_name' => $item->product?->name,
                                    'system_qty' => $qtyOnHand,
                                    'min_stock' => $minStock,
                                    'severity' => 'critical',
                                    'label' => 'Sin stock',
                                ];
                            } elseif ($minStock > 0 && $qtyOnHand <= $minStock) {
                                $stockWarnings[] = [
                                    'product_id' => $item->product_id,
                                    'product_name' => $item->product?->name,
                                    'system_qty' => $qtyOnHand,
                                    'min_stock' => $minStock,
                                    'severity' => 'warning',
                                    'label' => 'Stock bajo',
                                ];
                            }
                        }
                    }

                    return [
                        'id' => $s->id,
                        'folio' => $s->folio,
                        'location_name' => $s->location?->name,
                        'customer_name' => $s->customer?->name ?? 'Público en General',
                        'price_tier' => $s->price_tier,
                        'payment_method' => $s->payment_method,
                        'total_amount' => (float) $s->total_amount,
                        'cash_amount' => (float) $s->cash_amount,
                        'card_amount' => (float) $s->card_amount,
                        'transfer_amount' => (float) $s->transfer_amount,
                        'tendered_amount' => (float) $s->tendered_amount,
                        'change_amount' => (float) $s->change_amount,
                        'reference' => $s->payment_reference,
                        'payment_verification_status' => $s->payment_verification_status,
                        'card_last4' => $s->card_last4,
                        'auth_code' => $s->auth_code,
                        'bank_name' => $s->bank_name,
                        'transfer_reference' => $s->transfer_reference,
                        'should_open_drawer' => (bool) $s->should_open_drawer,
                        'has_stock_discrepancy' => (bool) $s->has_stock_discrepancy,
                        'stock_warnings' => $stockWarnings,
                        'sold_at' => $s->sold_at?->format('d/m/Y H:i'),
                        'items' => $s->items->map(fn ($i) => [
                            'id' => $i->id,
                            'product_name' => $i->product?->name,
                            'presentation_name' => $i->presentation?->name,
                            'quantity' => $i->quantity,
                            'unit_price' => (float) $i->unit_price,
                            'subtotal' => (float) $i->subtotal,
                        ])->values(),
                    ];
                })
            : collect();

        $closedSessions = $selectedLocationId
            ? PosSession::with('location')
                ->where('location_id', $selectedLocationId)
                ->where('status', 'closed')
                ->latest('closed_at')
                ->limit(10)
                ->get()
                ->map(fn (PosSession $s) => [
                    'id' => $s->id,
                    'location_name' => $s->location?->name,
                    'opening_amount' => (float) $s->opening_amount,
                    'cash_sales_total' => (float) $s->cash_sales_total,
                    'card_sales_total' => (float) $s->card_sales_total,
                    'transfer_sales_total' => (float) $s->transfer_sales_total,
                    'expected_cash_amount' => (float) $s->expected_cash_amount,
                    'closing_counted_amount' => (float) $s->closing_counted_amount,
                    'difference_amount' => (float) $s->difference_amount,
                    'sales_count' => $s->sales_count,
                    'opened_at' => $s->opened_at?->format('d/m/Y H:i'),
                    'closed_at' => $s->closed_at?->format('d/m/Y H:i'),
                    'notes' => $s->notes,
                ])
            : collect();

        return Inertia::render('Pos/Index', [
            'posLocations' => $posLocations,
            'selectedLocationId' => $selectedLocationId,
            'terminals' => $terminals,
            'selectedTerminalId' => $selectedTerminalId,
            'canManageTerminals' => $canManageTerminals,
            'boundTerminal' => $boundTerminal ? [
                'id' => $boundTerminal->id,
                'code' => $boundTerminal->code,
                'name' => $boundTerminal->name,
                'location_id' => $boundTerminal->location_id,
                'location_name' => $boundTerminal->location?->name,
                'device_type' => $boundTerminal->device_type,
                'is_backup' => (bool) $boundTerminal->is_backup,
                'device_uuid' => $boundTerminal->device_uuid,
            ] : null,
            'activeTerminalName' => $activeTerminal?->name,
            'activeTerminalCode' => $activeTerminal?->code,
            'otherOpenUserSessions' => $otherOpenUserSessions,
            'activeSession' => $activeSession ? [
                'id' => $activeSession->id,
                'location_id' => $activeSession->location_id,
                'location_name' => $activeSession->location?->name,
                'pos_terminal_id' => $activeSession->pos_terminal_id,
                'terminal_name' => $activeSession->terminal?->name ?? 'Caja General',
                'session_mode' => $activeSession->session_mode,
                'is_contingency' => (bool) $activeSession->is_contingency,
                'parent_session_id' => $activeSession->parent_session_id,
                'opening_amount' => (float) $activeSession->opening_amount,
                'cash_sales_total' => (float) $activeSession->cash_sales_total,
                'card_sales_total' => (float) $activeSession->card_sales_total,
                'transfer_sales_total' => (float) $activeSession->transfer_sales_total,
                'expected_cash_amount' => (float) $activeSession->expected_cash_amount,
                'sales_count' => $activeSession->sales_count,
                'opened_at' => $activeSession->opened_at?->format('d/m/Y H:i'),
            ] : null,
            'products' => $products,
            'customers' => Customer::where('is_active', true)->orderBy('name')->get(['id', 'name', 'price_tier', 'rfc']),
            'recentSales' => $recentSales,
            'closedSessions' => $closedSessions,
        ]);
    }

    public function openSession(Request $request, PosService $service): RedirectResponse
    {
        $validated = $request->validate([
            'location_id' => ['required', 'exists:locations,id'],
            'pos_terminal_id' => ['nullable', 'exists:pos_terminals,id'],
            'parent_session_id' => ['nullable', 'exists:pos_sessions,id'],
            'session_mode' => ['nullable', 'in:standard,mobile_backup'],
            'client_uuid' => ['nullable', 'uuid'],
            'opening_amount' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->openSession(
                locationId: (int) $validated['location_id'],
                userId: $userId,
                openingAmount: (float) $validated['opening_amount'],
                notes: $validated['notes'] ?? null,
                posTerminalId: ! empty($validated['pos_terminal_id']) ? (int) $validated['pos_terminal_id'] : null,
                parentSessionId: ! empty($validated['parent_session_id']) ? (int) $validated['parent_session_id'] : null,
                sessionMode: $validated['session_mode'] ?? 'standard',
                clientUuid: $validated['client_uuid'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pos' => $e->getMessage()]);
        }

        $msg = ($validated['session_mode'] ?? 'standard') === 'mobile_backup'
            ? 'Turno móvil de respaldo iniciado y vinculado a tu caja anterior.'
            : 'Caja abierta correctamente. Turno iniciado.';

        return back()->with('success', $msg);
    }

    public function storeSale(Request $request, PosService $service): RedirectResponse
    {
        $validated = $request->validate([
            'pos_session_id' => ['required', 'exists:pos_sessions,id'],
            'client_uuid' => ['nullable', 'uuid'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'price_tier' => ['required', 'in:public,wholesale,zone'],
            'payment_method' => ['required', 'in:cash,card,transfer,mixed'],
            'tendered_amount' => ['nullable', 'numeric', 'min:0'],
            'card_amount' => ['nullable', 'numeric', 'min:0'],
            'transfer_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
            'card_last4' => ['nullable', 'string', 'max:4'],
            'auth_code' => ['nullable', 'string', 'max:40'],
            'bank_name' => ['nullable', 'string', 'max:80'],
            'transfer_reference' => ['nullable', 'string', 'max:120'],
            'transfer_verified' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.presentation_id' => ['required', 'exists:product_presentations,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $session = PosSession::findOrFail($validated['pos_session_id']);
        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $sale = $service->registerSale($session, $validated, $userId);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pos' => $e->getMessage()]);
        }

        return back()->with('success', "Venta {$sale->folio} cobrada (Cambio: $".number_format((float) $sale->change_amount, 2).').');
    }

    public function closeSession(Request $request, PosSession $session, PosService $service): RedirectResponse
    {
        $validated = $request->validate([
            'closing_counted_amount' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $closed = $service->closeSession(
                $session,
                (float) $validated['closing_counted_amount'],
                $validated['notes'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pos' => $e->getMessage()]);
        }

        $diff = number_format((float) $closed->difference_amount, 2);

        return back()->with('success', "Corte Z cerrado. Diferencia en caja: \${$diff}.");
    }

    /**
     * Consulta rápida para el cajero (F3/F4): precio, pasillo y stock en TODAS las sucursales/Matriz.
     */
    public function productLookup(Request $request): JsonResponse
    {
        $q = trim((string) $request->string('q'));
        $currentLocationId = $request->integer('location_id') ?: $request->user()?->location_id;

        $locations = Location::where('is_active', true)
            ->orderByDesc('is_central_warehouse')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type', 'is_central_warehouse', 'allows_pos']);

        $products = Product::query()
            ->with(['category', 'presentations'])
            ->where('is_active', true)
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($sub) use ($q) {
                    $sub->where('name', 'like', "%{$q}%")
                        ->orWhere('sku', 'like', "%{$q}%")
                        ->orWhereHas('presentations', fn ($pr) => $pr->where('barcode', $q)->orWhere('barcode', 'like', "%{$q}%"));
                });
            })
            ->orderBy('name')
            ->limit(20)
            ->get();

        $stocksByProduct = InventoryStock::whereIn('product_id', $products->pluck('id'))
            ->get()
            ->groupBy('product_id');

        $results = $products->map(function (Product $p) use ($locations, $stocksByProduct, $currentLocationId) {
            $pStocks = ($stocksByProduct->get($p->id) ?? collect())->keyBy('location_id');
            $currentStock = $currentLocationId ? $pStocks->get($currentLocationId) : null;

            return [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'brand' => $p->brand,
                'category_name' => $p->category?->name,
                'base_unit_name' => $p->base_unit_name,
                'aisle_location' => $currentStock?->aisle_location,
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
                'branches' => $locations->map(function (Location $loc) use ($pStocks, $currentLocationId) {
                    $s = $pStocks->get($loc->id);

                    return [
                        'location_id' => $loc->id,
                        'code' => $loc->code,
                        'name' => $loc->name,
                        'is_central_warehouse' => (bool) $loc->is_central_warehouse,
                        'is_current' => (int) $loc->id === (int) $currentLocationId,
                        'quantity_on_hand' => $s ? (int) $s->quantity_on_hand : 0,
                        'available_quantity' => $s ? (int) $s->available_quantity : 0,
                        'aisle_location' => $s?->aisle_location,
                    ];
                })->values(),
            ];
        });

        return response()->json(['items' => $results]);
    }

    /**
     * Permite al cajero reportar una diferencia físico vs sistema tras una venta,
     * notificando al instante al Supervisor y Monitor de Cajas por Reverb.
     */
    public function flagStockDiscrepancy(Request $request, PosSale $sale): JsonResponse
    {
        $note = trim((string) $request->string('note')) ?: 'Cajero reportó diferencia físico vs sistema al cobrar.';

        $sale->update([
            'has_stock_discrepancy' => true,
            'notes' => trim(($sale->notes ? $sale->notes.' | ' : '').$note),
        ]);

        try {
            broadcast(new PosTerminalUpdated((int) $sale->location_id, $sale->pos_terminal_id, 'stock_discrepancy'));
        } catch (\Throwable) {
        }

        return response()->json([
            'ok' => true,
            'message' => 'Supervisor notificado para revisar físico vs sistema.',
        ]);
    }
}
