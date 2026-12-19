<?php

namespace App\Http\Middleware;

use App\Services\AlertService;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'auth' => [
                'user' => fn () => $user
                    ? $user->loadMissing(['roles', 'location', 'assignedZone'])->toAuthArray()
                    : null,
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
            ],
            'alertsSummary' => fn () => $user
                ? app(AlertService::class)->getSummary(8, $user)
                : ['count' => 0, 'items' => []],
        ];
    }
}
