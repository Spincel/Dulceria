<?php

namespace App\Http\Controllers;

use App\Models\Category;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class CategoryController extends Controller
{
    public function index(): Response
    {
        $categories = Category::query()
            ->withCount('products')
            ->orderBy('name')
            ->get();

        return Inertia::render('Categories/Index', [
            'categories' => $categories,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
        ]);

        $name = trim($validated['name']);
        $baseSlug = Str::slug($name);
        $slug = $baseSlug ?: 'categoria-'.Str::lower(Str::random(5));

        if (Category::where('slug', $slug)->exists()) {
            $slug .= '-'.Str::lower(Str::random(4));
        }

        Category::create([
            'name' => $name,
            'slug' => $slug,
            'is_active' => true,
        ]);

        return back()->with('success', "Categoría \"{$name}\" creada correctamente.");
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'is_active' => ['boolean'],
        ]);

        $name = trim($validated['name']);
        $slug = Str::slug($name) ?: $category->slug;

        $request->validate([
            'name' => [Rule::unique('categories', 'name')->ignore($category->id)],
        ]);

        if (Category::where('slug', $slug)->where('id', '!=', $category->id)->exists()) {
            $slug .= '-'.$category->id;
        }

        $category->update([
            'name' => $name,
            'slug' => $slug,
            'is_active' => (bool) ($validated['is_active'] ?? $category->is_active),
        ]);

        return back()->with('success', "Categoría \"{$name}\" actualizada.");
    }

    public function destroy(Category $category): RedirectResponse
    {
        if ($category->products()->exists()) {
            return back()->withErrors([
                'category' => "No puedes eliminar \"{$category->name}\" porque tiene productos asociados. Desactívala si ya no la usas.",
            ]);
        }

        $category->delete();

        return back()->with('success', 'Categoría eliminada.');
    }
}
