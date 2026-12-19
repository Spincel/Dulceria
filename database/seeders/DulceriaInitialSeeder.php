<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Location;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\Zone;
use App\Services\InventoryService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class DulceriaInitialSeeder extends Seeder
{
    public function run(InventoryService $inventoryService): void
    {
        foreach (['admin', 'gerente_general', 'gerente_sucursal', 'estadisticas_pedidos', 'compras', 'almacen_jefe', 'surtidor', 'cajero', 'vendedor_zona', 'repartidor'] as $roleName) {
            Role::findOrCreate($roleName, 'web');
        }

        $almacen = Location::updateOrCreate(
            ['code' => 'ALM-GEN'],
            [
                'name' => 'Almacén General (Matriz)',
                'type' => 'almacen_general',
                'address' => 'Bodega Principal - Recepción de Tráilers',
                'latitude' => 20.6668200,
                'longitude' => -103.3502000,
                'is_central_warehouse' => true,
                'allows_pos' => false,
                'is_active' => true,
            ]
        );

        $matrizTienda = Location::updateOrCreate(
            ['code' => 'MTZ-TDA'],
            [
                'name' => 'Matriz (Venta al Público)',
                'type' => 'matriz_tienda',
                'address' => 'Av. Principal #100',
                'is_central_warehouse' => false,
                'allows_pos' => true,
                'is_active' => true,
            ]
        );

        $sucCentro = Location::updateOrCreate(
            ['code' => 'SUC-CTR'],
            [
                'name' => 'Sucursal Centro',
                'type' => 'sucursal',
                'address' => 'Calle Morelos #45',
                'is_central_warehouse' => false,
                'allows_pos' => true,
                'is_active' => true,
            ]
        );

        $sucNorte = Location::updateOrCreate(
            ['code' => 'SUC-NTE'],
            [
                'name' => 'Sucursal Norte',
                'type' => 'sucursal',
                'address' => 'Blvd. Norte #210',
                'is_central_warehouse' => false,
                'allows_pos' => true,
                'is_active' => true,
            ]
        );

        foreach ([
            ['location_id' => $matrizTienda->id, 'code' => 'MTZ-C1', 'name' => 'Caja 1 (Matriz)', 'device_type' => 'pc', 'is_backup' => false],
            ['location_id' => $matrizTienda->id, 'code' => 'MTZ-MOV', 'name' => 'Caja Móvil Respaldo (Matriz)', 'device_type' => 'mobile', 'is_backup' => true],
            ['location_id' => $sucCentro->id, 'code' => 'CTR-C1', 'name' => 'Caja 1 (Centro)', 'device_type' => 'pc', 'is_backup' => false],
            ['location_id' => $sucCentro->id, 'code' => 'CTR-C2', 'name' => 'Caja 2 (Centro)', 'device_type' => 'pc', 'is_backup' => false],
            ['location_id' => $sucCentro->id, 'code' => 'CTR-MOV', 'name' => 'Caja Móvil Respaldo (Centro)', 'device_type' => 'mobile', 'is_backup' => true],
            ['location_id' => $sucNorte->id, 'code' => 'NTE-C1', 'name' => 'Caja 1 (Norte)', 'device_type' => 'pc', 'is_backup' => false],
            ['location_id' => $sucNorte->id, 'code' => 'NTE-MOV', 'name' => 'Caja Móvil Respaldo (Norte)', 'device_type' => 'mobile', 'is_backup' => true],
        ] as $termData) {
            PosTerminal::updateOrCreate(['code' => $termData['code']], array_merge($termData, ['is_active' => true]));
        }

        $admin = User::updateOrCreate(
            ['email' => 'admin@dulceria.local'],
            [
                'name' => 'Admin del Sistema',
                'password' => Hash::make('dulceria123'),
                'location_id' => $almacen->id,
                'is_active' => true,
            ]
        );
        if (! $admin->offline_pin_hash) {
            $admin->setOfflinePin('1234');
            $admin->save();
        }
        $admin->syncRoles(['admin']);

        $gerenteGeneral = User::updateOrCreate(
            ['email' => 'gerente.general@dulceria.local'],
            [
                'name' => 'Gerente General (Matriz)',
                'password' => Hash::make('dulceria123'),
                'location_id' => $almacen->id,
                'is_active' => true,
            ]
        );
        if (! $gerenteGeneral->offline_pin_hash) {
            $gerenteGeneral->setOfflinePin('1234');
            $gerenteGeneral->save();
        }
        $gerenteGeneral->syncRoles(['gerente_general']);

        $estadisticas = User::updateOrCreate(
            ['email' => 'estadisticas@dulceria.local'],
            [
                'name' => 'Encargado Estadísticas y Pedidos',
                'password' => Hash::make('dulceria123'),
                'location_id' => $almacen->id,
                'is_active' => true,
            ]
        );
        if (! $estadisticas->offline_pin_hash) {
            $estadisticas->setOfflinePin('1234');
            $estadisticas->save();
        }
        $estadisticas->syncRoles(['estadisticas_pedidos']);

        $catMazapan = Category::updateOrCreate(['slug' => 'mazapanes-y-cacahuates'], ['name' => 'Mazapanes y Cacahuates']);
        $catChocolates = Category::updateOrCreate(['slug' => 'chocolates'], ['name' => 'Chocolates']);
        $catGomitas = Category::updateOrCreate(['slug' => 'gomitas-y-enchilados'], ['name' => 'Gomitas y Enchilados']);
        $catPaletas = Category::updateOrCreate(['slug' => 'paletas-y-caramelos'], ['name' => 'Paletas y Caramelos']);

        Supplier::updateOrCreate(['name' => 'Dulces De la Rosa'], ['contact_name' => 'Ventas Mayoreo', 'phone' => '3330001111']);
        Supplier::updateOrCreate(['name' => 'Ricolino / Mondelēz'], ['contact_name' => 'Distribución Occidente', 'phone' => '5550002222']);
        Supplier::updateOrCreate(['name' => 'Dulces Vero'], ['contact_name' => 'Atención Tráilers', 'phone' => '3330003333']);

        Vehicle::updateOrCreate(
            ['plate' => 'JAL-4521'],
            ['name' => 'Camioneta Reparto #1', 'brand' => 'Nissan', 'model' => 'NP300 Redilas 2023', 'driver_default' => 'Carlos Méndez', 'is_active' => true]
        );
        Vehicle::updateOrCreate(
            ['plate' => 'JAL-8890'],
            ['name' => 'Camioneta Ruta #2', 'brand' => 'Ford', 'model' => 'Transit Cargo 2022', 'driver_default' => 'Luis Ramírez', 'is_active' => true]
        );

        $zonaNorte = Zone::updateOrCreate(['code' => 'ZN-NTE'], ['name' => 'Zona Norte', 'description' => 'Tienditas y dulcerías zona norte']);
        $zonaCentro = Zone::updateOrCreate(['code' => 'ZN-CTR'], ['name' => 'Zona Centro', 'description' => 'Negocios y mercados centro']);
        $zonaSur = Zone::updateOrCreate(['code' => 'ZN-SUR'], ['name' => 'Zona Sur', 'description' => 'Rutas foráneas y colonias sur']);

        $gerenteCentro = User::updateOrCreate(
            ['email' => 'gerente.centro@dulceria.local'],
            [
                'name' => 'Gerente Sucursal Centro',
                'password' => Hash::make('dulceria123'),
                'location_id' => $sucCentro->id,
                'is_active' => true,
            ]
        );
        if (! $gerenteCentro->offline_pin_hash) {
            $gerenteCentro->setOfflinePin('1234');
            $gerenteCentro->save();
        }
        $gerenteCentro->syncRoles(['gerente_sucursal']);

        $cajeroCentro = User::updateOrCreate(
            ['email' => 'cajero.centro@dulceria.local'],
            [
                'name' => 'Cajero Sucursal Centro',
                'password' => Hash::make('dulceria123'),
                'location_id' => $sucCentro->id,
                'is_active' => true,
            ]
        );
        if (! $cajeroCentro->offline_pin_hash) {
            $cajeroCentro->setOfflinePin('1234');
            $cajeroCentro->save();
        }
        $cajeroCentro->syncRoles(['cajero']);

        $vendedorNorte = User::updateOrCreate(
            ['email' => 'zona.norte@dulceria.local'],
            [
                'name' => 'Vendedor Zona Norte',
                'password' => Hash::make('dulceria123'),
                'location_id' => $almacen->id,
                'assigned_zone_id' => $zonaNorte->id,
                'is_active' => true,
            ]
        );
        if (! $vendedorNorte->offline_pin_hash) {
            $vendedorNorte->setOfflinePin('1234');
            $vendedorNorte->save();
        }
        $vendedorNorte->syncRoles(['vendedor_zona']);

        Customer::updateOrCreate(
            ['name' => 'Dulcería La Piñata Feliz'],
            ['zone_id' => $zonaCentro->id, 'business_type' => 'Dulcería menor', 'contact_name' => 'Doña Rosa', 'phone' => '3310001122', 'address' => 'Calle Juárez #88', 'latitude' => 20.6752100, 'longitude' => -103.3474000, 'price_tier' => 'zone', 'credit_limit' => 8000]
        );
        Customer::updateOrCreate(
            ['name' => 'Abarrotes Don Pepe'],
            ['zone_id' => $zonaNorte->id, 'business_type' => 'Tiendita', 'contact_name' => 'José Hernández', 'phone' => '3310003344', 'address' => 'Av. Patria #410', 'latitude' => 20.7031500, 'longitude' => -103.3598000, 'price_tier' => 'zone', 'credit_limit' => 5000]
        );
        Customer::updateOrCreate(
            ['name' => 'Minisúper El Trebol'],
            ['zone_id' => $zonaSur->id, 'business_type' => 'Minisúper', 'contact_name' => 'Marta Gómez', 'phone' => '3310005566', 'address' => 'Av. Colón #1250', 'latitude' => 20.6378400, 'longitude' => -103.3629000, 'price_tier' => 'wholesale', 'credit_limit' => 15000]
        );

        $sampleProducts = [
            [
                'sku' => 'DLR-MAZ-30',
                'name' => 'Mazapán De la Rosa Original',
                'brand' => 'De la Rosa',
                'category_id' => $catMazapan->id,
                'base_unit_name' => 'BOLSA CON 30 PIEZA',
                'base_cost' => 68.00,
                'min_stock_global' => 40,
                'initial_warehouse_boxes' => 25,
                'initial_branch_units' => 15,
                'presentations' => [
                    [
                        'name' => 'BOLSA CON 30 PIEZA',
                        'barcode' => '7501011100011',
                        'conversion_factor' => 1,
                        'is_base' => true,
                        'is_default_purchase' => false,
                        'is_default_sale' => true,
                        'price_public' => 88.00,
                        'price_wholesale' => 82.00,
                        'price_zone' => 79.00,
                    ],
                    [
                        'name' => 'CARTON CON 20 BOLSA',
                        'barcode' => '7501011100028',
                        'conversion_factor' => 20,
                        'is_base' => false,
                        'is_default_purchase' => true,
                        'is_default_sale' => false,
                        'price_public' => 1680.00,
                        'price_wholesale' => 1590.00,
                        'price_zone' => 1540.00,
                    ],
                ],
            ],
            [
                'sku' => 'RIC-PAL-10',
                'name' => 'Paleta Payaso Clásica',
                'brand' => 'Ricolino',
                'category_id' => $catChocolates->id,
                'base_unit_name' => 'CAJA CON 10 PIEZAS',
                'base_cost' => 135.00,
                'min_stock_global' => 30,
                'initial_warehouse_boxes' => 18,
                'initial_branch_units' => 12,
                'presentations' => [
                    [
                        'name' => 'CAJA CON 10 PIEZAS',
                        'barcode' => '7501000100101',
                        'conversion_factor' => 1,
                        'is_base' => true,
                        'is_default_purchase' => false,
                        'is_default_sale' => true,
                        'price_public' => 175.00,
                        'price_wholesale' => 165.00,
                        'price_zone' => 159.00,
                    ],
                    [
                        'name' => 'CARTON CON 12 CAJAS',
                        'barcode' => '7501000100118',
                        'conversion_factor' => 12,
                        'is_base' => false,
                        'is_default_purchase' => true,
                        'is_default_sale' => false,
                        'price_public' => 2020.00,
                        'price_wholesale' => 1920.00,
                        'price_zone' => 1860.00,
                    ],
                ],
            ],
            [
                'sku' => 'DLR-PUL-20',
                'name' => 'Pulparindo Original',
                'brand' => 'De la Rosa',
                'category_id' => $catGomitas->id,
                'base_unit_name' => 'CAJA CON 20 PIEZAS',
                'base_cost' => 42.00,
                'min_stock_global' => 50,
                'initial_warehouse_boxes' => 30,
                'initial_branch_units' => 20,
                'presentations' => [
                    [
                        'name' => 'CAJA CON 20 PIEZAS',
                        'barcode' => '7501011100202',
                        'conversion_factor' => 1,
                        'is_base' => true,
                        'is_default_purchase' => false,
                        'is_default_sale' => true,
                        'price_public' => 58.00,
                        'price_wholesale' => 53.00,
                        'price_zone' => 50.00,
                    ],
                    [
                        'name' => 'CARTON CON 24 CAJAS',
                        'barcode' => '7501011100219',
                        'conversion_factor' => 24,
                        'is_base' => false,
                        'is_default_purchase' => true,
                        'is_default_sale' => false,
                        'price_public' => 1320.00,
                        'price_wholesale' => 1230.00,
                        'price_zone' => 1180.00,
                    ],
                ],
            ],
            [
                'sku' => 'VER-TAR-40',
                'name' => 'Paleta Tarrito Vero',
                'brand' => 'Vero',
                'category_id' => $catPaletas->id,
                'base_unit_name' => 'BOLSA CON 40 PIEZAS',
                'base_cost' => 52.00,
                'min_stock_global' => 35,
                'initial_warehouse_boxes' => 20,
                'initial_branch_units' => 10,
                'presentations' => [
                    [
                        'name' => 'BOLSA CON 40 PIEZAS',
                        'barcode' => '7501012200301',
                        'conversion_factor' => 1,
                        'is_base' => true,
                        'is_default_purchase' => false,
                        'is_default_sale' => true,
                        'price_public' => 70.00,
                        'price_wholesale' => 65.00,
                        'price_zone' => 62.00,
                    ],
                    [
                        'name' => 'CARTON CON 16 BOLSAS',
                        'barcode' => '7501012200318',
                        'conversion_factor' => 16,
                        'is_base' => false,
                        'is_default_purchase' => true,
                        'is_default_sale' => false,
                        'price_public' => 1070.00,
                        'price_wholesale' => 1000.00,
                        'price_zone' => 960.00,
                    ],
                ],
            ],
        ];

        foreach ($sampleProducts as $item) {
            $product = Product::query()->where('sku', $item['sku'])->first();
            if ($product) {
                continue;
            }

            $product = Product::create([
                'sku' => $item['sku'],
                'name' => $item['name'],
                'brand' => $item['brand'],
                'category_id' => $item['category_id'],
                'base_unit_name' => $item['base_unit_name'],
                'base_cost' => $item['base_cost'],
                'track_expiry' => true,
                'min_stock_global' => $item['min_stock_global'],
                'is_active' => true,
            ]);

            $boxPresentation = null;
            $basePresentation = null;

            foreach ($item['presentations'] as $presData) {
                $pres = $product->presentations()->create($presData);
                if ($pres->conversion_factor > 1) {
                    $boxPresentation = $pres;
                } else {
                    $basePresentation = $pres;
                }
            }

            if ($boxPresentation) {
                $inventoryService->applyMovement(
                    locationId: $almacen->id,
                    product: $product,
                    presentation: $boxPresentation,
                    presentationQty: $item['initial_warehouse_boxes'],
                    movementType: 'adjustment_in',
                    userId: $admin->id,
                    unitBaseCost: (float) $product->base_cost,
                    notes: 'Inventario inicial de arranque en Almacén General',
                    batchCode: 'INI-'.now()->format('Ym'),
                    expiresAt: now()->addMonths(8)->toDateString(),
                );
            }

            if ($basePresentation) {
                $inventoryService->applyMovement(
                    locationId: $matrizTienda->id,
                    product: $product,
                    presentation: $basePresentation,
                    presentationQty: $item['initial_branch_units'],
                    movementType: 'adjustment_in',
                    userId: $admin->id,
                    unitBaseCost: (float) $product->base_cost,
                    notes: 'Inventario inicial en Matriz Público',
                );

                $inventoryService->applyMovement(
                    locationId: $sucCentro->id,
                    product: $product,
                    presentation: $basePresentation,
                    presentationQty: (int) floor($item['initial_branch_units'] / 2),
                    movementType: 'adjustment_in',
                    userId: $admin->id,
                    unitBaseCost: (float) $product->base_cost,
                    notes: 'Inventario inicial en Sucursal Centro',
                );
            }
        }
    }
}
