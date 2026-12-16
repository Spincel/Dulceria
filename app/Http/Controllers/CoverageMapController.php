<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Location;
use App\Models\Product;
use App\Models\Zone;
use App\Models\ZoneOrder;
use App\Models\ZoneOrderItem;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CoverageMapController extends Controller
{
    public function index(Request $request): Response
    {
        $zoneId = $request->integer('zone_id');
        $productId = $request->integer('product_id');
        $days = $request->integer('days');

        $warehouse = Location::where('is_central_warehouse', true)->first() ?? Location::first();

        $since = $days > 0 ? now()->subDays($days) : null;

        $customers = Customer::query()
            ->with('zone')
            ->where('is_active', true)
            ->when($zoneId > 0, fn ($q) => $q->where('zone_id', $zoneId))
            ->orderBy('name')
            ->get();

        $ordersQuery = ZoneOrder::query()
            ->where('status', '!=', 'cancelled')
            ->when($zoneId > 0, fn ($q) => $q->where('zone_id', $zoneId))
            ->when($since, fn ($q) => $q->where('ordered_at', '>=', $since));

        $orderIds = $ordersQuery->pluck('id');

        // Ventas por cliente (total o filtradas por producto)
        $customerStats = [];
        $zoneStats = [];
        $globalProducts = [];

        $items = ZoneOrderItem::query()
            ->with(['order:id,customer_id,zone_id,total_amount', 'product:id,name,sku,base_unit_name', 'presentation:id,name'])
            ->whereIn('zone_order_id', $orderIds)
            ->when($productId > 0, fn ($q) => $q->where('product_id', $productId))
            ->get();

        $ordersByCustomer = ZoneOrder::query()
            ->whereIn('id', $orderIds)
            ->selectRaw('customer_id, COUNT(*) as orders_count, SUM(total_amount) as total_sales')
            ->groupBy('customer_id')
            ->get()
            ->keyBy('customer_id');

        foreach ($items as $item) {
            $cid = (int) $item->order?->customer_id;
            $zid = (int) ($item->order?->zone_id ?? 0);
            $pid = (int) $item->product_id;
            $pname = $item->product?->name ?? 'Producto';
            $units = (int) ($item->base_quantity_picked > 0 ? $item->base_quantity_picked : $item->base_quantity_ordered);
            $sales = (float) $item->subtotal;

            if (! isset($customerStats[$cid])) {
                $customerStats[$cid] = ['product_sales' => 0.0, 'product_units' => 0, 'products' => []];
            }
            $customerStats[$cid]['product_sales'] += $sales;
            $customerStats[$cid]['product_units'] += $units;
            if (! isset($customerStats[$cid]['products'][$pid])) {
                $customerStats[$cid]['products'][$pid] = ['product_id' => $pid, 'name' => $pname, 'units' => 0, 'sales' => 0.0];
            }
            $customerStats[$cid]['products'][$pid]['units'] += $units;
            $customerStats[$cid]['products'][$pid]['sales'] += $sales;

            if (! isset($zoneStats[$zid])) {
                $zoneStats[$zid] = ['sales' => 0.0, 'units' => 0, 'products' => []];
            }
            $zoneStats[$zid]['sales'] += $sales;
            $zoneStats[$zid]['units'] += $units;
            if (! isset($zoneStats[$zid]['products'][$pid])) {
                $zoneStats[$zid]['products'][$pid] = ['product_id' => $pid, 'name' => $pname, 'units' => 0, 'sales' => 0.0];
            }
            $zoneStats[$zid]['products'][$pid]['units'] += $units;
            $zoneStats[$zid]['products'][$pid]['sales'] += $sales;

            if (! isset($globalProducts[$pid])) {
                $globalProducts[$pid] = [
                    'product_id' => $pid,
                    'name' => $pname,
                    'sku' => $item->product?->sku,
                    'base_unit_name' => $item->product?->base_unit_name,
                    'units' => 0,
                    'sales' => 0.0,
                ];
            }
            $globalProducts[$pid]['units'] += $units;
            $globalProducts[$pid]['sales'] += $sales;
        }

        $mappedCustomers = $customers->map(function (Customer $c) use ($ordersByCustomer, $customerStats, $productId) {
            $orderAgg = $ordersByCustomer->get($c->id);
            $cStat = $customerStats[$c->id] ?? ['product_sales' => 0.0, 'product_units' => 0, 'products' => []];
            $topProducts = collect($cStat['products'])
                ->sortByDesc('sales')
                ->take(3)
                ->values();

            $salesValue = $productId > 0
                ? round((float) $cStat['product_sales'], 2)
                : round((float) ($orderAgg->total_sales ?? $cStat['product_sales'] ?? 0), 2);

            return [
                'id' => $c->id,
                'name' => $c->name,
                'business_type' => $c->business_type,
                'contact_name' => $c->contact_name,
                'phone' => $c->phone,
                'zone_id' => $c->zone_id,
                'zone_name' => $c->zone?->name ?? 'Sin zona',
                'address' => $c->address,
                'latitude' => $c->latitude !== null ? (float) $c->latitude : null,
                'longitude' => $c->longitude !== null ? (float) $c->longitude : null,
                'orders_count' => (int) ($orderAgg->orders_count ?? 0),
                'total_sales' => $salesValue,
                'units_sold' => (int) $cStat['product_units'],
                'top_products' => $topProducts,
            ];
        })->values();

        $zones = Zone::where('is_active', true)->orderBy('name')->get()->map(function (Zone $z) use ($mappedCustomers, $zoneStats) {
            $zCustomers = $mappedCustomers->where('zone_id', $z->id);
            $zStat = $zoneStats[$z->id] ?? ['sales' => 0.0, 'units' => 0, 'products' => []];

            return [
                'id' => $z->id,
                'name' => $z->name,
                'code' => $z->code,
                'customers_count' => $zCustomers->count(),
                'geolocated_count' => $zCustomers->filter(fn ($c) => $c['latitude'] && $c['longitude'])->count(),
                'orders_count' => $zCustomers->sum('orders_count'),
                'total_sales' => round((float) $zCustomers->sum('total_sales'), 2),
                'units_sold' => (int) $zStat['units'],
                'top_products' => collect($zStat['products'])->sortByDesc('sales')->take(3)->values(),
            ];
        })->sortByDesc('total_sales')->values();

        $topProductsList = collect($globalProducts)
            ->sortByDesc('sales')
            ->take(10)
            ->values();

        return Inertia::render('Map/CoverageHeatmap', [
            'warehouse' => $warehouse ? [
                'name' => $warehouse->name,
                'address' => $warehouse->address,
                'latitude' => $warehouse->latitude !== null ? (float) $warehouse->latitude : 20.66682,
                'longitude' => $warehouse->longitude !== null ? (float) $warehouse->longitude : -103.3502,
            ] : null,
            'customers' => $mappedCustomers,
            'zones' => $zones,
            'products' => Product::where('is_active', true)->orderBy('name')->get(['id', 'name', 'sku']),
            'topProducts' => $topProductsList,
            'summary' => [
                'total_customers' => $mappedCustomers->count(),
                'geolocated_customers' => $mappedCustomers->filter(fn ($c) => $c['latitude'] && $c['longitude'])->count(),
                'total_sales' => round((float) $mappedCustomers->sum('total_sales'), 2),
                'total_orders' => (int) $mappedCustomers->sum('orders_count'),
                'total_units' => (int) $mappedCustomers->sum('units_sold'),
            ],
            'filters' => [
                'zone_id' => $zoneId ?: '',
                'product_id' => $productId ?: '',
                'days' => $days ?: 0,
            ],
        ]);
    }
}
