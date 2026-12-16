<?php

namespace App\Http\Controllers;

use App\Models\Location;
use App\Models\Supplier;
use App\Models\Vehicle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LocationController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Locations/Index', [
            'locations' => Location::query()
                ->orderByDesc('is_central_warehouse')
                ->orderBy('name')
                ->get(),
            'suppliers' => Supplier::query()->orderBy('name')->get(),
            'vehicles' => Vehicle::query()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:30', 'unique:locations,code'],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:almacen_general,matriz_tienda,sucursal'],
            'address' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'is_central_warehouse' => ['boolean'],
            'allows_pos' => ['boolean'],
        ]);

        Location::create([
            ...$validated,
            'code' => strtoupper(trim($validated['code'])),
            'is_central_warehouse' => (bool) ($validated['is_central_warehouse'] ?? ($validated['type'] === 'almacen_general')),
            'allows_pos' => (bool) ($validated['allows_pos'] ?? ($validated['type'] !== 'almacen_general')),
            'is_active' => true,
        ]);

        return back()->with('success', 'Ubicación registrada correctamente.');
    }

    public function storeSupplier(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'rfc' => ['nullable', 'string', 'max:20'],
        ]);

        Supplier::create([...$validated, 'is_active' => true]);

        return back()->with('success', 'Proveedor registrado correctamente.');
    }

    public function storeVehicle(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'plate' => ['required', 'string', 'max:30', 'unique:vehicles,plate'],
            'brand' => ['nullable', 'string', 'max:80'],
            'model' => ['nullable', 'string', 'max:80'],
            'driver_default' => ['nullable', 'string', 'max:120'],
        ]);

        Vehicle::create([
            ...$validated,
            'plate' => strtoupper(trim($validated['plate'])),
            'is_active' => true,
        ]);

        return back()->with('success', 'Vehículo agregado a la flotilla.');
    }
}
