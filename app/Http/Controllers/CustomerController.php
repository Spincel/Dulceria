<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Location;
use App\Models\Zone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->string('search'));
        $zoneId = $request->integer('zone_id');
        $warehouse = Location::where('is_central_warehouse', true)->first() ?? Location::first();

        $customers = Customer::query()
            ->with('zone')
            ->withCount('orders')
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('contact_name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('rfc', 'like', "%{$search}%");
                });
            })
            ->when($zoneId > 0, fn ($q) => $q->where('zone_id', $zoneId))
            ->orderBy('name')
            ->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'zone_id' => $c->zone_id,
                'zone_name' => $c->zone?->name ?? 'Sin zona',
                'name' => $c->name,
                'business_type' => $c->business_type,
                'contact_name' => $c->contact_name,
                'phone' => $c->phone,
                'rfc' => $c->rfc,
                'address' => $c->address,
                'latitude' => $c->latitude !== null ? (float) $c->latitude : null,
                'longitude' => $c->longitude !== null ? (float) $c->longitude : null,
                'price_tier' => $c->price_tier,
                'credit_limit' => (float) $c->credit_limit,
                'current_balance' => (float) $c->current_balance,
                'notes' => $c->notes,
                'orders_count' => $c->orders_count,
                'is_active' => $c->is_active,
            ]);

        return Inertia::render('Customers/Index', [
            'customers' => $customers,
            'zones' => Zone::query()->withCount('customers')->orderBy('name')->get(),
            'warehouse' => $warehouse ? [
                'name' => $warehouse->name,
                'address' => $warehouse->address,
                'latitude' => $warehouse->latitude !== null ? (float) $warehouse->latitude : 20.66682,
                'longitude' => $warehouse->longitude !== null ? (float) $warehouse->longitude : -103.3502,
            ] : null,
            'filters' => [
                'search' => $search,
                'zone_id' => $zoneId ?: null,
            ],
        ]);
    }

    public function storeZone(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'code' => ['required', 'string', 'max:30', 'unique:zones,code'],
            'description' => ['nullable', 'string', 'max:255'],
        ]);

        Zone::create([
            ...$validated,
            'code' => strtoupper(trim($validated['code'])),
            'is_active' => true,
        ]);

        return back()->with('success', 'Zona/ruta creada correctamente.');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateCustomer($request);

        Customer::create([
            ...$validated,
            'rfc' => ! empty($validated['rfc']) ? strtoupper(trim($validated['rfc'])) : null,
            'credit_limit' => $validated['credit_limit'] ?? 0,
            'current_balance' => 0,
            'is_active' => true,
        ]);

        return back()->with('success', 'Establecimiento registrado en cartera con ubicación.');
    }

    public function update(Request $request, Customer $customer): RedirectResponse
    {
        $validated = $this->validateCustomer($request);

        $customer->update([
            ...$validated,
            'rfc' => ! empty($validated['rfc']) ? strtoupper(trim($validated['rfc'])) : null,
            'credit_limit' => $validated['credit_limit'] ?? $customer->credit_limit,
        ]);

        return back()->with('success', "Datos y ubicación de {$customer->name} actualizados.");
    }

    private function validateCustomer(Request $request): array
    {
        return $request->validate([
            'zone_id' => ['nullable', 'exists:zones,id'],
            'name' => ['required', 'string', 'max:255'],
            'business_type' => ['nullable', 'string', 'max:80'],
            'contact_name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'rfc' => ['nullable', 'string', 'max:20'],
            'address' => ['nullable', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'price_tier' => ['required', 'in:zone,wholesale,public'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'notes' => ['nullable', 'string'],
        ]);
    }
}
