<?php

namespace App\Http\Controllers;

use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\PosSaleItem;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Services\StockTransferService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class RestockController extends Controller
{
    /**
     * Vista de resurtido Sucursal ↔ Matriz:
     * - Gerente de Sucursal: ve su stock, min/max editable, rotación de últimos 30 días, días estimados y sugerencia de pedido a Matriz.
     * - Admin / Matriz: ve matriz comparativa de todas las sucursales + pedidos pendientes por surtir (con soporte parcial).
     */
    public function index(Request $request): Response
    {
        $user = $request->user();
        $canViewAll = $user->canViewAllLocations();
        $central = Location::where('is_central_warehouse', true)->first();

        $locations = Location::query()
            ->where('is_active', true)
            ->when(! $canViewAll && $user->location_id, fn ($q) => $q->where('id', $user->location_id))
            ->orderByDesc('is_central_warehouse')
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type', 'is_central_warehouse', 'allows_pos']);

        $selectedLocationId = $canViewAll
            ? ($request->integer('location_id') ?: ($locations->firstWhere('allows_pos', true)?->id ?? $locations->first()?->id))
            : ($user->location_id ?: $locations->first()?->id);

        // Ventas de los últimos 30 días en la sucursal seleccionada (en unidades base)
        $soldLast30 = $selectedLocationId
            ? PosSaleItem::query()
                ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
                ->where('pos_sales.location_id', $selectedLocationId)
                ->where('pos_sales.status', 'completed')
                ->where('pos_sales.sold_at', '>=', now()->subDays(30))
                ->select('pos_sale_items.product_id', DB::raw('SUM(pos_sale_items.base_quantity) as qty_sold'))
                ->groupBy('pos_sale_items.product_id')
                ->pluck('qty_sold', 'product_id')
            : collect();

        $branchStocks = $selectedLocationId
            ? InventoryStock::where('location_id', $selectedLocationId)->get()->keyBy('product_id')
            : collect();

        $centralStocks = $central
            ? InventoryStock::where('location_id', $central->id)->get()->keyBy('product_id')
            : collect();

        $allProducts = Product::query()
            ->with(['category', 'presentations'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $recommendations = $allProducts->map(function (Product $p) use ($branchStocks, $centralStocks, $soldLast30) {
            $stock = $branchStocks->get($p->id);
            $centralStock = $centralStocks->get($p->id);
            $onHand = $stock ? (int) $stock->quantity_on_hand : 0;
            $minStock = $stock ? (int) $stock->min_stock : 0;
            $maxStock = $stock ? (int) $stock->max_stock : 0;
            $sold30 = (int) ($soldLast30->get($p->id) ?? 0);
            $avgDaily = round($sold30 / 30, 2);
            $daysLeft = $avgDaily > 0 ? round(max(0, $onHand) / $avgDaily, 1) : null;

            $purchasePres = $p->presentations->firstWhere('is_default_purchase', true)
                ?? $p->presentations->sortByDesc('conversion_factor')->first();
            $basePres = $p->presentations->firstWhere('is_base', true)
                ?? $p->presentations->sortBy('conversion_factor')->first();

            // Objetivo: max_stock, o 14 días de venta, o min_stock * 2
            $targetBase = $maxStock > 0
                ? $maxStock
                : ($avgDaily > 0 ? (int) ceil($avgDaily * 14) : ($minStock > 0 ? $minStock * 2 : 0));

            $deficitBase = max(0, $targetBase - max(0, $onHand));
            $needsRestock = $onHand <= 0 || ($minStock > 0 && $onHand <= $minStock) || ($daysLeft !== null && $daysLeft <= 5);

            $suggestedPres = ($purchasePres && $purchasePres->conversion_factor > 1 && $deficitBase >= $purchasePres->conversion_factor)
                ? $purchasePres
                : $basePres;
            $suggestedQty = ($suggestedPres && $deficitBase > 0)
                ? (int) ceil($deficitBase / max(1, $suggestedPres->conversion_factor))
                : 0;

            return [
                'product_id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'category_name' => $p->category?->name,
                'base_unit_name' => $p->base_unit_name,
                'quantity_on_hand' => $onHand,
                'central_available' => $centralStock ? (int) $centralStock->available_quantity : 0,
                'min_stock' => $minStock,
                'max_stock' => $maxStock,
                'sold_30d' => $sold30,
                'avg_daily' => $avgDaily,
                'days_left' => $daysLeft,
                'needs_restock' => $needsRestock,
                'urgency' => $onHand <= 0 ? 'critical' : ($needsRestock ? 'warning' : 'ok'),
                'suggested_presentation_id' => $suggestedPres?->id,
                'suggested_presentation_name' => $suggestedPres?->name,
                'suggested_qty' => $suggestedQty,
                'presentations' => $p->presentations->map(fn ($pr) => [
                    'id' => $pr->id,
                    'name' => $pr->name,
                    'conversion_factor' => $pr->conversion_factor,
                ])->values(),
            ];
        })->sortBy(fn ($r) => match ($r['urgency']) {
            'critical' => 0,
            'warning' => 1,
            default => 2,
        })->values();

        // Pedidos de resurtido / traspasos activos
        $transfers = StockTransfer::query()
            ->with(['fromLocation', 'toLocation', 'items.product', 'items.presentation', 'requestedBy'])
            ->whereIn('status', ['requested', 'in_transit'])
            ->when(! $canViewAll && $user->location_id, fn ($q) => $q->where(function ($sub) use ($user) {
                $sub->where('to_location_id', $user->location_id)
                    ->orWhere('from_location_id', $user->location_id);
            }))
            ->latest('id')
            ->limit(25)
            ->get()
            ->map(fn (StockTransfer $t) => [
                'id' => $t->id,
                'folio' => $t->folio,
                'status' => $t->status,
                'is_partial' => (bool) $t->is_partial,
                'request_source' => $t->request_source,
                'from_location_name' => $t->fromLocation?->name,
                'to_location_name' => $t->toLocation?->name,
                'requested_by_name' => $t->requestedBy?->name ?? 'Sistema',
                'notes' => $t->notes,
                'created_at' => $t->created_at?->format('d/m/Y H:i'),
                'items' => $t->items->map(fn ($i) => [
                    'id' => $i->id,
                    'product_name' => $i->product?->name,
                    'presentation_name' => $i->presentation?->name,
                    'quantity_requested' => (int) ($i->quantity_requested ?: $i->quantity),
                    'quantity_dispatched' => $i->quantity_dispatched !== null ? (int) $i->quantity_dispatched : null,
                    'quantity' => (int) $i->quantity,
                ])->values(),
            ]);

        // Matriz comparativa de existencias multi-sucursal (solo para Admin/Matriz)
        $matrix = [];
        if ($canViewAll) {
            $posLocs = Location::where('is_active', true)->orderByDesc('is_central_warehouse')->orderBy('name')->get(['id', 'code', 'name', 'is_central_warehouse']);
            $allStocks = InventoryStock::all()->groupBy('product_id');

            $matrix = [
                'locations' => $posLocs,
                'rows' => $allProducts->map(function (Product $p) use ($posLocs, $allStocks) {
                    $pStocks = ($allStocks->get($p->id) ?? collect())->keyBy('location_id');
                    $cells = [];
                    foreach ($posLocs as $loc) {
                        $s = $pStocks->get($loc->id);
                        $cells[$loc->id] = [
                            'qty' => $s ? (int) $s->quantity_on_hand : 0,
                            'min' => $s ? (int) $s->min_stock : 0,
                            'low' => $s ? ((int) $s->min_stock > 0 && (int) $s->quantity_on_hand <= (int) $s->min_stock) : false,
                        ];
                    }

                    return [
                        'product_id' => $p->id,
                        'sku' => $p->sku,
                        'name' => $p->name,
                        'base_unit_name' => $p->base_unit_name,
                        'cells' => $cells,
                    ];
                })->values(),
            ];
        }

        return Inertia::render('Restock/Index', [
            'centralLocation' => $central ? ['id' => $central->id, 'name' => $central->name] : null,
            'locations' => $locations,
            'selectedLocationId' => $selectedLocationId,
            'canViewAll' => $canViewAll,
            'recommendations' => $recommendations,
            'transfers' => $transfers,
            'matrix' => $matrix,
        ]);
    }

    public function updateMinMax(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'location_id' => ['required', 'exists:locations,id'],
            'product_id' => ['required', 'exists:products,id'],
            'min_stock' => ['required', 'integer', 'min:0'],
            'max_stock' => ['required', 'integer', 'min:0'],
        ]);

        InventoryStock::updateOrCreate(
            [
                'location_id' => (int) $validated['location_id'],
                'product_id' => (int) $validated['product_id'],
            ],
            [
                'min_stock' => (int) $validated['min_stock'],
                'max_stock' => max((int) $validated['min_stock'], (int) $validated['max_stock']),
            ]
        );

        return back()->with('success', 'Mínimo y máximo actualizados para esta sucursal.');
    }

    public function requestToMatriz(Request $request, StockTransferService $service): RedirectResponse
    {
        $validated = $request->validate([
            'to_location_id' => ['required', 'exists:locations,id'],
            'notes' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.presentation_id' => ['required', 'exists:product_presentations,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $central = Location::where('is_central_warehouse', true)->first();
        if (! $central) {
            return back()->withErrors(['restock' => 'No hay Almacén Central (Matriz) configurado.']);
        }

        try {
            $transfer = $service->createTransfer([
                'from_location_id' => $central->id,
                'to_location_id' => (int) $validated['to_location_id'],
                'notes' => $validated['notes'] ?? 'Pedido de resurtido sugerido a Matriz',
                'items' => $validated['items'],
                'request_source' => 'auto_suggested',
            ], $request->user()->id);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['restock' => $e->getMessage()]);
        }

        return back()->with('success', "Solicitud de resurtido {$transfer->folio} enviada a Matriz.");
    }

    public function dispatchPartial(Request $request, StockTransfer $transfer, StockTransferService $service): RedirectResponse
    {
        $validated = $request->validate([
            'dispatched_items' => ['nullable', 'array'],
            'dispatched_items.*.item_id' => ['required', 'exists:stock_transfer_items,id'],
            'dispatched_items.*.quantity' => ['required', 'integer', 'min:0'],
            'driver_name' => ['nullable', 'string', 'max:120'],
        ]);

        try {
            $updated = $service->dispatch($transfer, $request->user()->id, $validated);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['restock' => $e->getMessage()]);
        }

        $label = $updated->is_partial ? 'surtido parcialmente' : 'surtido completo';

        return back()->with('success', "Traspaso {$updated->folio} {$label} y puesto en tránsito.");
    }
}
