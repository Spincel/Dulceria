<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\OrderPayment;
use App\Models\Product;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Zone;
use App\Models\ZoneOrder;
use App\Services\ZoneOrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

class ZoneOrderController extends Controller
{
    public function zonaApp(): Response
    {
        $warehouse = Location::where('is_central_warehouse', true)->first() ?? Location::first();
        $warehouseId = $warehouse?->id;

        $stocks = $warehouseId
            ? InventoryStock::where('location_id', $warehouseId)->get()->keyBy('product_id')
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

        $customers = Customer::query()
            ->with('zone')
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'business_type' => $c->business_type,
                'contact_name' => $c->contact_name,
                'zone_id' => $c->zone_id,
                'zone_name' => $c->zone?->name,
                'phone' => $c->phone,
                'rfc' => $c->rfc,
                'address' => $c->address,
                'latitude' => $c->latitude !== null ? (float) $c->latitude : null,
                'longitude' => $c->longitude !== null ? (float) $c->longitude : null,
                'price_tier' => $c->price_tier,
                'credit_limit' => (float) $c->credit_limit,
                'current_balance' => (float) $c->current_balance,
            ]);

        $recentOrders = $this->formatOrders(
            ZoneOrder::query()
                ->with(['customer', 'zone', 'sellerAssignedZone', 'warehouseLocation', 'items.product', 'items.presentation', 'payments'])
                ->latest('id')
                ->limit(25)
                ->get()
        );

        return Inertia::render('Zona/App', [
            'warehouseName' => $warehouse?->name ?? 'Almacén General',
            'warehouseId' => $warehouseId,
            'warehouse' => $warehouse ? [
                'id' => $warehouse->id,
                'name' => $warehouse->name,
                'address' => $warehouse->address,
                'latitude' => $warehouse->latitude !== null ? (float) $warehouse->latitude : 20.66682,
                'longitude' => $warehouse->longitude !== null ? (float) $warehouse->longitude : -103.3502,
            ] : null,
            'zones' => Zone::where('is_active', true)->orderBy('name')->get(),
            'customers' => $customers,
            'products' => $products,
            'recentOrders' => $recentOrders,
        ]);
    }

    public function fulfillment(): Response
    {
        $warehouse = Location::where('is_central_warehouse', true)->first() ?? Location::first();

        $orders = ZoneOrder::query()
            ->with(['customer', 'zone', 'sellerAssignedZone', 'warehouseLocation', 'vehicle', 'items.product.presentations', 'items.presentation', 'payments'])
            ->whereIn('status', ['confirmed', 'picking', 'ready_for_route', 'in_delivery'])
            ->orderByRaw("CASE status WHEN 'confirmed' THEN 1 WHEN 'picking' THEN 2 WHEN 'ready_for_route' THEN 3 WHEN 'in_delivery' THEN 4 ELSE 5 END")
            ->latest('id')
            ->get();

        return Inertia::render('Warehouse/Fulfillment', [
            'orders' => $this->formatOrders($orders),
            'vehicles' => Vehicle::where('is_active', true)->orderBy('name')->get(),
            'warehouse' => $warehouse ? [
                'id' => $warehouse->id,
                'name' => $warehouse->name,
                'address' => $warehouse->address,
                'latitude' => $warehouse->latitude !== null ? (float) $warehouse->latitude : 20.66682,
                'longitude' => $warehouse->longitude !== null ? (float) $warehouse->longitude : -103.3502,
            ] : null,
        ]);
    }

    public function orders(Request $request): Response
    {
        $warehouse = Location::where('is_central_warehouse', true)->first() ?? Location::first();
        $status = (string) $request->string('status');
        $paymentStatus = (string) $request->string('payment_status');

        $orders = ZoneOrder::query()
            ->with(['customer', 'zone', 'sellerAssignedZone', 'warehouseLocation', 'vehicle', 'items.product', 'items.presentation', 'payments'])
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($paymentStatus !== '', fn ($q) => $q->where('payment_status', $paymentStatus))
            ->latest('id')
            ->limit(60)
            ->get();

        return Inertia::render('Orders/Index', [
            'orders' => $this->formatOrders($orders),
            'warehouse' => $warehouse ? [
                'id' => $warehouse->id,
                'name' => $warehouse->name,
                'address' => $warehouse->address,
                'latitude' => $warehouse->latitude !== null ? (float) $warehouse->latitude : 20.66682,
                'longitude' => $warehouse->longitude !== null ? (float) $warehouse->longitude : -103.3502,
            ] : null,
            'filters' => [
                'status' => $status,
                'payment_status' => $paymentStatus,
            ],
        ]);
    }

    public function collections(Request $request): Response
    {
        $search = trim((string) $request->string('search'));
        $paymentStatus = (string) $request->string('payment_status', 'receivable');
        $customerId = $request->integer('customer_id');

        $orders = ZoneOrder::query()
            ->with(['customer', 'zone', 'sellerAssignedZone', 'warehouseLocation', 'vehicle', 'items.product', 'items.presentation', 'payments'])
            ->where('status', '!=', 'cancelled')
            ->when($paymentStatus === 'receivable', fn ($q) => $q->whereIn('payment_status', ['pending', 'partial']))
            ->when(in_array($paymentStatus, ['pending', 'partial', 'paid'], true), fn ($q) => $q->where('payment_status', $paymentStatus))
            ->when($customerId > 0, fn ($q) => $q->where('customer_id', $customerId))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('folio', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$search}%"));
                });
            })
            ->latest('id')
            ->limit(80)
            ->get();

        $debtorCustomers = Customer::query()
            ->with('zone')
            ->where('current_balance', '>', 0)
            ->orderByDesc('current_balance')
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'contact_name' => $c->contact_name,
                'phone' => $c->phone,
                'zone_name' => $c->zone?->name ?? 'Sin zona',
                'credit_limit' => (float) $c->credit_limit,
                'current_balance' => (float) $c->current_balance,
            ]);

        $recentPayments = OrderPayment::query()
            ->with(['order:id,folio', 'customer:id,name'])
            ->latest('paid_at')
            ->limit(25)
            ->get()
            ->map(fn (OrderPayment $p) => [
                'id' => $p->id,
                'folio' => $p->order?->folio,
                'customer_name' => $p->customer?->name,
                'method' => $p->method,
                'amount' => (float) $p->amount,
                'reference' => $p->reference,
                'notes' => $p->notes,
                'paid_at' => $p->paid_at?->format('d/m/Y H:i'),
            ]);

        return Inertia::render('Collections/Index', [
            'orders' => $this->formatOrders($orders),
            'debtorCustomers' => $debtorCustomers,
            'recentPayments' => $recentPayments,
            'summary' => [
                'total_receivable' => round((float) ZoneOrder::where('status', '!=', 'cancelled')->sum('balance_due'), 2),
                'collected_today' => round((float) OrderPayment::whereDate('paid_at', today())->sum('amount'), 2),
                'pending_orders_count' => ZoneOrder::where('status', '!=', 'cancelled')->whereIn('payment_status', ['pending', 'partial'])->count(),
                'debtor_customers_count' => $debtorCustomers->count(),
            ],
            'filters' => [
                'search' => $search,
                'payment_status' => $paymentStatus,
                'customer_id' => $customerId ?: '',
            ],
        ]);
    }

    public function storeOrder(Request $request, ZoneOrderService $service): RedirectResponse
    {
        $validated = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            'customer_id' => ['required', 'exists:customers,id'],
            'warehouse_location_id' => ['nullable', 'exists:locations,id'],
            'seller_assigned_zone_id' => ['nullable', 'exists:zones,id'],
            'is_cross_zone' => ['nullable', 'boolean'],
            'cross_zone_reason' => ['nullable', 'string', 'max:180'],
            'payment_terms' => ['required', 'in:cash,transfer,credit'],
            'initial_payment' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:cash,transfer,card'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.presentation_id' => ['required', 'exists:product_presentations,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');
        $result = $service->createOrSyncOrder($validated, $userId);

        $msg = "Pedido {$result['order']->folio} enviado a Almacén General para surtido.";
        if (! empty($result['warnings'])) {
            $msg .= ' Aviso: '.implode(' ', $result['warnings']);
        }

        return back()->with('success', $msg);
    }

    public function startPicking(Request $request, ZoneOrder $order, ZoneOrderService $service): RedirectResponse
    {
        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->startPicking($order, $userId);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        return back()->with('success', "Pedido {$order->folio} marcado En Surtido.");
    }

    public function completePicking(Request $request, ZoneOrder $order, ZoneOrderService $service): RedirectResponse
    {
        $validated = $request->validate([
            'items' => ['nullable', 'array'],
            'items.*.id' => ['required', 'integer'],
            'items.*.quantity_picked' => ['required', 'integer', 'min:0'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->completePicking($order, $userId, $validated['items'] ?? []);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        return back()->with('success', "Pedido {$order->folio} surtido y Listo para Ruta.");
    }

    public function dispatchOrder(Request $request, ZoneOrder $order, ZoneOrderService $service): RedirectResponse
    {
        $validated = $request->validate([
            'vehicle_id' => ['nullable', 'exists:vehicles,id'],
            'driver_name' => ['nullable', 'string', 'max:120'],
            'vehicle_snapshot' => ['nullable', 'string', 'max:180'],
            'dispatched_at' => ['nullable', 'date'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->dispatchToRoute($order, $validated, $userId);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        return back()->with('success', "Pedido {$order->folio} salió a entrega.");
    }

    public function deliverOrder(Request $request, ZoneOrder $order, ZoneOrderService $service): RedirectResponse
    {
        $validated = $request->validate([
            'received_by_name' => ['required', 'string', 'max:120'],
            'delivery_signature' => ['nullable', 'string'],
            'payment_amount' => ['nullable', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'in:cash,transfer,card'],
            'payment_reference' => ['nullable', 'string', 'max:120'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->markDelivered($order, $validated, $userId);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        return back()->with('success', "Entrega confirmada para pedido {$order->folio}.");
    }

    public function recordPayment(Request $request, ZoneOrder $order, ZoneOrderService $service): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'method' => ['required', 'in:cash,transfer,card'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->recordPayment($order, $validated, $userId);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['payment' => $e->getMessage()]);
        }

        return back()->with('success', "Abono registrado al pedido {$order->folio}.");
    }

    public function cancelOrder(Request $request, ZoneOrder $order, ZoneOrderService $service): RedirectResponse
    {
        $userId = $request->user()?->id ?? User::query()->value('id');

        try {
            $service->cancelOrder($order, $userId);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['order' => $e->getMessage()]);
        }

        return back()->with('success', "Pedido {$order->folio} cancelado y stock liberado.");
    }

    private function formatOrders($orders)
    {
        return $orders->map(fn (ZoneOrder $o) => [
            'id' => $o->id,
            'folio' => $o->folio,
            'client_uuid' => $o->client_uuid,
            'customer_id' => $o->customer_id,
            'customer_name' => $o->customer?->name,
            'customer_contact' => $o->customer?->contact_name,
            'customer_address' => $o->customer?->address,
            'customer_phone' => $o->customer?->phone,
            'customer_rfc' => $o->customer?->rfc,
            'customer_latitude' => $o->customer?->latitude !== null ? (float) $o->customer->latitude : null,
            'customer_longitude' => $o->customer?->longitude !== null ? (float) $o->customer->longitude : null,
            'warehouse_name' => $o->warehouseLocation?->name ?? 'Almacén General',
            'warehouse_address' => $o->warehouseLocation?->address,
            'warehouse_latitude' => $o->warehouseLocation?->latitude !== null ? (float) $o->warehouseLocation->latitude : 20.66682,
            'warehouse_longitude' => $o->warehouseLocation?->longitude !== null ? (float) $o->warehouseLocation->longitude : -103.3502,
            'zone_id' => $o->zone_id,
            'zone_name' => $o->zone?->name ?? 'Sin zona',
            'seller_assigned_zone_id' => $o->seller_assigned_zone_id,
            'seller_assigned_zone_name' => $o->sellerAssignedZone?->name,
            'is_cross_zone' => (bool) $o->is_cross_zone,
            'cross_zone_reason' => $o->cross_zone_reason,
            'status' => $o->status,
            'payment_terms' => $o->payment_terms,
            'payment_status' => $o->payment_status,
            'total_amount' => (float) $o->total_amount,
            'paid_amount' => (float) $o->paid_amount,
            'balance_due' => (float) $o->balance_due,
            'vehicle_id' => $o->vehicle_id,
            'vehicle_snapshot' => $o->vehicle_snapshot,
            'driver_name' => $o->driver_name,
            'received_by_name' => $o->received_by_name,
            'has_signature' => ! empty($o->delivery_signature),
            'notes' => $o->notes,
            'ordered_at' => $o->ordered_at?->format('d/m/Y H:i'),
            'picking_started_at' => $o->picking_started_at?->format('d/m/Y H:i'),
            'ready_at' => $o->ready_at?->format('d/m/Y H:i'),
            'dispatched_at' => $o->dispatched_at?->format('d/m/Y H:i'),
            'delivered_at' => $o->delivered_at?->format('d/m/Y H:i'),
            'items' => $o->items->map(fn ($i) => [
                'id' => $i->id,
                'product_id' => $i->product_id,
                'product_name' => $i->product?->name,
                'sku' => $i->product?->sku,
                'presentation_id' => $i->presentation_id,
                'presentation_name' => $i->presentation?->name,
                'barcode' => $i->presentation?->barcode,
                'quantity_ordered' => $i->quantity_ordered,
                'quantity_picked' => $i->quantity_picked,
                'factor_used' => $i->factor_used,
                'base_quantity_ordered' => $i->base_quantity_ordered,
                'unit_price' => (float) $i->unit_price,
                'subtotal' => (float) $i->subtotal,
                'is_picked' => $i->is_picked,
            ])->values(),
            'payments' => $o->payments->map(fn ($p) => [
                'id' => $p->id,
                'method' => $p->method,
                'amount' => (float) $p->amount,
                'reference' => $p->reference,
                'notes' => $p->notes,
                'paid_at' => $p->paid_at?->format('d/m/Y H:i'),
            ])->values(),
        ])->values();
    }
}
