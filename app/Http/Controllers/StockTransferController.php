<?php

namespace App\Http\Controllers;

use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\StockTransferService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class StockTransferController extends Controller
{
    public function index(): Response
    {
        $transfers = StockTransfer::query()
            ->with(['fromLocation', 'toLocation', 'vehicle', 'items.product', 'items.presentation'])
            ->latest('id')
            ->limit(40)
            ->get()
            ->map(fn (StockTransfer $t) => [
                'id' => $t->id,
                'folio' => $t->folio,
                'from_location_name' => $t->fromLocation->name,
                'to_location_name' => $t->toLocation->name,
                'vehicle_id' => $t->vehicle_id,
                'vehicle_snapshot' => $t->vehicle_snapshot,
                'driver_name' => $t->driver_name,
                'status' => $t->status,
                'notes' => $t->notes,
                'created_at' => $t->created_at?->format('d/m/Y H:i'),
                'dispatched_at' => $t->dispatched_at?->format('d/m/Y H:i'),
                'received_at' => $t->received_at?->format('d/m/Y H:i'),
                'total_base_units' => $t->items->sum('base_quantity'),
                'items' => $t->items->map(fn ($i) => [
                    'id' => $i->id,
                    'product_name' => $i->product->name,
                    'presentation_name' => $i->presentation->name,
                    'quantity' => $i->quantity,
                    'base_quantity' => $i->base_quantity,
                    'base_unit_name' => $i->product->base_unit_name,
                ])->values(),
            ]);

        $stocksByLocation = InventoryStock::query()
            ->get()
            ->groupBy('location_id')
            ->map(fn ($rows) => $rows->pluck('available_quantity', 'product_id'));

        $products = Product::query()
            ->with('presentations')
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'base_unit_name' => $p->base_unit_name,
                'presentations' => $p->presentations->where('is_active', true)->map(fn ($pr) => [
                    'id' => $pr->id,
                    'name' => $pr->name,
                    'barcode' => $pr->barcode,
                    'conversion_factor' => $pr->conversion_factor,
                ])->values(),
            ]);

        return Inertia::render('Transfers/Index', [
            'transfers' => $transfers,
            'locations' => Location::query()->where('is_active', true)->orderByDesc('is_central_warehouse')->get(),
            'vehicles' => Vehicle::query()->where('is_active', true)->orderBy('name')->get(),
            'products' => $products,
            'stocksByLocation' => $stocksByLocation,
        ]);
    }

    public function store(Request $request, StockTransferService $service): RedirectResponse
    {
        $validated = $request->validate([
            'from_location_id' => ['required', 'exists:locations,id'],
            'to_location_id' => ['required', 'exists:locations,id', 'different:from_location_id'],
            'vehicle_id' => ['nullable', 'exists:vehicles,id'],
            'driver_name' => ['nullable', 'string', 'max:120'],
            'vehicle_snapshot' => ['nullable', 'string', 'max:180'],
            'dispatched_at' => ['nullable', 'date'],
            'dispatch_immediately' => ['boolean'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.presentation_id' => ['required', 'exists:product_presentations,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $transfer = $service->createTransfer($validated, $userId);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['transfer' => $e->getMessage()]);
        }

        return back()->with('success', "Traspaso {$transfer->folio} registrado.");
    }

    public function dispatch(Request $request, StockTransfer $transfer, StockTransferService $service): RedirectResponse
    {
        $validated = $request->validate([
            'vehicle_id' => ['nullable', 'exists:vehicles,id'],
            'driver_name' => ['nullable', 'string', 'max:120'],
            'vehicle_snapshot' => ['nullable', 'string', 'max:180'],
            'dispatched_at' => ['nullable', 'date'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->dispatch($transfer, $userId, $validated);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['transfer' => $e->getMessage()]);
        }

        return back()->with('success', "Traspaso {$transfer->folio} enviado (En Tránsito).");
    }

    public function receive(Request $request, StockTransfer $transfer, StockTransferService $service): RedirectResponse
    {
        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->receive($transfer, $userId);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['transfer' => $e->getMessage()]);
        }

        return back()->with('success', "Traspaso {$transfer->folio} recibido en sucursal.");
    }
}
