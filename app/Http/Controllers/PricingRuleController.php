<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Models\PricingRule;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class PricingRuleController extends Controller
{
    public function index(): Response
    {
        $structured = PricingRule::getStructuredRules();

        $categories = Category::query()
            ->withCount('products')
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(function (Category $cat) use ($structured) {
                $rule = $structured['by_category'][$cat->id] ?? null;

                return [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'products_count' => $cat->products_count,
                    'has_custom_rule' => $rule !== null,
                    'margin_public' => $rule['margin_public'] ?? $structured['global']['margin_public'],
                    'margin_wholesale' => $rule['margin_wholesale'] ?? $structured['global']['margin_wholesale'],
                    'margin_zone' => $rule['margin_zone'] ?? $structured['global']['margin_zone'],
                    'rounding_mode' => $rule['rounding_mode'] ?? $structured['global']['rounding_mode'],
                ];
            });

        $products = Product::query()
            ->with(['category', 'presentations'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Product $p) => [
                'id' => $p->id,
                'sku' => $p->sku,
                'name' => $p->name,
                'category_id' => $p->category_id,
                'category_name' => $p->category?->name ?? 'Sin categoría',
                'base_cost' => (float) $p->base_cost,
                'base_unit_name' => $p->base_unit_name,
                'presentations_count' => $p->presentations->where('is_active', true)->count(),
            ]);

        return Inertia::render('Pricing/Index', [
            'globalRule' => $structured['global'],
            'categories' => $categories,
            'products' => $products,
        ]);
    }

    public function saveRule(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'scope' => ['required', 'in:global,category'],
            'category_id' => ['nullable', 'required_if:scope,category', 'exists:categories,id'],
            'margin_public' => ['required', 'numeric', 'min:0', 'max:500'],
            'margin_wholesale' => ['required', 'numeric', 'min:0', 'max:500'],
            'margin_zone' => ['required', 'numeric', 'min:0', 'max:500'],
            'rounding_mode' => ['required', 'in:none,half,integer'],
        ]);

        if ($validated['scope'] === 'global') {
            PricingRule::updateOrCreate(
                ['scope' => 'global', 'category_id' => null],
                [
                    'margin_public' => $validated['margin_public'],
                    'margin_wholesale' => $validated['margin_wholesale'],
                    'margin_zone' => $validated['margin_zone'],
                    'rounding_mode' => $validated['rounding_mode'],
                ]
            );

            return back()->with('success', 'Márgenes estándar globales guardados.');
        }

        PricingRule::updateOrCreate(
            ['scope' => 'category', 'category_id' => $validated['category_id']],
            [
                'margin_public' => $validated['margin_public'],
                'margin_wholesale' => $validated['margin_wholesale'],
                'margin_zone' => $validated['margin_zone'],
                'rounding_mode' => $validated['rounding_mode'],
            ]
        );

        return back()->with('success', 'Regla de margen por categoría guardada.');
    }

    public function deleteCategoryRule(Category $category): RedirectResponse
    {
        PricingRule::query()
            ->where('scope', 'category')
            ->where('category_id', $category->id)
            ->delete();

        return back()->with('success', "La categoría \"{$category->name}\" ahora hereda el margen global.");
    }

    public function applyBulk(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'target' => ['required', 'in:all,category,selected'],
            'category_id' => ['nullable', 'required_if:target,category', 'exists:categories,id'],
            'product_ids' => ['nullable', 'required_if:target,selected', 'array', 'min:1'],
            'product_ids.*' => ['integer', 'exists:products,id'],
            'margin_public' => ['required', 'numeric', 'min:0', 'max:500'],
            'margin_wholesale' => ['required', 'numeric', 'min:0', 'max:500'],
            'margin_zone' => ['required', 'numeric', 'min:0', 'max:500'],
            'rounding_mode' => ['required', 'in:none,half,integer'],
        ]);

        $query = Product::query()->with('presentations')->where('is_active', true);

        if ($validated['target'] === 'category') {
            $query->where('category_id', $validated['category_id']);
        } elseif ($validated['target'] === 'selected') {
            $query->whereIn('id', $validated['product_ids']);
        }

        $products = $query->get();
        $userId = $request->user()?->id ?? User::query()->value('id');
        $updatedCount = 0;

        DB::transaction(function () use ($products, $validated, $userId, &$updatedCount) {
            foreach ($products as $product) {
                $baseCost = (float) $product->base_cost;
                if ($baseCost <= 0) {
                    continue;
                }

                foreach ($product->presentations->where('is_active', true) as $pres) {
                    $presCost = $baseCost * $pres->conversion_factor;
                    $pres->update([
                        'price_public' => PricingRule::applyRounding($presCost * (1 + $validated['margin_public'] / 100), $validated['rounding_mode']),
                        'price_wholesale' => PricingRule::applyRounding($presCost * (1 + $validated['margin_wholesale'] / 100), $validated['rounding_mode']),
                        'price_zone' => PricingRule::applyRounding($presCost * (1 + $validated['margin_zone'] / 100), $validated['rounding_mode']),
                    ]);
                }

                $product->refresh()->load('presentations');

                ProductCostHistory::create([
                    'product_id' => $product->id,
                    'user_id' => $userId,
                    'old_base_cost' => $baseCost,
                    'new_base_cost' => $baseCost,
                    'source_type' => 'bulk_margin',
                    'reason' => "Aplicación masiva de margen ({$validated['margin_public']}% / {$validated['margin_wholesale']}% / {$validated['margin_zone']}%)",
                    'prices_snapshot' => $product->presentations->where('is_active', true)->map(fn ($p) => [
                        'id' => $p->id,
                        'name' => $p->name,
                        'factor' => $p->conversion_factor,
                        'price_public' => $p->price_public,
                        'price_wholesale' => $p->price_wholesale,
                        'price_zone' => $p->price_zone,
                    ])->values()->all(),
                ]);

                $updatedCount++;
            }
        });

        return back()->with('success', "Márgenes aplicados a {$updatedCount} productos y todas sus presentaciones.");
    }
}
