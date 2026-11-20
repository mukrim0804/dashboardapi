<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\WeatherQueryRequest;
use App\Services\OpenMeteoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WeatherController extends Controller
{
    public function __construct(
        private readonly OpenMeteoService $weatherService,
    ) {}

    /**
     * Return normalized current & forecast weather data for a selected Indonesian city.
     */
    public function index(WeatherQueryRequest $request): JsonResponse
    {
        $validated = $request->validated();

        $city = (string) ($validated['city'] ?? config('weather.default_city', 'makassar'));
        $days = (int) ($validated['days'] ?? config('weather.default_days', 7));
        $forceRefresh = $request->boolean('refresh');
        $simulateDown = $request->boolean('simulate_down');

        $payload = $this->weatherService->getWeather(
            citySlug: $city,
            days: $days,
            forceRefresh: $forceRefresh,
            simulateDown: $simulateDown,
        );

        return response()
            ->json($payload)
            ->header('X-Weather-Cache-Status', (string) $payload['meta']['cache_status'])
            ->header('X-Response-Time-Ms', (string) $payload['meta']['response_time_ms']);
    }

    /**
     * Return all supported Indonesian cities and their live cache states.
     */
    public function cities(): JsonResponse
    {
        $startedAt = hrtime(true);
        $cities = $this->weatherService->getCitiesWithCacheStatus();
        $elapsedMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

        return response()->json([
            'success' => true,
            'data' => $cities,
            'meta' => [
                'total_cities' => count($cities),
                'default_city' => config('weather.default_city', 'makassar'),
                'allowed_days' => config('weather.allowed_days', [3, 5, 7]),
                'cache_ttl_seconds' => (int) config('weather.cache_ttl_seconds', 300),
                'cache_driver' => (string) config('cache.default'),
                'response_time_ms' => $elapsedMs,
            ],
        ]);
    }

    /**
     * Clear fresh cache (and optionally stale fallback cache) for one city or all cities.
     */
    public function clearCache(Request $request): JsonResponse
    {
        $validCities = array_keys(config('weather.cities', []));

        $validated = $request->validate([
            'city' => ['nullable', 'string', Rule::in($validCities)],
            'include_stale' => ['sometimes', 'boolean'],
        ], [
            'city.in' => 'Kota yang dipilih tidak ditemukan.',
        ]);

        $result = $this->weatherService->clearCache(
            citySlug: $validated['city'] ?? null,
            includeStale: $request->boolean('include_stale'),
        );

        return response()->json($result);
    }
}
