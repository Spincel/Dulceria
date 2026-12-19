<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Inertia\Inertia;
use Inertia\Response;

class AuthController extends Controller
{
    public function showLogin(): Response|RedirectResponse
    {
        if (Auth::check()) {
            return redirect($this->homeFor(Auth::user()));
        }

        return Inertia::render('Auth/Login', [
            'demoAccounts' => app()->environment('local') ? [
                ['label' => 'Admin del Sistema', 'email' => 'admin@dulceria.local', 'password' => 'dulceria123', 'pin' => '1234'],
                ['label' => 'Gerente General (Matriz)', 'email' => 'gerente.general@dulceria.local', 'password' => 'dulceria123', 'pin' => '1234'],
                ['label' => 'Estadísticas y Pedidos', 'email' => 'estadisticas@dulceria.local', 'password' => 'dulceria123', 'pin' => '1234'],
                ['label' => 'Gerente Suc. Centro', 'email' => 'gerente.centro@dulceria.local', 'password' => 'dulceria123', 'pin' => '1234'],
                ['label' => 'Cajero Suc. Centro', 'email' => 'cajero.centro@dulceria.local', 'password' => 'dulceria123', 'pin' => '1234'],
                ['label' => 'Vendedor Zona Norte', 'email' => 'zona.norte@dulceria.local', 'password' => 'dulceria123', 'pin' => '1234'],
            ] : [],
        ]);
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'remember' => ['nullable', 'boolean'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            return back()
                ->withErrors(['email' => 'Credenciales inválidas o usuario desactivado.'])
                ->onlyInput('email');
        }

        Auth::login($user, (bool) ($credentials['remember'] ?? true));
        $request->session()->regenerate();

        $user->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended($this->homeFor($user));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function apiLogin(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:120'],
        ]);

        $user = User::with(['roles', 'location', 'assignedZone'])
            ->where('email', $credentials['email'])
            ->first();

        if (! $user || ! $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'Credenciales inválidas o usuario desactivado.'], 422);
        }

        $user->forceFill(['last_login_at' => now()])->save();
        $token = $user->createToken($credentials['device_name'] ?? 'dulceria-device')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $user->toAuthArray(includeOfflineVerifier: true),
        ]);
    }

    public function apiMe(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user()->load(['roles', 'location', 'assignedZone']);

        return response()->json([
            'user' => $user->toAuthArray(includeOfflineVerifier: true),
        ]);
    }

    public function apiVerifyPin(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pin' => ['required', 'string', 'min:4', 'max:6'],
        ]);

        /** @var User $user */
        $user = $request->user();

        if (! $user->verifyOfflinePin($validated['pin'])) {
            return response()->json(['valid' => false, 'message' => 'PIN incorrecto.'], 422);
        }

        return response()->json([
            'valid' => true,
            'user' => $user->load(['roles', 'location', 'assignedZone'])->toAuthArray(),
        ]);
    }

    public function apiLogout(Request $request): JsonResponse
    {
        $request->user()?->currentAccessToken()?->delete();

        return response()->json(['ok' => true]);
    }

    private function homeFor(User $user): string
    {
        if ($user->hasAnyRole(['admin', 'gerente_general', 'gerente_sucursal', 'estadisticas_pedidos'])) {
            return '/supervisor';
        }

        if ($user->hasRole('cajero')) {
            return '/pos';
        }

        if ($user->hasRole('vendedor_zona')) {
            return '/zona';
        }

        if ($user->hasAnyRole(['surtidor', 'almacen_jefe'])) {
            return '/warehouse/fulfillment';
        }

        return '/';
    }
}
