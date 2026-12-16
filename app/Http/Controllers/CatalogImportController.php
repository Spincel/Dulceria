<?php

namespace App\Http\Controllers;

use App\Models\CatalogReference;
use App\Models\Category;
use App\Models\InventoryStock;
use App\Models\Location;
use App\Models\Product;
use App\Models\ProductPresentation;
use App\Models\User;
use App\Services\CatalogBackupParserService;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class CatalogImportController extends Controller
{
    public function index(Request $request): Response
    {
        $refSearch = trim((string) $request->string('ref_search'));

        $references = CatalogReference::query()
            ->when($refSearch !== '', function ($q) use ($refSearch) {
                $q->where('name', 'like', "%{$refSearch}%")
                    ->orWhere('barcode', 'like', "%{$refSearch}%")
                    ->orWhere('sku', 'like', "%{$refSearch}%");
            })
            ->latest('id')
            ->limit(40)
            ->get();

        return Inertia::render('Catalog/Import', [
            'locations' => Location::query()->where('is_active', true)->orderByDesc('is_central_warehouse')->get(),
            'referenceCount' => CatalogReference::query()->count(),
            'references' => $references,
            'refSearch' => $refSearch,
        ]);
    }

    public function downloadTemplate(): StreamedResponse
    {
        return response()->streamDownload(function () {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, [
                'sku',
                'codigo_barras',
                'nombre',
                'marca',
                'categoria',
                'unidad_base',
                'costo_base',
                'precio_publico',
                'precio_mayoreo',
                'precio_zona',
                'presentacion_caja',
                'factor_caja',
                'codigo_barras_caja',
                'precio_caja_publico',
                'precio_caja_mayoreo',
                'precio_caja_zona',
                'existencia_inicial',
            ]);
            fputcsv($out, [
                'DLR-MAZ-30',
                '7501011100011',
                'Mazapan De la Rosa Original',
                'De la Rosa',
                'Mazapanes y Cacahuates',
                'BOLSA CON 30 PIEZA',
                '68.00',
                '88.00',
                '82.00',
                '79.00',
                'CARTON CON 20 BOLSA',
                '20',
                '7501011100028',
                '1680.00',
                '1590.00',
                '1540.00',
                '500',
            ]);
            fclose($out);
        }, 'plantilla_catalogo_dulceria.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function preview(Request $request, CatalogBackupParserService $parser): JsonResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'max:51200'],
        ]);

        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'csv');
        $allowed = ['csv', 'txt', 'xlsx', 'xls', 'mdb', 'accdb', 'zip', 'sql'];

        if (! in_array($ext, $allowed, true)) {
            return response()->json([
                'message' => 'Formato no soportado directamente. Usa CSV, Excel (.xlsx/.xls), Access (.mdb/.accdb), ZIP o SQL.',
            ], 422);
        }

        $token = 'import_'.now()->format('Ymd_His').'_'.Str::random(6).'.'.$ext;
        $path = $file->storeAs('imports', $token, 'local');
        $fullPath = Storage::disk('local')->path($path);

        try {
            $inspected = $parser->inspectFile($fullPath, $file->getClientOriginalName());
        } catch (Throwable $e) {
            Storage::disk('local')->delete($path);

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'token' => $token,
            'original_name' => $file->getClientOriginalName(),
            ...$inspected,
        ]);
    }

    public function selectTable(Request $request, CatalogBackupParserService $parser): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/^import_[A-Za-z0-9_]+\.(csv|txt|xlsx|xls|mdb|accdb|zip|sql)$/'],
            'table' => ['required', 'string', 'max:255'],
        ]);

        $fullPath = Storage::disk('local')->path('imports/'.$validated['token']);
        if (! is_file($fullPath)) {
            return response()->json(['message' => 'El archivo temporal expiró. Súbelo nuevamente.'], 404);
        }

        try {
            $inspected = $parser->inspectFile($fullPath, $validated['token'], $validated['table']);
        } catch (Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'token' => $validated['token'],
            ...$inspected,
        ]);
    }

    public function execute(
        Request $request,
        CatalogBackupParserService $parser,
        InventoryService $inventoryService
    ): RedirectResponse {
        $validated = $request->validate([
            'token' => ['required', 'string', 'regex:/^import_[A-Za-z0-9_]+\.(csv|txt|xlsx|xls|mdb|accdb|zip|sql)$/'],
            'selected_table' => ['nullable', 'string', 'max:255'],
            'mode' => ['required', 'in:products,reference'],
            'location_id' => ['nullable', 'exists:locations,id'],
            'source_name' => ['nullable', 'string', 'max:120'],
            'mapping' => ['required', 'array'],
        ]);

        $fullPath = Storage::disk('local')->path('imports/'.$validated['token']);
        if (! is_file($fullPath)) {
            return back()->withErrors(['import' => 'El archivo temporal expiró. Súbelo de nuevo por favor.']);
        }

        $parsed = $parser->extractAllRows($fullPath, $validated['token'], $validated['selected_table'] ?? null);
        $headers = $parsed['headers'];
        $rows = $parsed['rows'];
        $mapping = $validated['mapping'];

        $colIndex = [];
        foreach ($mapping as $field => $headerName) {
            if ($headerName !== null && $headerName !== '') {
                $idx = array_search($headerName, $headers, true);
                if ($idx !== false) {
                    $colIndex[$field] = $idx;
                }
            }
        }

        if (! isset($colIndex['name'])) {
            return back()->withErrors(['import' => 'Debes mapear al menos la columna de Nombre del producto.']);
        }

        $userId = $request->user()?->id ?? User::query()->value('id');
        $importedCount = 0;

        DB::transaction(function () use ($rows, $colIndex, $validated, $inventoryService, $userId, &$importedCount) {
            foreach ($rows as $row) {
                $get = fn (string $field, string $default = '') => isset($colIndex[$field]) ? trim((string) ($row[$colIndex[$field]] ?? '')) : $default;

                $name = $get('name');
                if ($name === '') {
                    continue;
                }

                $barcode = $get('barcode');
                $sku = strtoupper($get('sku'));
                if ($sku === '' && $barcode !== '') {
                    $sku = 'SKU-'.$barcode;
                } elseif ($sku === '') {
                    $sku = 'SKU-'.Str::upper(Str::random(7));
                }

                $brand = $get('brand');
                $categoryName = $get('category');
                $baseUnit = strtoupper($get('base_unit') ?: 'PIEZA');
                $baseCost = $this->toNumber($get('base_cost', '0'));
                $pricePublic = $this->toNumber($get('price_public', '0'));
                $priceWholesale = $this->toNumber($get('price_wholesale', '0')) ?: $pricePublic;
                $priceZone = $this->toNumber($get('price_zone', '0')) ?: $priceWholesale;

                if ($validated['mode'] === 'reference') {
                    CatalogReference::updateOrCreate(
                        ['barcode' => $barcode ?: null, 'sku' => $sku],
                        [
                            'name' => $name,
                            'brand' => $brand ?: null,
                            'category_name' => $categoryName ?: null,
                            'base_unit_name' => $baseUnit,
                            'base_cost' => $baseCost,
                            'price_public' => $pricePublic,
                            'price_wholesale' => $priceWholesale,
                            'price_zone' => $priceZone,
                            'source_name' => $validated['source_name'] ?: 'Respaldo Importado',
                        ]
                    );
                    $importedCount++;
                    continue;
                }

                $categoryId = null;
                if ($categoryName !== '') {
                    $cat = Category::firstOrCreate(
                        ['slug' => Str::slug($categoryName) ?: 'cat-'.Str::lower(Str::random(5))],
                        ['name' => $categoryName, 'is_active' => true]
                    );
                    $categoryId = $cat->id;
                }

                $existingPres = $barcode !== ''
                    ? ProductPresentation::where('barcode', $barcode)->with('product')->first()
                    : null;

                $product = $existingPres?->product ?? Product::where('sku', $sku)->first();

                if (! $product) {
                    $product = Product::create([
                        'sku' => $sku,
                        'name' => $name,
                        'brand' => $brand ?: null,
                        'category_id' => $categoryId,
                        'base_unit_name' => $baseUnit,
                        'base_cost' => $baseCost,
                        'min_stock_global' => 0,
                        'track_expiry' => true,
                        'is_active' => true,
                    ]);
                } else {
                    $product->update([
                        'name' => $name,
                        'brand' => $brand ?: $product->brand,
                        'category_id' => $categoryId ?: $product->category_id,
                        'base_cost' => $baseCost > 0 ? $baseCost : $product->base_cost,
                    ]);
                }

                $basePres = $product->presentations()->where('conversion_factor', 1)->first();
                if (! $basePres) {
                    $basePres = $product->presentations()->create([
                        'name' => $baseUnit,
                        'barcode' => $barcode ?: null,
                        'conversion_factor' => 1,
                        'is_base' => true,
                        'is_default_sale' => true,
                        'price_public' => $pricePublic,
                        'price_wholesale' => $priceWholesale,
                        'price_zone' => $priceZone,
                        'is_active' => true,
                    ]);
                } else {
                    $basePres->update([
                        'barcode' => $barcode ?: $basePres->barcode,
                        'price_public' => $pricePublic > 0 ? $pricePublic : $basePres->price_public,
                        'price_wholesale' => $priceWholesale > 0 ? $priceWholesale : $basePres->price_wholesale,
                        'price_zone' => $priceZone > 0 ? $priceZone : $basePres->price_zone,
                    ]);
                }

                $boxName = strtoupper($get('box_name'));
                $boxFactor = (int) $this->toNumber($get('box_factor', '0'));
                if ($boxName !== '' && $boxFactor > 1) {
                    $boxBarcode = $get('box_barcode');
                    $boxPublic = $this->toNumber($get('box_price_public', '0')) ?: round($pricePublic * $boxFactor, 2);
                    $boxWholesale = $this->toNumber($get('box_price_wholesale', '0')) ?: round($priceWholesale * $boxFactor, 2);
                    $boxZone = $this->toNumber($get('box_price_zone', '0')) ?: round($priceZone * $boxFactor, 2);

                    $existingBox = $product->presentations()->where('conversion_factor', $boxFactor)->first();
                    if (! $existingBox) {
                        $product->presentations()->create([
                            'name' => $boxName,
                            'barcode' => $boxBarcode ?: null,
                            'conversion_factor' => $boxFactor,
                            'is_base' => false,
                            'is_default_purchase' => true,
                            'price_public' => $boxPublic,
                            'price_wholesale' => $boxWholesale,
                            'price_zone' => $boxZone,
                            'is_active' => true,
                        ]);
                    }
                }

                $initialStock = (int) floor($this->toNumber($get('initial_stock', '0')));
                if (! empty($validated['location_id']) && $initialStock > 0) {
                    $alreadyHasStock = InventoryStock::where('location_id', $validated['location_id'])
                        ->where('product_id', $product->id)
                        ->exists();

                    if (! $alreadyHasStock) {
                        $inventoryService->applyMovement(
                            locationId: (int) $validated['location_id'],
                            product: $product,
                            presentation: $basePres,
                            presentationQty: $initialStock,
                            movementType: 'adjustment_in',
                            userId: $userId,
                            unitBaseCost: (float) $product->base_cost,
                            notes: 'Importación inicial de respaldo / catálogo',
                        );
                    }
                }

                $importedCount++;
            }
        });

        Storage::disk('local')->delete('imports/'.$validated['token']);

        $targetLabel = $validated['mode'] === 'reference'
            ? 'Catálogo de Referencia (listo para buscar por código de barras)'
            : 'Catálogo de Productos';

        return redirect()->route('catalog.import.index')
            ->with('success', "Importación completada: {$importedCount} registros cargados en {$targetLabel}.");
    }

    private function toNumber(string $value): float
    {
        $clean = preg_replace('/[^0-9.\-]/', '', str_replace(',', '', $value));

        return is_numeric($clean) ? (float) $clean : 0.0;
    }
}
