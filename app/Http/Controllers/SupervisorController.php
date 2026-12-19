<?php

namespace App\Http\Controllers;

use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\PosSale;
use App\Models\PosSaleItem;
use App\Models\PosSession;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SupervisorController extends Controller
{
    /**
     * Panel Supervisor unificado:
     * - Admin del Sistema / Gerente General: ve TODAS las sucursales, sus ventas de hoy,
     *   cajas/cajeras en vivo, alertas críticas, resurtidos y estadísticas ABC / sugerencias a proveedor.
     * - Gerente de Sucursal: ve únicamente SU sucursal con sus cajeras/cajeros, ventas y alertas.
     * - Estadísticas y Pedidos (Matriz): ve todas las sucursales con foco en rotación ABC,
     *   pedidos de sucursales y sugerencia de compra consolidada a proveedores.
     */
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $canViewAll = $user->canViewAllLocations();

        $locations = Location::query()
            ->where('is_active', true)
            ->when(! $canViewAll && $user->location_id, fn ($q) => $q->where('id', $user->location_id))
            ->orderByDesc('is_central_warehouse')
            ->orderBy('name')
            ->get();

        $locationIds = $locations->pluck('id')->all();
        $todayStart = now()->startOfDay();

        // Ventas de hoy agrupadas por ubicación
        $todaySalesByLoc = PosSale::query()
            ->whereIn('location_id', $locationIds)
            ->where('status', 'completed')
            ->where('sold_at', '>=', $todayStart)
            ->select(
                'location_id',
                DB::raw('COUNT(*) as tickets_count'),
                DB::raw('SUM(total_amount) as total_sales'),
                DB::raw('SUM(cash_amount) as cash_total'),
                DB::raw('SUM(card_amount) as card_total'),
                DB::raw('SUM(transfer_amount) as transfer_total')
            )
            ->groupBy('location_id')
            ->get()
            ->keyBy('location_id');

        $pendingTransfersByLoc = PosSale::query()
            ->whereIn('location_id', $locationIds)
            ->where('payment_verification_status', 'pending_verification')
            ->select('location_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('location_id')
            ->pluck('cnt', 'location_id');

        $discrepanciesByLoc = PosSale::query()
            ->whereIn('location_id', $locationIds)
            ->where('has_stock_discrepancy', true)
            ->select('location_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('location_id')
            ->pluck('cnt', 'location_id');

        $lowStockByLoc = InventoryStock::query()
            ->whereIn('location_id', $locationIds)
            ->where('min_stock', '>', 0)
            ->whereColumn('quantity_on_hand', '<=', 'min_stock')
            ->select('location_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('location_id')
            ->pluck('cnt', 'location_id');

        $restockReqByLoc = StockTransfer::query()
            ->whereIn('to_location_id', $locationIds)
            ->where('status', 'requested')
            ->select('to_location_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('to_location_id')
            ->pluck('cnt', 'to_location_id');

        $inTransitByLoc = StockTransfer::query()
            ->whereIn('to_location_id', $locationIds)
            ->where('status', 'in_transit')
            ->select('to_location_id', DB::raw('COUNT(*) as cnt'))
            ->groupBy('to_location_id')
            ->pluck('cnt', 'to_location_id');

        $allTerminals = PosTerminal::query()
            ->with('currentUser')
            ->whereIn('location_id', $locationIds)
            ->where('is_active', true)
            ->orderBy('is_backup')
            ->orderBy('code')
            ->get()
            ->groupBy('location_id');

        $openSessionsByTerminal = PosSession::query()
            ->with('user')
            ->whereIn('location_id', $locationIds)
            ->where('status', 'open')
            ->get()
            ->keyBy('pos_terminal_id');

        $cashiersByLoc = User::query()
            ->with('roles')
            ->whereIn('location_id', $locationIds)
            ->where('is_active', true)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['cajero', 'gerente_sucursal']))
            ->orderBy('name')
            ->get()
            ->groupBy('location_id');

        $branches = $locations->map(function (Location $loc) use (
            $todaySalesByLoc,
            $pendingTransfersByLoc,
            $discrepanciesByLoc,
            $lowStockByLoc,
            $restockReqByLoc,
            $inTransitByLoc,
            $allTerminals,
            $openSessionsByTerminal,
            $cashiersByLoc
        ) {
            $sales = $todaySalesByLoc->get($loc->id);
            $terms = ($allTerminals->get($loc->id) ?? collect())->map(function (PosTerminal $t) use ($openSessionsByTerminal) {
                $sess = $openSessionsByTerminal->get($t->id);

                return [
                    'id' => $t->id,
                    'code' => $t->code,
                    'name' => $t->name,
                    'device_type' => $t->device_type,
                    'is_backup' => (bool) $t->is_backup,
                    'connection_status' => $t->connectionStatus(),
                    'pending_sync_count' => (int) $t->pending_sync_count,
                    'last_seen_human' => $t->last_seen_at?->diffForHumans(),
                    'current_user_name' => $sess?->user?->name ?? $t->currentUser?->name,
                    'session_open' => $sess !== null,
                    'session_mode' => $sess?->session_mode,
                    'is_contingency' => (bool) ($sess?->is_contingency ?? false),
                    'sales_count' => $sess ? (int) $sess->sales_count : 0,
                    'expected_cash' => $sess ? (float) $sess->expected_cash_amount : 0.0,
                ];
            })->values();

            $staff = ($cashiersByLoc->get($loc->id) ?? collect())->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->roles->first()?->name ?? 'cajero',
                'last_login_at' => $u->last_login_at?->diffForHumans(),
            ])->values();

            return [
                'id' => $loc->id,
                'code' => $loc->code,
                'name' => $loc->name,
                'type' => $loc->type,
                'is_central_warehouse' => (bool) $loc->is_central_warehouse,
                'allows_pos' => (bool) $loc->allows_pos,
                'today_tickets' => (int) ($sales->tickets_count ?? 0),
                'today_total' => (float) ($sales->total_sales ?? 0),
                'today_cash' => (float) ($sales->cash_total ?? 0),
                'today_card' => (float) ($sales->card_total ?? 0),
                'today_transfer' => (float) ($sales->transfer_total ?? 0),
                'pending_transfers' => (int) ($pendingTransfersByLoc->get($loc->id) ?? 0),
                'discrepancies' => (int) ($discrepanciesByLoc->get($loc->id) ?? 0),
                'low_stock_count' => (int) ($lowStockByLoc->get($loc->id) ?? 0),
                'restock_requested' => (int) ($restockReqByLoc->get($loc->id) ?? 0),
                'in_transit_count' => (int) ($inTransitByLoc->get($loc->id) ?? 0),
                'terminals' => $terms,
                'terminals_online' => $terms->where('connection_status', 'online')->count(),
                'terminals_syncing' => $terms->where('connection_status', 'syncing')->count(),
                'terminals_offline' => $terms->where('connection_status', 'offline')->count(),
                'terminals_contingency' => $terms->where('is_contingency', true)->count(),
                'staff' => $staff,
            ];
        })->values();

        // Estadísticas ABC y sugerencia consolidada de compra a proveedores (últimos 30 días)
        $sold30 = PosSaleItem::query()
            ->join('pos_sales', 'pos_sales.id', '=', 'pos_sale_items.pos_sale_id')
            ->whereIn('pos_sales.location_id', $locationIds)
            ->where('pos_sales.status', 'completed')
            ->where('pos_sales.sold_at', '>=', now()->subDays(30))
            ->select(
                'pos_sale_items.product_id',
                DB::raw('SUM(pos_sale_items.base_quantity) as units_sold'),
                DB::raw('SUM(pos_sale_items.subtotal) as revenue')
            )
            ->groupBy('pos_sale_items.product_id')
            ->get()
            ->keyBy('product_id');

        $globalStockByProd = InventoryStock::query()
            ->whereIn('location_id', $locationIds)
            ->select('product_id', DB::raw('SUM(quantity_on_hand) as total_on_hand'))
            ->groupBy('product_id')
            ->pluck('total_on_hand', 'product_id');

        $totalRevenue = max(0.01, (float) $sold30->sum('revenue'));

        $abcRows = Product::query()
            ->with(['category', 'presentations'])
            ->where('is_active', true)
            ->get()
            ->map(function (Product $p) use ($sold30, $globalStockByProd) {
                $row = $sold30->get($p->id);
                $revenue = (float) ($row->revenue ?? 0);
                $unitsSold = (int) ($row->units_sold ?? 0);
                $costTotal = $unitsSold * (float) $p->base_cost;
                $profit = round($revenue - $costTotal, 2);
                $onHand = (int) ($globalStockByProd->get($p->id) ?? 0);
                $avgDaily = round($unitsSold / 30, 2);
                $daysLeft = $avgDaily > 0 ? round(max(0, $onHand) / $avgDaily, 1) : null;
                $target21d = $avgDaily > 0 ? (int) ceil($avgDaily * 21) : (int) $p->min_stock_global;
                $suggestBuyBase = max(0, $target21d - max(0, $onHand));

                $purchasePres = $p->presentations->firstWhere('is_default_purchase', true)
                    ?? $p->presentations->sortByDesc('conversion_factor')->first();
                $suggestBuyBoxes = ($purchasePres && $suggestBuyBase > 0)
                    ? (int) ceil($suggestBuyBase / max(1, $purchasePres->conversion_factor))
                    : 0;

                return [
                    'product_id' => $p->id,
                    'sku' => $p->sku,
                    'name' => $p->name,
                    'category_name' => $p->category?->name,
                    'units_sold_30d' => $unitsSold,
                    'revenue_30d' => round($revenue, 2),
                    'profit_30d' => $profit,
                    'stock_total' => $onHand,
                    'days_left' => $daysLeft,
                    'needs_supplier_order' => $suggestBuyBoxes > 0 && ($onHand <= $p->min_stock_global || ($daysLeft !== null && $daysLeft <= 10)),
                    'suggest_buy_qty' => $suggestBuyBoxes,
                    'suggest_buy_unit' => $purchasePres?->name ?? $p->base_unit_name,
                ];
            })
            ->sortByDesc('revenue_30d')
            ->values();

        $cumulative = 0.0;
        $abcProducts = $abcRows->map(function (array $row) use (&$cumulative, $totalRevenue) {
            $cumulative += ($row['revenue_30d'] / $totalRevenue) * 100;
            $row['abc_class'] = $row['revenue_30d'] <= 0 ? 'C' : ($cumulative <= 80 ? 'A' : ($cumulative <= 95 ? 'B' : 'C'));

            return $row;
        })->values();

        $supplierSuggestions = $abcProducts->where('needs_supplier_order', true)->values();

        $zoneSellersCount = $canViewAll
            ? User::where('is_active', true)->whereHas('roles', fn ($q) => $q->where('name', 'vendedor_zona'))->count()
            : 0;

        $globalTotals = [
            'today_total' => round((float) $branches->sum('today_total'), 2),
            'today_tickets' => (int) $branches->sum('today_tickets'),
            'today_cash' => round((float) $branches->sum('today_cash'), 2),
            'today_card' => round((float) $branches->sum('today_card'), 2),
            'today_transfer' => round((float) $branches->sum('today_transfer'), 2),
            'terminals_online' => (int) $branches->sum('terminals_online'),
            'terminals_syncing' => (int) $branches->sum('terminals_syncing'),
            'terminals_offline' => (int) $branches->sum('terminals_offline'),
            'terminals_contingency' => (int) $branches->sum('terminals_contingency'),
            'pending_transfers' => (int) $branches->sum('pending_transfers'),
            'discrepancies' => (int) $branches->sum('discrepancies'),
            'low_stock_total' => (int) $branches->sum('low_stock_count'),
            'restock_requested' => (int) $branches->sum('restock_requested'),
            'supplier_suggestions_count' => $supplierSuggestions->count(),
            'zone_sellers_count' => $zoneSellersCount,
        ];

        return Inertia::render('Supervisor/Index', [
            'canViewAll' => $canViewAll,
            'canManageUsers' => $user->canManageUsers(),
            'canManageLocations' => $user->canManageLocations(),
            'isStatsRole' => $user->isStatsAndOrders(),
            'globalTotals' => $globalTotals,
            'branches' => $branches,
            'abcProducts' => $abcProducts->take(30)->values(),
            'supplierSuggestions' => $supplierSuggestions->take(30)->values(),
        ]);
    }
}
