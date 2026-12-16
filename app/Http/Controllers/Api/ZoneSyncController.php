<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use App\Models\Zone;
use App\Models\ZoneOrder;
use App\Services\ZoneOrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ZoneSyncController extends Controller
{
    /**
     * Descarga catálogo actualizado, stock real disponible y cartera de clientes para IndexedDB offline.
     */
    public function bootstrap(): JsonResponse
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
                    'updated_at' => $p->updated_at?->toIso8601String(),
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
                'updated_at' => $c->updated_at?->toIso8601String(),
            ]);

        return response()->json([
            'synced_at' => now()->toIso8601String(),
            'warehouse_id' => $warehouseId,
            'warehouse_name' => $warehouse?->name,
            'warehouse_address' => $warehouse?->address,
            'warehouse_latitude' => $warehouse?->latitude !== null ? (float) $warehouse->latitude : 20.66682,
            'warehouse_longitude' => $warehouse?->longitude !== null ? (float) $warehouse->longitude : -103.3502,
            'zones' => Zone::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code']),
            'products' => $products,
            'customers' => $customers,
        ]);
    }

    /**
     * Sincroniza lotes de pedidos y abonos levantados offline de forma idempotente.
     */
    public function sync(Request $request, ZoneOrderService $service): JsonResponse
    {
        $validated = $request->validate([
            'orders' => ['nullable', 'array'],
            'orders.*.client_uuid' => ['required', 'uuid'],
            'orders.*.customer_id' => ['required', 'exists:customers,id'],
            'orders.*.warehouse_location_id' => ['nullable', 'exists:locations,id'],
            'orders.*.seller_assigned_zone_id' => ['nullable', 'exists:zones,id'],
            'orders.*.is_cross_zone' => ['nullable', 'boolean'],
            'orders.*.cross_zone_reason' => ['nullable', 'string', 'max:180'],
            'orders.*.payment_terms' => ['required', 'in:cash,transfer,credit'],
            'orders.*.initial_payment' => ['nullable', 'numeric', 'min:0'],
            'orders.*.payment_method' => ['nullable', 'in:cash,transfer,card'],
            'orders.*.payment_uuid' => ['nullable', 'uuid'],
            'orders.*.ordered_at' => ['nullable', 'date'],
            'orders.*.notes' => ['nullable', 'string'],
            'orders.*.items' => ['required', 'array', 'min:1'],
            'orders.*.items.*.product_id' => ['required', 'exists:products,id'],
            'orders.*.items.*.presentation_id' => ['required', 'exists:product_presentations,id'],
            'orders.*.items.*.quantity' => ['required', 'integer', 'min:1'],
            'payments' => ['nullable', 'array'],
            'payments.*.client_uuid' => ['required', 'uuid'],
            'payments.*.zone_order_id' => ['nullable', 'exists:zone_orders,id'],
            'payments.*.order_uuid' => ['nullable', 'uuid'],
            'payments.*.amount' => ['required', 'numeric', 'min:0.01'],
            'payments.*.method' => ['required', 'in:cash,transfer,card'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
            'payments.*.paid_at' => ['nullable', 'date'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');
        $syncedOrderUuids = [];
        $syncedPaymentUuids = [];
        $warnings = [];
        $syncedOrders = [];

        foreach ($validated['orders'] ?? [] as $orderData) {
            $res = $service->createOrSyncOrder($orderData, $userId);
            $syncedOrderUuids[] = $orderData['client_uuid'];
            $syncedOrders[] = [
                'client_uuid' => $orderData['client_uuid'],
                'id' => $res['order']->id,
                'folio' => $res['order']->folio,
                'status' => $res['order']->status,
                'total_amount' => (float) $res['order']->total_amount,
            ];
            foreach ($res['warnings'] as $w) {
                $warnings[] = "{$res['order']->folio}: {$w}";
            }
        }

        foreach ($validated['payments'] ?? [] as $paymentData) {
            $order = null;
            if (! empty($paymentData['zone_order_id'])) {
                $order = ZoneOrder::find($paymentData['zone_order_id']);
            } elseif (! empty($paymentData['order_uuid'])) {
                $order = ZoneOrder::where('client_uuid', $paymentData['order_uuid'])->first();
            }

            if ($order) {
                $service->recordPayment($order, $paymentData, $userId);
                $syncedPaymentUuids[] = $paymentData['client_uuid'];
            }
        }

        return response()->json([
            'synced_order_uuids' => $syncedOrderUuids,
            'synced_payment_uuids' => $syncedPaymentUuids,
            'orders' => $syncedOrders,
            'warnings' => $warnings,
            'server_time' => now()->toIso8601String(),
        ]);
    }
}
