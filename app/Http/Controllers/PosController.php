<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\User;
use App\Services\PosService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class PosController extends Controller
{
    public function index(Request $request): Response
    {
        $posLocations = Location::where('is_active', true)
            ->where('allows_pos', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'type', 'address']);

        $selectedLocationId = $request->integer('location_id') ?: ($posLocations->first()?->id ?? Location::value('id'));

        $activeSession = $selectedLocationId
            ? PosSession::with('location')
                ->where('location_id', $selectedLocationId)
                ->where('status', 'open')
                ->latest('id')
                ->first()
            : null;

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
                    'presentations' => $p->presentations->where('is_active', true)->map(fn ($pr) => [
                        'id' => $pr->id,
                        'name' => $pr->name,
                        'barcode' => $pr->barcode,
                        'conversion_factor' => $pr->conversion_factor,
                        'price_public' => (float) $pr->price_public,
                        'price_wholesale' => (float) $pr->price_wholesale,
                        'price_zone' => (float) $pr->price_zone,
                    ])->values(),
                ];
            });

        $recentSales = $activeSession
            ? PosSale::with(['location', 'customer', 'items.product', 'items.presentation'])
                ->where('pos_session_id', $activeSession->id)
                ->latest('id')
                ->limit(30)
                ->get()
                ->map(fn (PosSale $s) => [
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
                    'sold_at' => $s->sold_at?->format('d/m/Y H:i'),
                    'items' => $s->items->map(fn ($i) => [
                        'id' => $i->id,
                        'product_name' => $i->product?->name,
                        'presentation_name' => $i->presentation?->name,
                        'quantity' => $i->quantity,
                        'unit_price' => (float) $i->unit_price,
                        'subtotal' => (float) $i->subtotal,
                    ])->values(),
                ])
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
            'activeSession' => $activeSession ? [
                'id' => $activeSession->id,
                'location_id' => $activeSession->location_id,
                'location_name' => $activeSession->location?->name,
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
            'opening_amount' => ['required', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->openSession(
                (int) $validated['location_id'],
                $userId,
                (float) $validated['opening_amount'],
                $validated['notes'] ?? null,
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['pos' => $e->getMessage()]);
        }

        return back()->with('success', 'Caja abierta correctamente. Turno iniciado.');
    }

    public function storeSale(Request $request, PosService $service): RedirectResponse
    {
        $validated = $request->validate([
            'pos_session_id' => ['required', 'exists:pos_sessions,id'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'price_tier' => ['required', 'in:public,wholesale,zone'],
            'payment_method' => ['required', 'in:cash,card,transfer,mixed'],
            'tendered_amount' => ['nullable', 'numeric', 'min:0'],
            'card_amount' => ['nullable', 'numeric', 'min:0'],
            'transfer_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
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
}
