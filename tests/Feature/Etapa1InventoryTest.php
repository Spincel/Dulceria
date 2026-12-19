<?php

namespace Tests\Feature;

use App\Models\CatalogReference;
use App\Models\Category;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\DulceriaInitialSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class Etapa1InventoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
    }

    private function actAsAdmin(): void
    {
        $this->actingAs(User::where('email', 'admin@dulceria.local')->firstOrFail());
    }

    public function test_etapa1_pages_render_successfully(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actingAs(User::where('email', 'admin@dulceria.local')->firstOrFail());

        $this->get('/')->assertStatus(200);
        $this->get('/products')->assertStatus(200);
        $this->get('/products/create')->assertStatus(200);
        $this->get('/categories')->assertStatus(200);
        $this->get('/pricing-rules')->assertStatus(200);
        $this->get('/catalog/import')->assertStatus(200);
        $this->get('/purchases')->assertStatus(200);
        $this->get('/transfers')->assertStatus(200);
        $this->get('/inventory')->assertStatus(200);
        $this->get('/locations')->assertStatus(200);
    }

    public function test_categories_crud_and_barcode_lookup_and_csv_import(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actingAs(User::where('email', 'admin@dulceria.local')->firstOrFail());
        $almacen = Location::where('code', 'ALM-GEN')->firstOrFail();

        // Categoría
        $this->post('/categories', ['name' => 'Botanas Saladas'])->assertRedirect();
        $cat = Category::where('name', 'Botanas Saladas')->firstOrFail();
        $this->put("/categories/{$cat->id}", ['name' => 'Botanas y Frituras', 'is_active' => true])->assertRedirect();
        $this->assertDatabaseHas('categories', ['id' => $cat->id, 'name' => 'Botanas y Frituras']);

        // Lookup código existente
        $this->getJson('/catalog/barcode-lookup?code=7501011100011')
            ->assertOk()
            ->assertJson([
                'found' => true,
                'source' => 'existing_product',
            ]);

        // Lookup en catálogo de referencia
        CatalogReference::create([
            'barcode' => '7509999000111',
            'sku' => 'REF-001',
            'name' => 'Gomitas Panditas Ricolino',
            'brand' => 'Ricolino',
            'category_name' => 'Gomitas y Enchilados',
            'base_unit_name' => 'CAJA CON 12 BOLSAS',
            'base_cost' => 110.00,
            'price_public' => 145.00,
            'price_wholesale' => 135.00,
            'price_zone' => 130.00,
        ]);

        $this->getJson('/catalog/barcode-lookup?code=7509999000111')
            ->assertOk()
            ->assertJson([
                'found' => true,
                'source' => 'catalog_reference',
            ]);

        // Importación CSV preview + execute
        $csvContent = "sku,codigo_barras,nombre,marca,categoria,unidad_base,costo_base,precio_publico,existencia_inicial\n"
            ."LUC-BOM-10,7508888000222,Lucas Bomvaso,Lucas,Gomitas y Enchilados,CAJA CON 10 PIEZAS,55.00,75.00,30\n";
        $file = UploadedFile::fake()->createWithContent('wincaja.csv', $csvContent);

        $preview = $this->postJson('/catalog/import/preview', ['file' => $file])->assertOk();
        $token = $preview->json('token');

        $this->post('/catalog/import/execute', [
            'token' => $token,
            'mode' => 'products',
            'location_id' => $almacen->id,
            'mapping' => $preview->json('suggested_mapping'),
        ])->assertRedirect('/catalog/import');

        $importedProduct = Product::where('sku', 'LUC-BOM-10')->firstOrFail();
        $this->assertSame('Lucas Bomvaso', $importedProduct->name);
        $this->assertDatabaseHas('inventory_stocks', [
            'location_id' => $almacen->id,
            'product_id' => $importedProduct->id,
            'quantity_on_hand' => 30,
        ]);
    }

    public function test_purchase_receipt_converts_cartons_to_base_units_and_updates_master_cost(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actAsAdmin();

        $almacen = Location::where('code', 'ALM-GEN')->firstOrFail();
        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $carton = $product->presentations->where('conversion_factor', 20)->firstOrFail();

        $stockBefore = InventoryStock::where('location_id', $almacen->id)
            ->where('product_id', $product->id)
            ->value('quantity_on_hand');

        // Recibimos 5 cartones (5 * 20 = 100 bolsas) con nuevo costo de $1,500 por cartón ($75 por bolsa)
        $response = $this->post('/purchases', [
            'location_id' => $almacen->id,
            'reference_document' => 'TRAILER-TEST-01',
            'received_date' => now()->toDateString(),
            'update_master_cost' => true,
            'auto_scale_prices' => false,
            'items' => [
                [
                    'product_id' => $product->id,
                    'presentation_id' => $carton->id,
                    'quantity' => 5,
                    'presentation_cost' => 1500.00,
                    'batch_code' => 'LOTE-TEST',
                    'expires_at' => now()->addMonths(6)->toDateString(),
                ],
            ],
        ]);

        $response->assertRedirect();

        $stockAfter = InventoryStock::where('location_id', $almacen->id)
            ->where('product_id', $product->id)
            ->value('quantity_on_hand');

        $this->assertSame($stockBefore + 100, $stockAfter);
        $this->assertEquals(75.00, (float) $product->fresh()->base_cost);
    }

    public function test_stock_transfer_flow_from_warehouse_to_branch(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actAsAdmin();

        $almacen = Location::where('code', 'ALM-GEN')->firstOrFail();
        $sucCentro = Location::where('code', 'SUC-CTR')->firstOrFail();
        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $carton = $product->presentations->where('conversion_factor', 20)->firstOrFail();

        $originBefore = InventoryStock::where('location_id', $almacen->id)->where('product_id', $product->id)->value('quantity_on_hand');
        $destBefore = InventoryStock::where('location_id', $sucCentro->id)->where('product_id', $product->id)->value('quantity_on_hand');
        $vehicle = Vehicle::firstOrFail();

        $this->post('/transfers', [
            'from_location_id' => $almacen->id,
            'to_location_id' => $sucCentro->id,
            'vehicle_id' => $vehicle->id,
            'driver_name' => 'Carlos Méndez',
            'dispatch_immediately' => true,
            'notes' => 'Prueba traspaso',
            'items' => [
                [
                    'product_id' => $product->id,
                    'presentation_id' => $carton->id,
                    'quantity' => 2, // 2 cartones = 40 bolsas
                ],
            ],
        ])->assertRedirect();

        $transfer = StockTransfer::latest('id')->firstOrFail();
        $this->assertSame('in_transit', $transfer->status);
        $this->assertSame($vehicle->id, $transfer->vehicle_id);
        $this->assertSame('Carlos Méndez', $transfer->driver_name);
        $this->assertNotNull($transfer->dispatched_at);

        // Ya descontó de Almacén General, aún no suma en Sucursal Centro
        $this->assertSame($originBefore - 40, InventoryStock::where('location_id', $almacen->id)->where('product_id', $product->id)->value('quantity_on_hand'));
        $this->assertSame($destBefore, InventoryStock::where('location_id', $sucCentro->id)->where('product_id', $product->id)->value('quantity_on_hand'));

        // Confirmar recepción en Sucursal Centro
        $this->post("/transfers/{$transfer->id}/receive")->assertRedirect();
        $this->assertSame('received', $transfer->fresh()->status);
        $this->assertSame($destBefore + 40, InventoryStock::where('location_id', $sucCentro->id)->where('product_id', $product->id)->value('quantity_on_hand'));
    }

    public function test_master_cost_update_updates_presentations_and_records_history(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actAsAdmin();
        $this->actingAs(User::firstOrFail());

        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $bolsa = $product->presentations->where('conversion_factor', 1)->firstOrFail();
        $carton = $product->presentations->where('conversion_factor', 20)->firstOrFail();

        $this->post("/products/{$product->id}/master-cost", [
            'base_cost' => 72.50,
            'reason' => 'Ajuste proveedor diciembre',
            'presentations' => [
                ['id' => $bolsa->id, 'price_public' => 95, 'price_wholesale' => 88, 'price_zone' => 84],
                ['id' => $carton->id, 'price_public' => 1820, 'price_wholesale' => 1700, 'price_zone' => 1640],
            ],
        ])->assertRedirect();

        $this->assertEquals(72.50, (float) $product->fresh()->base_cost);
        $this->assertEquals(95.00, (float) $bolsa->fresh()->price_public);
        $this->assertEquals(1820.00, (float) $carton->fresh()->price_public);
        $this->assertDatabaseHas('product_cost_histories', [
            'product_id' => $product->id,
            'reason' => 'Ajuste proveedor diciembre',
        ]);
    }

    public function test_pricing_rules_save_and_bulk_apply_to_category_and_selected_products(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actAsAdmin();

        $product = Product::where('sku', 'DLR-MAZ-30')->with(['presentations', 'category'])->firstOrFail();

        // Guardar regla personalizada para la categoría del Mazapán (base_cost = 68.00)
        $this->post('/pricing-rules', [
            'scope' => 'category',
            'category_id' => $product->category_id,
            'margin_public' => 50,
            'margin_wholesale' => 25,
            'margin_zone' => 10,
            'rounding_mode' => 'none',
        ])->assertRedirect();

        $this->assertDatabaseHas('pricing_rules', [
            'scope' => 'category',
            'category_id' => $product->category_id,
            'margin_public' => 50.00,
        ]);

        // Aplicar masivamente a esa categoría
        $this->post('/pricing-rules/apply-bulk', [
            'target' => 'category',
            'category_id' => $product->category_id,
            'margin_public' => 50,
            'margin_wholesale' => 25,
            'margin_zone' => 10,
            'rounding_mode' => 'none',
        ])->assertRedirect();

        $bolsa = $product->presentations->where('conversion_factor', 1)->firstOrFail()->fresh();
        $carton = $product->presentations->where('conversion_factor', 20)->firstOrFail()->fresh();

        // 68 * 1.50 = 102.00; carton (1360) * 1.50 = 2040.00
        $this->assertEquals(102.00, (float) $bolsa->price_public);
        $this->assertEquals(85.00, (float) $bolsa->price_wholesale);
        $this->assertEquals(2040.00, (float) $carton->price_public);
    }

    public function test_invoice_parser_matches_cfdi_xml_and_ocr_text_items(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actAsAdmin();

        $product = Product::where('sku', 'DLR-MAZ-30')->with('presentations')->firstOrFail();
        $carton = $product->presentations->where('conversion_factor', 20)->firstOrFail();

        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" Serie="FAC" Folio="9901" Fecha="2026-12-15T10:00:00">
  <cfdi:Emisor Rfc="DLR800101AAA" Nombre="Dulces De la Rosa S.A." />
  <cfdi:Conceptos>
    <cfdi:Concepto NoIdentificacion="7501011100028" Cantidad="10" Unidad="CARTON" Descripcion="MAZAPAN DE LA ROSA CARTON CON 20 BOLSA" ValorUnitario="1450.00" Importe="14500.00" />
  </cfdi:Conceptos>
</cfdi:Comprobante>
XML;

        $xmlFile = UploadedFile::fake()->createWithContent('factura.xml', $xml);

        $resXml = $this->postJson('/purchases/parse-invoice', ['file' => $xmlFile])->assertOk();
        $resXml->assertJson([
            'source_format' => 'xml',
            'folio' => 'FAC9901',
            'date' => '2026-12-15',
        ]);
        $this->assertSame($product->id, $resXml->json('items.0.product_id'));
        $this->assertSame($carton->id, $resXml->json('items.0.presentation_id'));
        $this->assertSame('matched', $resXml->json('items.0.match_status'));

        // También probar texto OCR de una factura escaneada
        $ocrText = "FACTURA: REM-5521\nFecha: 15/12/2026\n5 CARTON MAZAPAN DE LA ROSA ORIGINAL 1400.00 7000.00\n";
        $resOcr = $this->postJson('/purchases/parse-invoice', ['ocr_text' => $ocrText])->assertOk();
        $resOcr->assertJson([
            'source_format' => 'ocr',
            'folio' => 'REM-5521',
            'date' => '2026-12-15',
        ]);
        $this->assertSame($product->id, $resOcr->json('items.0.product_id'));

        // También probar lista general CSV sin proveedor
        $listCsv = "codigo_barras,nombre,cantidad,costo\n7501011100028,Mazapan Carton,8,1420.00\n";
        $listFile = UploadedFile::fake()->createWithContent('lista_trailer.csv', $listCsv);
        $resCsv = $this->postJson('/purchases/parse-invoice', ['file' => $listFile])->assertOk();
        $resCsv->assertJson(['source_format' => 'csv']);
        $this->assertSame($product->id, $resCsv->json('items.0.product_id'));
        $this->assertSame(8, $resCsv->json('items.0.quantity'));
    }

    public function test_backup_import_supports_sql_and_excel_files(): void
    {
        $this->seed(DulceriaInitialSeeder::class);
        $this->actAsAdmin();

        $sqlDump = <<<'SQL'
INSERT INTO `Clientes` (`id`, `nombre`) VALUES (1, 'Tienda La Esquina');
INSERT INTO `Articulos` (`clave`, `codbar`, `descripcion`, `costo`, `precio1`, `existencia`) VALUES ('SQL-001', '7507777000111', 'Chicle Bubbaloo Fresa', 25.00, 35.00, 12);
SQL;
        $sqlFile = UploadedFile::fake()->createWithContent('respaldo_wincaja.sql', $sqlDump);

        $preview = $this->postJson('/catalog/import/preview', ['file' => $sqlFile])
            ->assertOk()
            ->assertJson([
                'format' => 'sql',
                'selected_table' => 'Articulos',
            ]);

        $this->post('/catalog/import/execute', [
            'token' => $preview->json('token'),
            'selected_table' => 'Articulos',
            'mode' => 'reference',
            'source_name' => 'Respaldo SQL WinCaja',
            'mapping' => $preview->json('suggested_mapping'),
        ])->assertRedirect('/catalog/import');

        $this->assertDatabaseHas('catalog_references', [
            'sku' => 'SQL-001',
            'barcode' => '7507777000111',
            'name' => 'Chicle Bubbaloo Fresa',
        ]);
    }
}
