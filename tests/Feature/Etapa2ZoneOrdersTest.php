<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\Vehicle;
use App\Models\ZoneOrder;
use Database\Seeders\DulceriaInitialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class Etapa2ZoneOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_etapa2_pages_and_bootstrap_api_render_successfully(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $this->get('/zona')->assertStatus(200);
        $this->get('/warehouse/fulfillment')->assertStatus(200);
        $this->get('/orders')->assertStatus(200);
        $this->get('/customers')->assertStatus(200);

        $this->getJson('/api/zona/bootstrap')
            ->assertOk()
            ->assertJsonStructure(['synced_at', 'warehouse_id', 'zones', 'products', 'customers']);
    }

    public function test_offline_sync_is_idempotent_reserves_stock_and_fulfills_full_flow(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $almacen = Location::where('is_central_warehouse', true)->firstOrFail();
        $customer = Customer::where('price_tier', 'zone')->firstOrFail();
        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $carton = $product->presentations->where('conversion_factor', 20)->firstOrFail();
        $vehicle = Vehicle::firstOrFail();

        $stockBefore = InventoryStock::where('location_id', $almacen->id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $onHandBefore = $stockBefore->quantity_on_hand;

        $clientUuid = (string) Str::uuid();
        $payload = [
            'orders' => [
                [
                    'client_uuid' => $clientUuid,
                    'customer_id' => $customer->id,
                    'warehouse_location_id' => $almacen->id,
                    'payment_terms' => 'credit',
                    'initial_payment' => 500.00,
                    'payment_method' => 'cash',
                    'ordered_at' => now()->toIso8601String(),
                    'notes' => 'Entregar temprano',
                    'items' => [
                        [
                            'product_id' => $product->id,
                            'presentation_id' => $carton->id,
                            'quantity' => 2, // 2 * 20 = 40 unidades base; 2 * 1540 = 3080.00
                        ],
                    ],
                ],
            ],
            'payments' => [],
        ];

        // Primer sync
        $this->postJson('/api/zona/sync', $payload)
            ->assertOk()
            ->assertJsonPath('synced_order_uuids.0', $clientUuid);

        // Segundo sync duplicado (no debe duplicar el pedido ni reservar dos veces)
        $this->postJson('/api/zona/sync', $payload)->assertOk();
        $this->assertSame(1, ZoneOrder::where('client_uuid', $clientUuid)->count());

        $order = ZoneOrder::where('client_uuid', $clientUuid)->firstOrFail();
        $this->assertSame('confirmed', $order->status);
        $this->assertEquals(3080.00, (float) $order->total_amount);
        $this->assertEquals(500.00, (float) $order->paid_amount);
        $this->assertEquals(2580.00, (float) $order->balance_due);
        $this->assertSame('partial', $order->payment_status);

        // Verifica apartado de 40 unidades base y saldo en cliente
        $stockAfterSync = $stockBefore->fresh();
        $this->assertSame($onHandBefore, $stockAfterSync->quantity_on_hand);
        $this->assertSame(40, $stockAfterSync->quantity_reserved);
        $this->assertEquals(2580.00, (float) $customer->fresh()->current_balance);

        // Surtido en Almacén General
        $this->post("/orders/{$order->id}/start-picking")->assertRedirect();
        $this->assertSame('picking', $order->fresh()->status);

        $this->post("/orders/{$order->id}/complete-picking", [
            'items' => [
                ['id' => $order->items()->firstOrFail()->id, 'quantity_picked' => 2],
            ],
        ])->assertRedirect();

        $order->refresh();
        $this->assertSame('ready_for_route', $order->status);
        $this->assertSame(0, $stockBefore->fresh()->quantity_reserved);
        $this->assertSame($onHandBefore - 40, $stockBefore->fresh()->quantity_on_hand);

        // Salida a ruta con Flotilla
        $this->post("/orders/{$order->id}/dispatch", [
            'vehicle_id' => $vehicle->id,
            'driver_name' => 'Carlos Méndez',
        ])->assertRedirect();
        $this->assertSame('in_delivery', $order->fresh()->status);

        // Entrega y liquidación del saldo
        $this->post("/orders/{$order->id}/deliver", [
            'received_by_name' => 'Doña Rosa',
            'payment_amount' => 2580.00,
            'payment_method' => 'transfer',
        ])->assertRedirect();

        $order->refresh();
        $this->assertSame('delivered', $order->status);
        $this->assertSame('paid', $order->payment_status);
        $this->assertEquals(0.00, (float) $order->balance_due);
        $this->assertEquals(0.00, (float) $customer->fresh()->current_balance);
    }

    public function test_cancelling_order_releases_reserved_stock(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $almacen = Location::where('is_central_warehouse', true)->firstOrFail();
        $customer = Customer::firstOrFail();
        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $bolsa = $product->presentations->where('conversion_factor', 1)->firstOrFail();

        $stock = InventoryStock::where('location_id', $almacen->id)->where('product_id', $product->id)->firstOrFail();

        $this->post('/zona/orders', [
            'client_uuid' => (string) Str::uuid(),
            'customer_id' => $customer->id,
            'warehouse_location_id' => $almacen->id,
            'payment_terms' => 'cash',
            'items' => [
                ['product_id' => $product->id, 'presentation_id' => $bolsa->id, 'quantity' => 10],
            ],
        ])->assertRedirect();

        $order = ZoneOrder::latest('id')->firstOrFail();
        $this->assertSame(10, $stock->fresh()->quantity_reserved);

        $this->post("/orders/{$order->id}/cancel")->assertRedirect();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertSame(0, $stock->fresh()->quantity_reserved);
    }
}
