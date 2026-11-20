<?php

namespace App\Http\Controllers;

use App\Services\OpenMeteoService;
use Illuminate\Contracts\View\View;

class WeatherDashboardController extends Controller
{
    public function __construct(
        private readonly OpenMeteoService $weatherService,
    ) {}

    /**
     * Render the public API weather dashboard page.
     */
    public function index(): View
    {
        $defaultCity = (string) config('weather.default_city', 'makassar');
        $defaultDays = (int) config('weather.default_days', 7);
        $cacheTtlSeconds = (int) config('weather.cache_ttl_seconds', 300);

        return view('dashboard.index', [
            'cities' => $this->weatherService->getCitiesWithCacheStatus(),
            'defaultCity' => $defaultCity,
            'defaultDays' => $defaultDays,
            'allowedDays' => config('weather.allowed_days', [3, 5, 7]),
            'cacheTtlSeconds' => $cacheTtlSeconds,
            'cacheDriver' => (string) config('cache.default'),
            'dashboardConfig' => [
                'defaultCity' => $defaultCity,
                'defaultDays' => $defaultDays,
                'cacheTtlSeconds' => $cacheTtlSeconds,
                'endpoints' => [
                    'weather' => route('api.weather.index', [], false),
                    'cities' => route('api.weather.cities', [], false),
                    'clearCache' => route('api.weather.cache.clear', [], false),
                ],
            ],
        ]);
    }
}
