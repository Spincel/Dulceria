<?php

namespace App\Http\Controllers;

use App\Models\CatalogReference;
use App\Models\Category;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\ProductPresentation;
use App\Models\User;
use App\Services\PricingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ProductController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->string('search'));
        $categoryId = $request->integer('category_id');

        $products = Product::query()
            ->with(['category', 'presentations', 'stocks.location', 'costHistories' => fn ($q) => $q->limit(5)])
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('sku', 'like', "%{$search}%")
                        ->orWhere('brand', 'like', "%{$search}%")
                        ->orWhereHas('presentations', fn ($p) => $p->where('barcode', 'like', "%{$search}%"));
                });
            })
            ->when($categoryId > 0, fn ($q) => $q->where('category_id', $categoryId))
            ->orderBy('name')
            ->get()
            ->map(function (Product $product) {
                $totalBaseStock = $product->stocks->sum('quantity_on_hand');

                return [
                    'id' => $product->id,
                    'sku' => $product->sku,
                    'name' => $product->name,
                    'brand' => $product->brand,
                    'category_id' => $product->category_id,
                    'category_name' => $product->category?->name,
                    'base_unit_name' => $product->base_unit_name,
                    'base_cost' => (float) $product->base_cost,
                    'track_expiry' => $product->track_expiry,
                    'min_stock_global' => $product->min_stock_global,
                    'total_base_stock' => $totalBaseStock,
                    'total_breakdown' => $product->formatBreakdown($totalBaseStock),
                    'presentations' => $product->presentations->where('is_active', true)->map(fn ($p) => [
                        'id' => $p->id,
                        'name' => $p->name,
                        'barcode' => $p->barcode,
                        'conversion_factor' => $p->conversion_factor,
                        'is_base' => $p->is_base,
                        'is_default_purchase' => $p->is_default_purchase,
                        'is_default_sale' => $p->is_default_sale,
                        'calculated_cost' => round((float) $product->base_cost * $p->conversion_factor, 2),
                        'price_public' => (float) $p->price_public,
                        'price_wholesale' => (float) $p->price_wholesale,
                        'price_zone' => (float) $p->price_zone,
                    ])->values(),
                    'stocks_by_location' => $product->stocks->map(fn ($s) => [
                        'location_name' => $s->location->name,
                        'quantity_on_hand' => $s->quantity_on_hand,
                        'available_quantity' => $s->available_quantity,
                        'breakdown' => $product->formatBreakdown($s->quantity_on_hand),
                    ])->values(),
                    'cost_histories' => $product->costHistories->map(fn ($h) => [
                        'id' => $h->id,
                        'old_base_cost' => (float) $h->old_base_cost,
                        'new_base_cost' => (float) $h->new_base_cost,
                        'source_type' => $h->source_type,
                        'reason' => $h->reason,
                        'created_at' => $h->created_at?->format('d/m/Y H:i'),
                    ])->values(),
                ];
            });

        return Inertia::render('Products/Index', [
            'products' => $products,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'pricingRules' => PricingRule::getStructuredRules(),
            'filters' => [
                'search' => $search,
                'category_id' => $categoryId ?: null,
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('Products/Form', [
            'product' => null,
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'pricingRules' => PricingRule::getStructuredRules(),
            'prefillCode' => trim((string) $request->string('code')),
        ]);
    }

    public function edit(Product $product): Response
    {
        $product->load('presentations');

        return Inertia::render('Products/Form', [
            'product' => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'brand' => $product->brand,
                'category_id' => $product->category_id,
                'base_unit_name' => $product->base_unit_name,
                'base_cost' => (float) $product->base_cost,
                'min_stock_global' => $product->min_stock_global,
                'track_expiry' => $product->track_expiry,
                'is_active' => $product->is_active,
                'presentations' => $product->presentations->where('is_active', true)->map(fn ($p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'barcode' => $p->barcode ?? '',
                    'conversion_factor' => $p->conversion_factor,
                    'price_public' => (float) $p->price_public,
                    'price_wholesale' => (float) $p->price_wholesale,
                    'price_zone' => (float) $p->price_zone,
                ])->values(),
            ],
            'categories' => Category::query()->where('is_active', true)->orderBy('name')->get(),
            'pricingRules' => PricingRule::getStructuredRules(),
            'prefillCode' => '',
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:60', 'unique:products,sku'],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'new_category_name' => ['nullable', 'string', 'max:120'],
            'base_unit_name' => ['required', 'string', 'max:120'],
            'base_cost' => ['required', 'numeric', 'min:0'],
            'min_stock_global' => ['nullable', 'integer', 'min:0'],
            'track_expiry' => ['boolean'],
            'presentations' => ['required', 'array', 'min:1'],
            'presentations.*.name' => ['required', 'string', 'max:140'],
            'presentations.*.barcode' => ['nullable', 'string', 'max:80', 'distinct', 'unique:product_presentations,barcode'],
            'presentations.*.conversion_factor' => ['required', 'integer', 'min:1'],
            'presentations.*.price_public' => ['required', 'numeric', 'min:0'],
            'presentations.*.price_wholesale' => ['required', 'numeric', 'min:0'],
            'presentations.*.price_zone' => ['required', 'numeric', 'min:0'],
        ]);

        DB::transaction(function () use ($validated) {
            $categoryId = $this->resolveCategoryId($validated['category_id'] ?? null, $validated['new_category_name'] ?? null);

            $product = Product::create([
                'sku' => strtoupper(trim($validated['sku'])),
                'name' => trim($validated['name']),
                'brand' => $validated['brand'] ?? null,
                'category_id' => $categoryId,
                'base_unit_name' => strtoupper(trim($validated['base_unit_name'])),
                'base_cost' => $validated['base_cost'],
                'min_stock_global' => $validated['min_stock_global'] ?? 0,
                'track_expiry' => (bool) ($validated['track_expiry'] ?? true),
                'is_active' => true,
            ]);

            foreach ($validated['presentations'] as $index => $pres) {
                $factor = (int) $pres['conversion_factor'];
                $product->presentations()->create([
                    'name' => strtoupper(trim($pres['name'])),
                    'barcode' => ! empty($pres['barcode']) ? trim($pres['barcode']) : null,
                    'conversion_factor' => $factor,
                    'is_base' => $factor === 1 && $index === 0,
                    'is_default_purchase' => $factor > 1,
                    'is_default_sale' => $factor === 1,
                    'price_public' => $pres['price_public'],
                    'price_wholesale' => $pres['price_wholesale'],
                    'price_zone' => $pres['price_zone'],
                    'is_active' => true,
                ]);
            }
        });

        return redirect()->route('products.index')->with('success', 'Producto y presentaciones guardados correctamente.');
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:60', Rule::unique('products', 'sku')->ignore($product->id)],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:100'],
            'category_id' => ['nullable', 'exists:categories,id'],
            'new_category_name' => ['nullable', 'string', 'max:120'],
            'base_unit_name' => ['required', 'string', 'max:120'],
            'base_cost' => ['required', 'numeric', 'min:0'],
            'min_stock_global' => ['nullable', 'integer', 'min:0'],
            'track_expiry' => ['boolean'],
            'presentations' => ['required', 'array', 'min:1'],
            'presentations.*.id' => ['nullable', 'integer'],
            'presentations.*.name' => ['required', 'string', 'max:140'],
            'presentations.*.barcode' => ['nullable', 'string', 'max:80', 'distinct'],
            'presentations.*.conversion_factor' => ['required', 'integer', 'min:1'],
            'presentations.*.price_public' => ['required', 'numeric', 'min:0'],
            'presentations.*.price_wholesale' => ['required', 'numeric', 'min:0'],
            'presentations.*.price_zone' => ['required', 'numeric', 'min:0'],
        ]);

        // Validar unicidad de códigos de barra excluyendo presentaciones de este producto
        foreach ($validated['presentations'] as $idx => $pres) {
            $barcode = ! empty($pres['barcode']) ? trim($pres['barcode']) : null;
            if ($barcode) {
                $conflict = ProductPresentation::query()
                    ->where('barcode', $barcode)
                    ->where('product_id', '!=', $product->id)
                    ->exists();
                if ($conflict) {
                    return back()->withErrors([
                        "presentations.{$idx}.barcode" => "El código de barras {$barcode} ya pertenece a otro producto.",
                    ]);
                }
            }
        }

        DB::transaction(function () use ($validated, $product) {
            $categoryId = $this->resolveCategoryId($validated['category_id'] ?? null, $validated['new_category_name'] ?? null);

            $product->update([
                'sku' => strtoupper(trim($validated['sku'])),
                'name' => trim($validated['name']),
                'brand' => $validated['brand'] ?? null,
                'category_id' => $categoryId,
                'base_unit_name' => strtoupper(trim($validated['base_unit_name'])),
                'base_cost' => $validated['base_cost'],
                'min_stock_global' => $validated['min_stock_global'] ?? 0,
                'track_expiry' => (bool) ($validated['track_expiry'] ?? true),
            ]);

            $keptIds = [];
            foreach ($validated['presentations'] as $index => $pres) {
                $factor = (int) $pres['conversion_factor'];
                $payload = [
                    'name' => strtoupper(trim($pres['name'])),
                    'barcode' => ! empty($pres['barcode']) ? trim($pres['barcode']) : null,
                    'conversion_factor' => $factor,
                    'is_base' => $factor === 1 && $index === 0,
                    'is_default_purchase' => $factor > 1,
                    'is_default_sale' => $factor === 1,
                    'price_public' => $pres['price_public'],
                    'price_wholesale' => $pres['price_wholesale'],
                    'price_zone' => $pres['price_zone'],
                    'is_active' => true,
                ];

                if (! empty($pres['id'])) {
                    $existing = $product->presentations()->whereKey($pres['id'])->first();
                    if ($existing) {
                        $existing->update($payload);
                        $keptIds[] = $existing->id;
                        continue;
                    }
                }

                $created = $product->presentations()->create($payload);
                $keptIds[] = $created->id;
            }

            $product->presentations()->whereNotIn('id', $keptIds)->update(['is_active' => false]);
        });

        return redirect()->route('products.index')->with('success', "Producto {$product->name} actualizado.");
    }

    public function updateMasterCost(Request $request, Product $product, PricingService $pricingService): RedirectResponse
    {
        $validated = $request->validate([
            'base_cost' => ['required', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
            'presentations' => ['required', 'array', 'min:1'],
            'presentations.*.id' => ['required', 'integer', 'exists:product_presentations,id'],
            'presentations.*.price_public' => ['required', 'numeric', 'min:0'],
            'presentations.*.price_wholesale' => ['required', 'numeric', 'min:0'],
            'presentations.*.price_zone' => ['required', 'numeric', 'min:0'],
        ]);

        $userId = $request->user()?->id ?? User::query()->value('id');

        $pricingService->updateMasterCostAndPrices(
            product: $product,
            newBaseCost: (float) $validated['base_cost'],
            presentationPrices: $validated['presentations'],
            userId: $userId,
            sourceType: 'manual',
            reason: $validated['reason'] ?? 'Actualización centralizada desde Catálogo',
        );

        return back()->with('success', "Costo maestro y precios de {$product->name} actualizados en todo el sistema.");
    }

    /**
     * Busca un código de barras o SKU en productos actuales y en el catálogo de referencia subido.
     */
    public function barcodeLookup(Request $request): JsonResponse
    {
        $code = trim((string) $request->string('code'));
        if ($code === '') {
            return response()->json(['found' => false]);
        }

        $existingPresentation = ProductPresentation::query()
            ->with('product')
            ->where('barcode', $code)
            ->first();

        if ($existingPresentation) {
            return response()->json([
                'found' => true,
                'source' => 'existing_product',
                'product' => [
                    'id' => $existingPresentation->product->id,
                    'sku' => $existingPresentation->product->sku,
                    'name' => $existingPresentation->product->name,
                    'presentation_name' => $existingPresentation->name,
                ],
            ]);
        }

        $existingBySku = Product::query()->where('sku', $code)->first();
        if ($existingBySku) {
            return response()->json([
                'found' => true,
                'source' => 'existing_product',
                'product' => [
                    'id' => $existingBySku->id,
                    'sku' => $existingBySku->sku,
                    'name' => $existingBySku->name,
                    'presentation_name' => $existingBySku->base_unit_name,
                ],
            ]);
        }

        $reference = CatalogReference::query()
            ->where('barcode', $code)
            ->orWhere('sku', $code)
            ->first();

        if ($reference) {
            return response()->json([
                'found' => true,
                'source' => 'catalog_reference',
                'reference' => [
                    'barcode' => $reference->barcode,
                    'sku' => $reference->sku,
                    'name' => $reference->name,
                    'brand' => $reference->brand,
                    'category_name' => $reference->category_name,
                    'base_unit_name' => $reference->base_unit_name,
                    'base_cost' => (float) $reference->base_cost,
                    'price_public' => (float) $reference->price_public,
                    'price_wholesale' => (float) $reference->price_wholesale,
                    'price_zone' => (float) $reference->price_zone,
                ],
            ]);
        }

        return response()->json(['found' => false]);
    }

    private function resolveCategoryId(?int $categoryId, ?string $newCategoryName): ?int
    {
        if (! $categoryId && ! empty($newCategoryName)) {
            $catName = trim($newCategoryName);
            $category = Category::firstOrCreate(
                ['slug' => Str::slug($catName) ?: 'cat-'.Str::lower(Str::random(5))],
                ['name' => $catName, 'is_active' => true]
            );

            return $category->id;
        }

        return $categoryId;
    }
}
