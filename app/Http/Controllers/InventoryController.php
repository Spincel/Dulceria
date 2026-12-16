<?php

namespace App\Http\Controllers;

use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductPresentation;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class InventoryController extends Controller
{
    public function index(Request $request): Response
    {
        $locationId = $request->integer('location_id');
        $search = trim((string) $request->string('search'));

        $stocks = InventoryStock::query()
            ->with(['location', 'product.presentations', 'product.category'])
            ->when($locationId > 0, fn ($q) => $q->where('location_id', $locationId))
            ->when($search !== '', function ($q) use ($search) {
                $q->whereHas('product', function ($p) use ($search) {
                    $p->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%");
                });
            })
            ->orderBy('location_id')
            ->get()
            ->map(fn (InventoryStock $s) => [
                'id' => $s->id,
                'location_id' => $s->location_id,
                'location_name' => $s->location->name,
                'product_id' => $s->product_id,
                'sku' => $s->product->sku,
                'product_name' => $s->product->name,
                'category_name' => $s->product->category?->name,
                'base_unit_name' => $s->product->base_unit_name,
                'base_cost' => (float) $s->product->base_cost,
                'quantity_on_hand' => $s->quantity_on_hand,
                'quantity_reserved' => $s->quantity_reserved,
                'available_quantity' => $s->available_quantity,
                'breakdown' => $s->product->formatBreakdown($s->quantity_on_hand),
                'valuation' => round($s->quantity_on_hand * (float) $s->product->base_cost, 2),
            ]);

        $movements = InventoryMovement::query()
            ->with(['location', 'product', 'presentation', 'user'])
            ->when($locationId > 0, fn ($q) => $q->where('location_id', $locationId))
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn (InventoryMovement $m) => [
                'id' => $m->id,
                'location_name' => $m->location->name,
                'product_name' => $m->product->name,
                'presentation_name' => $m->presentation?->name ?? $m->product->base_unit_name,
                'movement_type' => $m->movement_type,
                'presentation_qty' => $m->presentation_qty,
                'factor_used' => $m->factor_used,
                'base_qty_delta' => $m->base_qty_delta,
                'balance_after' => $m->balance_after,
                'user_name' => $m->user?->name ?? 'Sistema',
                'notes' => $m->notes,
                'created_at' => $m->created_at?->format('d/m/Y H:i'),
            ]);

        $batches = InventoryBatch::query()
            ->with(['location', 'product'])
            ->when($locationId > 0, fn ($q) => $q->where('location_id', $locationId))
            ->where('quantity_remaining', '>', 0)
            ->orderBy('expires_at')
            ->limit(30)
            ->get()
            ->map(fn (InventoryBatch $b) => [
                'id' => $b->id,
                'location_name' => $b->location->name,
                'product_name' => $b->product->name,
                'batch_code' => $b->batch_code,
                'expires_at' => $b->expires_at?->format('Y-m-d'),
                'quantity_remaining' => $b->quantity_remaining,
                'base_unit_name' => $b->product->base_unit_name,
            ]);

        $products = Product::query()
            ->with('presentations')
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'presentations' => $p->presentations->map(fn ($pr) => [
                    'id' => $pr->id,
                    'name' => $pr->name,
                    'conversion_factor' => $pr->conversion_factor,
                ])->values(),
            ]);

        return Inertia::render('Inventory/Index', [
            'stocks' => $stocks,
            'movements' => $movements,
            'batches' => $batches,
            'locations' => Location::query()->where('is_active', true)->orderByDesc('is_central_warehouse')->get(),
            'products' => $products,
            'filters' => [
                'location_id' => $locationId ?: null,
                'search' => $search,
            ],
        ]);
    }

    public function adjust(Request $request, InventoryService $inventoryService): RedirectResponse
    {
        $validated = $request->validate([
            'location_id' => ['required', 'exists:locations,id'],
            'product_id' => ['required', 'exists:products,id'],
            'presentation_id' => ['required', 'exists:product_presentations,id'],
            'direction' => ['required', 'in:in,out'],
            'quantity' => ['required', 'integer', 'min:1'],
            'notes' => ['required', 'string', 'max:255'],
        ]);

        $product = Product::findOrFail($validated['product_id']);
        $presentation = ProductPresentation::where('product_id', $product->id)
            ->findOrFail($validated['presentation_id']);
        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $inventoryService->applyMovement(
                locationId: (int) $validated['location_id'],
                product: $product,
                presentation: $presentation,
                presentationQty: (int) $validated['quantity'],
                movementType: $validated['direction'] === 'in' ? 'adjustment_in' : 'adjustment_out',
                userId: $userId,
                unitBaseCost: (float) $product->base_cost,
                notes: $validated['notes'],
            );
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['adjustment' => $e->getMessage()]);
        }

        return back()->with('success', 'Ajuste de inventario aplicado y registrado en Kardex.');
    }
}
