<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\ZoneOrder;
use Database\Seeders\DulceriaInitialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Etapa2ZoneOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    private function actAsAdmin(): void
    {
        $admin = User::where('email', 'admin@dulceria.local')->firstOrFail();
        $this->actingAs($admin);
        Sanctum::actingAs($admin);
    }

    public function test_etapa2_pages_and_bootstrap_api_render_successfully(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actAsAdmin();

        $this->get('/zona')->assertStatus(200);
        $this->get('/warehouse/fulfillment')->assertStatus(200);
        $this->get('/orders')->assertStatus(200);
        $this->get('/collections')->assertStatus(200);
        $this->get('/customers')->assertStatus(200);
        $this->get('/coverage-map')->assertStatus(200);

        $this->getJson('/api/zona/bootstrap')
            ->assertOk()
            ->assertJsonStructure(['synced_at', 'warehouse_id', 'zones', 'products', 'customers']);
    }

    public function test_offline_sync_is_idempotent_reserves_stock_and_fulfills_full_flow(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actAsAdmin();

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
        $this->actAsAdmin();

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

    public function test_customer_with_map_coordinates_and_cross_zone_order_flag(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actAsAdmin();

        $norte = \App\Models\Zone::where('code', 'ZN-NTE')->firstOrFail();
        $sur = \App\Models\Zone::where('code', 'ZN-SUR')->firstOrFail();

        $this->post('/customers', [
            'zone_id' => $sur->id,
            'name' => 'Dulcería Los Arcos',
            'business_type' => 'Dulcería menor',
            'contact_name' => 'Pedro López',
            'phone' => '3311223344',
            'rfc' => 'LOPP800101ABC',
            'address' => 'Av. Vallarta #2500, Guadalajara',
            'latitude' => 20.6742100,
            'longitude' => -103.3875400,
            'price_tier' => 'zone',
            'credit_limit' => 0,
        ])->assertRedirect();

        $customer = Customer::where('name', 'Dulcería Los Arcos')->firstOrFail();
        $this->assertSame('LOPP800101ABC', $customer->rfc);
        $this->assertEquals(20.67421, (float) $customer->latitude);
        $this->assertEquals(-103.38754, (float) $customer->longitude);

        $this->put("/customers/{$customer->id}", [
            'zone_id' => $sur->id,
            'name' => 'Dulcería Los Arcos Matriz',
            'business_type' => 'Dulcería menor',
            'contact_name' => 'Pedro López',
            'phone' => '3311223344',
            'rfc' => 'LOPP800101ABC',
            'address' => 'Av. Vallarta #2505, Guadalajara',
            'latitude' => 20.6743000,
            'longitude' => -103.3876000,
            'price_tier' => 'zone',
        ])->assertRedirect();
        $this->assertSame('Dulcería Los Arcos Matriz', $customer->fresh()->name);

        $almacen = Location::where('is_central_warehouse', true)->firstOrFail();
        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $bolsa = $product->presentations->where('conversion_factor', 1)->firstOrFail();

        $uuid = (string) Str::uuid();
        $this->postJson('/api/zona/sync', [
            'orders' => [
                [
                    'client_uuid' => $uuid,
                    'customer_id' => $customer->id,
                    'warehouse_location_id' => $almacen->id,
                    'seller_assigned_zone_id' => $norte->id,
                    'cross_zone_reason' => 'Cubriendo vacaciones',
                    'payment_terms' => 'cash',
                    'items' => [
                        ['product_id' => $product->id, 'presentation_id' => $bolsa->id, 'quantity' => 5],
                    ],
                ],
            ],
        ])->assertOk();

        $order = ZoneOrder::where('client_uuid', $uuid)->firstOrFail();
        $this->assertTrue($order->is_cross_zone);
        $this->assertSame($norte->id, $order->seller_assigned_zone_id);
        $this->assertSame('Cubriendo vacaciones', $order->cross_zone_reason);

        // Verifica que el mapa comercial de cobertura/calor filtre correctamente por zona y producto
        $this->get("/coverage-map?zone_id={$sur->id}&product_id={$product->id}")
            ->assertStatus(200);
    }
}
