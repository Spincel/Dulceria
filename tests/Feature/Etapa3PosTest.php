<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\DulceriaInitialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Etapa3PosTest extends TestCase
{
    use RefreshDatabase;

    public function test_pos_full_register_open_sale_stock_deduction_and_z_cut(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actingAs(User::where('email', 'admin@dulceria.local')->firstOrFail());

        $matrizTienda = Location::where('code', 'MTZ-TDA')->firstOrFail();
        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $bolsa = $product->presentations->where('conversion_factor', 1)->firstOrFail();

        $stockBefore = InventoryStock::where('location_id', $matrizTienda->id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $qtyBefore = $stockBefore->quantity_on_hand;

        $this->get('/pos')->assertStatus(200);

        // Apertura de caja con $1,000
        $this->post('/pos/open', [
            'location_id' => $matrizTienda->id,
            'opening_amount' => 1000,
            'notes' => 'Turno matutino',
        ])->assertRedirect();

        $session = PosSession::where('location_id', $matrizTienda->id)
            ->where('status', 'open')
            ->firstOrFail();

        // Venta de 3 bolsas ($88 c/u = $264) pagando con billete de $300 (cambio $36)
        $this->post('/pos/sales', [
            'pos_session_id' => $session->id,
            'price_tier' => 'public',
            'payment_method' => 'cash',
            'tendered_amount' => 300,
            'items' => [
                [
                    'product_id' => $product->id,
                    'presentation_id' => $bolsa->id,
                    'quantity' => 3,
                ],
            ],
        ])->assertRedirect();

        $sale = PosSale::latest('id')->firstOrFail();
        $this->assertEquals(264.00, (float) $sale->total_amount);
        $this->assertEquals(36.00, (float) $sale->change_amount);
        $this->assertSame($qtyBefore - 3, $stockBefore->fresh()->quantity_on_hand);

        $session->refresh();
        $this->assertEquals(264.00, (float) $session->cash_sales_total);
        $this->assertEquals(1264.00, (float) $session->expected_cash_amount);

        // Corte Z cerrando con $1,264 exactos
        $this->post("/pos/sessions/{$session->id}/close", [
            'closing_counted_amount' => 1264.00,
            'notes' => 'Cierre sin novedad',
        ])->assertRedirect();

        $session->refresh();
        $this->assertSame('closed', $session->status);
        $this->assertEquals(0.00, (float) $session->difference_amount);

        // Consulta rápida F4: pasillo + existencias en todas las sucursales + campos de promoción
        InventoryStock::where('location_id', $matrizTienda->id)
            ->where('product_id', $product->id)
            ->update(['aisle_location' => 'Pasillo 2 • Estante B']);

        $bolsa->update([
            'promo_active' => true,
            'promo_badge' => 'PROMO 3x2',
            'promo_message' => 'En la compra de 2 bolsas, la 3ra va gratis. Avisa al cliente.',
        ]);

        $this->getJson("/pos/product-lookup?q=Mazap&location_id={$matrizTienda->id}")
            ->assertOk()
            ->assertJsonPath('items.0.aisle_location', 'Pasillo 2 • Estante B')
            ->assertJsonPath('items.0.presentations.0.promo_active', true)
            ->assertJsonPath('items.0.presentations.0.promo_badge', 'PROMO 3x2')
            ->assertJsonStructure(['items' => [['id', 'sku', 'name', 'presentations', 'branches']]]);

        // Cajero reporta discrepancia físico vs sistema al supervisor
        $this->postJson("/pos/sales/{$sale->id}/flag-discrepancy", [
            'note' => 'Sistema dice 0 pero hay 3 bolsas físicas',
        ])->assertOk()->assertJson(['ok' => true]);

        $this->assertTrue($sale->fresh()->has_stock_discrepancy);
    }
}
