<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\PosSale;
use App\Models\PosSession;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\User;
use Database\Seeders\DulceriaInitialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Etapa4BranchOfflineAndRestockTest extends TestCase
{
    use RefreshDatabase;

    public function test_multiple_terminals_and_linked_mobile_backup_contingency(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $centro = Location::where('code', 'SUC-CTR')->firstOrFail();
        $pc1 = PosTerminal::where('code', 'CTR-C1')->firstOrFail();
        $pc2 = PosTerminal::where('code', 'CTR-C2')->firstOrFail();
        $mov = PosTerminal::where('code', 'CTR-MOV')->firstOrFail();
        $cajero = User::where('email', 'cajero.centro@dulceria.local')->firstOrFail();
        $gerente = User::where('email', 'gerente.centro@dulceria.local')->firstOrFail();

        // Dos cajas PC abiertas simultáneamente en la misma sucursal
        $this->actingAs($cajero)->post('/pos/open', [
            'location_id' => $centro->id,
            'pos_terminal_id' => $pc1->id,
            'opening_amount' => 500,
        ])->assertRedirect();

        $this->actingAs($gerente)->post('/pos/open', [
            'location_id' => $centro->id,
            'pos_terminal_id' => $pc2->id,
            'opening_amount' => 800,
        ])->assertRedirect();

        $pcSession = PosSession::where('pos_terminal_id', $pc1->id)->where('status', 'open')->firstOrFail();

        // Cajero entra desde móvil -> detecta turno abierto en CTR-C1 y abre turno móvil respaldo vinculado
        $this->actingAs($cajero)->post('/pos/open', [
            'location_id' => $centro->id,
            'pos_terminal_id' => $mov->id,
            'parent_session_id' => $pcSession->id,
            'session_mode' => 'mobile_backup',
            'opening_amount' => 0,
        ])->assertRedirect();

        $pcSession->refresh();
        $backupSession = PosSession::where('pos_terminal_id', $mov->id)->where('status', 'open')->firstOrFail();

        $this->assertTrue($pcSession->is_contingency);
        $this->assertSame('mobile_backup', $backupSession->session_mode);
        $this->assertSame($pcSession->id, $backupSession->parent_session_id);

        // Heartbeat actualiza estatus online
        Sanctum::actingAs($cajero);
        $this->postJson('/api/pos/heartbeat', [
            'pos_terminal_id' => $mov->id,
            'pending_sync_count' => 0,
        ])->assertOk()->assertJson(['connection_status' => 'online']);

        // Señal closing (sendBeacon al cerrar ventana) la marca offline al instante
        $this->postJson('/api/pos/heartbeat', [
            'pos_terminal_id' => $mov->id,
            'pending_sync_count' => 0,
            'closing' => true,
        ])->assertOk()->assertJson(['connection_status' => 'offline']);

        $this->actingAs($gerente)->get('/pos/terminals')->assertStatus(200);
    }

    public function test_branch_bootstrap_and_idempotent_offline_sync_with_drawer_and_transfer_rules(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $centro = Location::where('code', 'SUC-CTR')->firstOrFail();
        $term = PosTerminal::where('code', 'CTR-C1')->firstOrFail();
        $cajero = User::where('email', 'cajero.centro@dulceria.local')->firstOrFail();
        $gerente = User::where('email', 'gerente.centro@dulceria.local')->firstOrFail();
        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $bolsa = $product->presentations->where('conversion_factor', 1)->firstOrFail();

        Sanctum::actingAs($cajero);

        // Bootstrap descarga productos y verificador PIN offline
        $this->getJson("/api/branch/bootstrap?location_id={$centro->id}")
            ->assertOk()
            ->assertJsonStructure([
                'synced_at',
                'user' => ['id', 'offline_pin_salt', 'offline_pin_verifier'],
                'location',
                'terminals',
                'user_open_sessions',
                'products',
                'customers',
                'incoming_transfers',
            ]);

        $sessionUuid = (string) Str::uuid();
        $cashSaleUuid = (string) Str::uuid();
        $transferSaleUuid = (string) Str::uuid();
        $cardSaleUuid = (string) Str::uuid();
        $transferReqUuid = (string) Str::uuid();

        $payload = [
            'pos_terminal_id' => $term->id,
            'sessions' => [
                [
                    'client_uuid' => $sessionUuid,
                    'location_id' => $centro->id,
                    'pos_terminal_id' => $term->id,
                    'opening_amount' => 1000,
                ],
            ],
            'sales' => [
                [
                    'client_uuid' => $cashSaleUuid,
                    'session_uuid' => $sessionUuid,
                    'price_tier' => 'public',
                    'payment_method' => 'cash',
                    'tendered_amount' => 200,
                    'items' => [['product_id' => $product->id, 'presentation_id' => $bolsa->id, 'quantity' => 1]],
                ],
                [
                    'client_uuid' => $cardSaleUuid,
                    'session_uuid' => $sessionUuid,
                    'price_tier' => 'public',
                    'payment_method' => 'card',
                    'auth_code' => 'A12345',
                    'card_last4' => '4242',
                    'items' => [['product_id' => $product->id, 'presentation_id' => $bolsa->id, 'quantity' => 1]],
                ],
                [
                    'client_uuid' => $transferSaleUuid,
                    'session_uuid' => $sessionUuid,
                    'price_tier' => 'public',
                    'payment_method' => 'transfer',
                    'bank_name' => 'BBVA',
                    'transfer_reference' => 'SPEI-998877',
                    'items' => [['product_id' => $product->id, 'presentation_id' => $bolsa->id, 'quantity' => 15]], // deja stock negativo -> discrepancia
                ],
            ],
            'transfer_requests' => [
                [
                    'client_uuid' => $transferReqUuid,
                    'to_location_id' => $centro->id,
                    'items' => [['product_id' => $product->id, 'presentation_id' => $bolsa->id, 'quantity' => 10]],
                ],
            ],
        ];

        // Enviar dos veces: debe ser idempotente (no duplicar)
        $this->postJson('/api/branch/sync', $payload)->assertOk()
            ->assertJsonCount(1, 'synced_session_uuids')
            ->assertJsonCount(3, 'synced_sale_uuids')
            ->assertJsonCount(1, 'synced_transfer_uuids');

        $this->postJson('/api/branch/sync', $payload)->assertOk();

        $this->assertSame(3, PosSale::whereIn('client_uuid', [$cashSaleUuid, $cardSaleUuid, $transferSaleUuid])->count());
        $this->assertSame(1, StockTransfer::where('client_uuid', $transferReqUuid)->count());

        $cashSale = PosSale::where('client_uuid', $cashSaleUuid)->firstOrFail();
        $cardSale = PosSale::where('client_uuid', $cardSaleUuid)->firstOrFail();
        $transferSale = PosSale::where('client_uuid', $transferSaleUuid)->firstOrFail();

        $this->assertTrue($cashSale->should_open_drawer);
        $this->assertFalse($cardSale->should_open_drawer);
        $this->assertSame('A12345', $cardSale->auth_code);
        $this->assertFalse($transferSale->should_open_drawer);
        $this->assertSame('pending_verification', $transferSale->payment_verification_status);
        $this->assertTrue($transferSale->has_stock_discrepancy);

        // Gerente verifica la transferencia
        $this->actingAs($gerente)->post("/pos/sales/{$transferSale->id}/verify-transfer", ['status' => 'verified'])
            ->assertRedirect();
        $this->assertSame('verified', $transferSale->fresh()->payment_verification_status);
    }

    public function test_restock_min_max_request_and_partial_dispatch(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $centro = Location::where('code', 'SUC-CTR')->firstOrFail();
        $gerente = User::where('email', 'gerente.centro@dulceria.local')->firstOrFail();
        $admin = User::where('email', 'admin@dulceria.local')->firstOrFail();
        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $bolsa = $product->presentations->where('conversion_factor', 1)->firstOrFail();

        $this->actingAs($gerente)->get('/restock')->assertStatus(200);
        $this->actingAs($admin)->get('/restock')->assertStatus(200);

        $this->actingAs($gerente)->post('/restock/min-max', [
            'location_id' => $centro->id,
            'product_id' => $product->id,
            'min_stock' => 20,
            'max_stock' => 60,
        ])->assertRedirect();

        $this->assertDatabaseHas('inventory_stocks', [
            'location_id' => $centro->id,
            'product_id' => $product->id,
            'min_stock' => 20,
            'max_stock' => 60,
        ]);

        // Sucursal pide 10 bolsas a Matriz
        $this->actingAs($gerente)->post('/restock/request', [
            'to_location_id' => $centro->id,
            'items' => [['product_id' => $product->id, 'presentation_id' => $bolsa->id, 'quantity' => 10]],
        ])->assertRedirect();

        $transfer = StockTransfer::latest('id')->with('items')->firstOrFail();
        $item = $transfer->items->firstOrFail();
        $centroBefore = InventoryStock::where('location_id', $centro->id)->where('product_id', $product->id)->firstOrFail()->quantity_on_hand;

        // Matriz surte parcialmente (solo 6 de 10)
        $this->actingAs($admin)->post("/restock/transfers/{$transfer->id}/dispatch", [
            'dispatched_items' => [['item_id' => $item->id, 'quantity' => 6]],
        ])->assertRedirect();

        $transfer->refresh();
        $this->assertSame('in_transit', $transfer->status);
        $this->assertTrue($transfer->is_partial);

        // Sucursal confirma recepción -> suma exactamente 6
        $this->actingAs($gerente)->post("/transfers/{$transfer->id}/receive")->assertRedirect();
        $centroAfter = InventoryStock::where('location_id', $centro->id)->where('product_id', $product->id)->firstOrFail()->quantity_on_hand;
        $this->assertSame($centroBefore + 6, $centroAfter);
    }
}
