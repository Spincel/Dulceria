<?php

namespace Tests\Feature;

use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\User;
use App\Services\AlertService;
use Database\Seeders\DulceriaInitialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class Etapa4AuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_is_redirected_to_login_and_role_redirects_work(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $this->get('/pos')->assertRedirect('/login');
        $this->get('/users')->assertRedirect('/login');
        $this->flushSession();

        // Cajero entra directo a /pos
        $this->post('/login', [
            'email' => 'cajero.centro@dulceria.local',
            'password' => 'dulceria123',
        ])->assertRedirect('/pos');
        $this->post('/logout')->assertRedirect('/login');

        // Vendedor de zona entra directo a /zona
        $this->post('/login', [
            'email' => 'zona.norte@dulceria.local',
            'password' => 'dulceria123',
        ])->assertRedirect('/zona');
        $this->post('/logout')->assertRedirect('/login');

        // Admin entra a /supervisor
        $this->post('/login', [
            'email' => 'admin@dulceria.local',
            'password' => 'dulceria123',
        ])->assertRedirect('/supervisor');
        $this->post('/logout')->assertRedirect('/login');

        // Gerente General entra a /supervisor
        $this->post('/login', [
            'email' => 'gerente.general@dulceria.local',
            'password' => 'dulceria123',
        ])->assertRedirect('/supervisor');
        $this->post('/logout')->assertRedirect('/login');

        // Estadísticas y Pedidos entra a /supervisor
        $this->post('/login', [
            'email' => 'estadisticas@dulceria.local',
            'password' => 'dulceria123',
        ])->assertRedirect('/supervisor');
    }

    public function test_only_admin_can_access_users_management_and_create_user_with_offline_pin(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $gerente = User::where('email', 'gerente.centro@dulceria.local')->firstOrFail();
        $this->actingAs($gerente)->get('/users')->assertStatus(403);

        $admin = User::where('email', 'admin@dulceria.local')->firstOrFail();
        $centro = Location::where('code', 'SUC-CTR')->firstOrFail();

        $this->actingAs($admin)->get('/users')->assertStatus(200);
        $this->actingAs($admin)->post('/users', [
            'name' => 'Nuevo Cajero Noche',
            'email' => 'cajero.noche@dulceria.local',
            'password' => 'secreto123',
            'role' => 'cajero',
            'location_id' => $centro->id,
            'offline_pin' => '5678',
            'is_active' => true,
        ])->assertRedirect();

        $created = User::where('email', 'cajero.noche@dulceria.local')->firstOrFail();
        $this->assertTrue($created->hasRole('cajero'));
        $this->assertTrue($created->verifyOfflinePin('5678'));
        $this->assertFalse($created->verifyOfflinePin('0000'));
        $this->assertNotEmpty($created->offline_pin_verifier);
    }

    public function test_api_login_returns_offline_verifier_and_pin_verify_endpoint_works(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $res = $this->postJson('/api/auth/login', [
            'email' => 'cajero.centro@dulceria.local',
            'password' => 'dulceria123',
            'device_name' => 'PC-Centro-1',
        ])->assertOk()
            ->assertJsonStructure(['token', 'user' => ['id', 'email', 'role', 'location_id', 'offline_pin_salt', 'offline_pin_verifier']]);

        $cajero = User::where('email', 'cajero.centro@dulceria.local')->firstOrFail();
        Sanctum::actingAs($cajero);

        $this->postJson('/api/auth/verify-pin', ['pin' => '1234'])
            ->assertOk()
            ->assertJson(['valid' => true]);

        $this->postJson('/api/auth/verify-pin', ['pin' => '9999'])
            ->assertStatus(422)
            ->assertJson(['valid' => false]);
    }

    public function test_alerts_are_scoped_by_role_and_branch(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $centro = Location::where('code', 'SUC-CTR')->firstOrFail();
        $matrizTienda = Location::where('code', 'MTZ-TDA')->firstOrFail();
        $product = Product::where('sku', 'DLR-MAZ-30')->firstOrFail();

        InventoryStock::where('location_id', $centro->id)
            ->where('product_id', $product->id)
            ->update(['quantity_on_hand' => 1, 'min_stock' => 20]);

        InventoryStock::where('location_id', $matrizTienda->id)
            ->where('product_id', $product->id)
            ->update(['quantity_on_hand' => 1, 'min_stock' => 20]);

        $service = app(AlertService::class);
        $gerente = User::where('email', 'gerente.centro@dulceria.local')->firstOrFail();
        $cajero = User::where('email', 'cajero.centro@dulceria.local')->firstOrFail();
        $admin = User::where('email', 'admin@dulceria.local')->firstOrFail();

        $cajeroAlerts = $service->getSummary(20, $cajero);
        $this->assertSame(0, $cajeroAlerts['count']);

        $gerenteAlerts = $service->getSummary(20, $gerente);
        $subtitles = array_column($gerenteAlerts['items'], 'subtitle');
        $this->assertContains($centro->name, $subtitles);
        $this->assertNotContains($matrizTienda->name, $subtitles);

        $adminAlerts = $service->getSummary(20, $admin);
        $adminSubtitles = array_column($adminAlerts['items'], 'subtitle');
        $this->assertContains($centro->name, $adminSubtitles);
        $this->assertContains($matrizTienda->name, $adminSubtitles);
    }

    public function test_gerente_general_hierarchy_and_supervisor_panel_permissions(): void
    {
        $this->seed(DulceriaInitialSeeder::class);

        $admin = User::where('email', 'admin@dulceria.local')->firstOrFail();
        $gg = User::where('email', 'gerente.general@dulceria.local')->firstOrFail();
        $stats = User::where('email', 'estadisticas@dulceria.local')->firstOrFail();
        $gerenteSuc = User::where('email', 'gerente.centro@dulceria.local')->firstOrFail();
        $cajero = User::where('email', 'cajero.centro@dulceria.local')->firstOrFail();
        $centro = Location::where('code', 'SUC-CTR')->firstOrFail();

        // Gerente General puede crear sucursales y usuarios operativos
        $this->actingAs($gg)->post('/locations', [
            'code' => 'SUC-SUR',
            'name' => 'Sucursal Sur',
            'type' => 'sucursal',
            'allows_pos' => true,
        ])->assertRedirect();
        $this->assertDatabaseHas('locations', ['code' => 'SUC-SUR']);

        $this->actingAs($gg)->get('/users')->assertStatus(200);
        $this->actingAs($gg)->post('/users', [
            'name' => 'Cajero Sur',
            'email' => 'cajero.sur@dulceria.local',
            'password' => 'dulceria123',
            'role' => 'cajero',
            'location_id' => $centro->id,
        ])->assertRedirect();

        // Gerente General NO puede crear ni editar cuentas `admin`
        $this->actingAs($gg)->post('/users', [
            'name' => 'Fake Admin',
            'email' => 'fake.admin@dulceria.local',
            'password' => 'dulceria123',
            'role' => 'admin',
        ])->assertStatus(403);

        $this->actingAs($gg)->put("/users/{$admin->id}", [
            'name' => 'Intento',
            'email' => $admin->email,
            'role' => 'cajero',
            'is_active' => false,
        ])->assertStatus(403);

        // Panel Supervisor: permitido a Admin, GG, Estadísticas y Gerente Sucursal; bloqueado a Cajero
        $this->actingAs($admin)->get('/supervisor')->assertStatus(200);
        $this->actingAs($gg)->get('/supervisor')->assertStatus(200);
        $this->actingAs($stats)->get('/supervisor')->assertStatus(200);
        $this->actingAs($gerenteSuc)->get('/supervisor')->assertStatus(200);
        $this->actingAs($cajero)->get('/supervisor')->assertStatus(403);
        $this->actingAs($stats)->get('/users')->assertStatus(403);

        // Cajero NO puede ver el Dashboard Matriz `/` (redirige a `/pos`)
        $this->actingAs($cajero)->get('/')->assertRedirect('/pos');
        $this->actingAs($gerenteSuc)->get('/')->assertRedirect('/supervisor');

        // Vinculación automática de equipo a Caja (permitido a Gerente, prohibido a Cajero)
        $term = \App\Models\PosTerminal::where('code', 'CTR-C2')->firstOrFail();
        $deviceUuid = (string) \Illuminate\Support\Str::uuid();

        $this->actingAs($cajero)->post("/pos/terminals/{$term->id}/bind-device", [
            'device_uuid' => $deviceUuid,
        ])->assertStatus(403);

        $this->actingAs($gerenteSuc)->post("/pos/terminals/{$term->id}/bind-device", [
            'device_uuid' => $deviceUuid,
        ])->assertRedirect()
            ->assertCookie('dulceria_device_uuid', $deviceUuid);

        $this->assertSame($deviceUuid, $term->fresh()->device_uuid);
    }
}
