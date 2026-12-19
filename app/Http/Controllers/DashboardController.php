<?php

namespace App\Http\Controllers;

use App\Models\InventoryBatch;
use App\Models\InventoryMovement;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\PurchaseReceipt;
use App\Models\StockTransfer;
use App\Services\AlertService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function index(Request $request, AlertService $alertService): Response|RedirectResponse
    {
        $user = $request->user();
        if ($user) {
            if ($user->hasRole('cajero') && ! $user->hasAnyRole(['admin', 'gerente_general', 'gerente_sucursal'])) {
                return redirect('/pos');
            }
            if ($user->hasRole('vendedor_zona') && ! $user->hasAnyRole(['admin', 'gerente_general', 'gerente_sucursal'])) {
                return redirect('/zona');
            }
            if ($user->hasAnyRole(['surtidor', 'repartidor']) && ! $user->hasAnyRole(['admin', 'gerente_general', 'gerente_sucursal', 'almacen_jefe'])) {
                return redirect('/warehouse/fulfillment');
            }
            if ($user->isBranchManager() && ! $user->hasAnyRole(['admin', 'gerente_general'])) {
                return redirect('/supervisor');
            }
        }

        $locations = Location::query()->where('is_active', true)->orderByDesc('is_central_warehouse')->get();

        $totalProducts = Product::query()->where('is_active', true)->count();

        $locationMetrics = Location::query()
            ->where('locations.is_active', true)
            ->leftJoin('inventory_stocks', 'locations.id', '=', 'inventory_stocks.location_id')
            ->leftJoin('products', 'products.id', '=', 'inventory_stocks.product_id')
            ->groupBy('locations.id', 'locations.name', 'locations.code', 'locations.is_central_warehouse')
            ->orderByDesc('locations.is_central_warehouse')
            ->orderBy('locations.name')
            ->select([
                'locations.id',
                'locations.name',
                'locations.code',
                'locations.is_central_warehouse',
                DB::raw('COALESCE(SUM(inventory_stocks.quantity_on_hand), 0) as total_units'),
                DB::raw('COALESCE(SUM(inventory_stocks.quantity_on_hand * products.base_cost), 0) as total_value'),
            ])
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'name' => $row->name,
                'code' => $row->code,
                'is_central_warehouse' => (bool) $row->is_central_warehouse,
                'total_units' => (int) $row->total_units,
                'total_value' => round((float) $row->total_value, 2),
            ]);

        $warehouseValue = (float) $locationMetrics->where('is_central_warehouse', true)->sum('total_value');
        $branchesValue = (float) $locationMetrics->where('is_central_warehouse', false)->sum('total_value');
        $totalNetworkValue = round($warehouseValue + $branchesValue, 2);

        $categoryMetrics = DB::table('inventory_stocks')
            ->join('products', 'products.id', '=', 'inventory_stocks.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->where('products.is_active', true)
            ->groupBy('categories.id', 'categories.name')
            ->select([
                DB::raw("COALESCE(categories.name, 'Sin categoría') as name"),
                DB::raw('COALESCE(SUM(inventory_stocks.quantity_on_hand), 0) as total_units'),
                DB::raw('COALESCE(SUM(inventory_stocks.quantity_on_hand * products.base_cost), 0) as total_value'),
            ])
            ->orderByDesc('total_value')
            ->get()
            ->map(fn ($row) => [
                'name' => $row->name,
                'total_units' => (int) $row->total_units,
                'total_value' => round((float) $row->total_value, 2),
            ]);

        // Actividad diaria de los últimos 7 días
        $days = collect(range(6, 0))->map(fn (int $offset) => now()->subDays($offset)->toDateString());
        $dailyRaw = InventoryMovement::query()
            ->whereDate('created_at', '>=', now()->subDays(6)->toDateString())
            ->select([
                DB::raw('DATE(created_at) as day'),
                DB::raw('SUM(CASE WHEN base_qty_delta > 0 THEN base_qty_delta ELSE 0 END) as entries_units'),
                DB::raw('SUM(CASE WHEN base_qty_delta < 0 THEN ABS(base_qty_delta) ELSE 0 END) as exits_units'),
                DB::raw('COUNT(*) as movements_count'),
            ])
            ->groupBy('day')
            ->get()
            ->keyBy('day');

        $movementsChart = $days->map(function (string $date) use ($dailyRaw) {
            $row = $dailyRaw->get($date);

            return [
                'date' => $date,
                'label' => date('d/m', strtotime($date)),
                'entries_units' => (int) ($row->entries_units ?? 0),
                'exits_units' => (int) ($row->exits_units ?? 0),
                'movements_count' => (int) ($row->movements_count ?? 0),
            ];
        })->values();

        $inTransitTransfers = StockTransfer::query()->where('status', 'in_transit')->count();
        $recentReceiptsCount = PurchaseReceipt::query()
            ->where('status', 'received')
            ->whereDate('received_date', '>=', now()->subDays(7))
            ->count();

        $alerts = $alertService->getSummary(12);

        $expiringBatches = InventoryBatch::query()
            ->with(['product', 'location'])
            ->whereNotNull('expires_at')
            ->where('quantity_remaining', '>', 0)
            ->whereDate('expires_at', '<=', now()->addDays(60))
            ->orderBy('expires_at')
            ->limit(6)
            ->get()
            ->map(fn (InventoryBatch $batch) => [
                'id' => $batch->id,
                'product_name' => $batch->product->name,
                'location_name' => $batch->location->name,
                'batch_code' => $batch->batch_code,
                'expires_at' => $batch->expires_at?->format('d/m/Y'),
                'quantity_remaining' => $batch->quantity_remaining,
                'base_unit_name' => $batch->product->base_unit_name,
            ]);

        $recentMovements = InventoryMovement::query()
            ->with(['product', 'location', 'presentation'])
            ->latest('id')
            ->limit(10)
            ->get()
            ->map(fn (InventoryMovement $m) => [
                'id' => $m->id,
                'movement_type' => $m->movement_type,
                'product_name' => $m->product->name,
                'location_name' => $m->location->name,
                'presentation_name' => $m->presentation?->name ?? $m->product->base_unit_name,
                'presentation_qty' => $m->presentation_qty,
                'base_qty_delta' => $m->base_qty_delta,
                'balance_after' => $m->balance_after,
                'notes' => $m->notes,
                'created_at' => $m->created_at?->format('d/m/Y H:i'),
            ]);

        return Inertia::render('Dashboard', [
            'appName' => config('app.name'),
            'refreshedAt' => now()->format('H:i:s'),
            'stats' => [
                'locationsCount' => $locations->count(),
                'totalProducts' => $totalProducts,
                'warehouseValue' => round($warehouseValue, 2),
                'branchesValue' => round($branchesValue, 2),
                'totalNetworkValue' => $totalNetworkValue,
                'inTransitTransfers' => $inTransitTransfers,
                'recentReceiptsCount' => $recentReceiptsCount,
                'alertsCount' => $alerts['count'],
            ],
            'locationMetrics' => $locationMetrics,
            'categoryMetrics' => $categoryMetrics,
            'movementsChart' => $movementsChart,
            'alerts' => $alerts['items'],
            'expiringBatches' => $expiringBatches,
            'recentMovements' => $recentMovements,
        ]);
    }
}
