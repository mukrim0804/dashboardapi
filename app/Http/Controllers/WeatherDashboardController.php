<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetAppLocale;
use App\Services\OpenMeteoService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class WeatherDashboardController extends Controller
{
    public function __construct(
        private readonly OpenMeteoService $weatherService,
    ) {}

    /**
     * Switch application locale, persist shared cross-subdomain cookie, and redirect back cleanly.
     */
    public function switchLocale(Request $request, string $locale): RedirectResponse
    {
        $locale = in_array($locale, SetAppLocale::SUPPORTED_LOCALES, true) ? $locale : 'id';

        SetAppLocale::persistLocale($request, $locale);

        $previous = url()->previous();
        $parsed = parse_url($previous);
        $target = route('dashboard.index');

        if (is_array($parsed) && (! empty($parsed['path']) || ! empty($parsed['host']))) {
            $path = $parsed['path'] ?? '';

            if (! str_starts_with($path, '/lang/')) {
                $queryParams = [];
                if (! empty($parsed['query'])) {
                    parse_str($parsed['query'], $queryParams);
                    unset($queryParams['lang']);
                }

                $base = (! empty($parsed['scheme']) && ! empty($parsed['host']))
                    ? $parsed['scheme'].'://'.$parsed['host'].(! empty($parsed['port']) ? ':'.$parsed['port'] : '')
                    : '';

                $queryString = http_build_query($queryParams);
                $resolvedPath = $path !== '' ? $path : ($base === '' ? '/' : '');
                $target = $base.$resolvedPath.($queryString !== '' ? '?'.$queryString : '');
            }
        }

        return redirect()->to($target);
    }

    /**
     * Render the public API weather dashboard page.
     */
    public function index(): View
    {
        $defaultCity = (string) config('weather.default_city', 'makassar');
        $defaultDays = (int) config('weather.default_days', 7);
        $cacheTtlSeconds = (int) config('weather.cache_ttl_seconds', 300);
        $locale = app()->getLocale();

        return view('dashboard.index', [
            'cities' => $this->weatherService->getCitiesWithCacheStatus(),
            'defaultCity' => $defaultCity,
            'defaultDays' => $defaultDays,
            'allowedDays' => config('weather.allowed_days', [3, 5, 7]),
            'cacheTtlSeconds' => $cacheTtlSeconds,
            'cacheDriver' => (string) config('cache.default'),
            'currentLocale' => $locale,
            'jsTranslations' => array_merge(
                ['locale' => $locale],
                (array) trans('dashboard.js')
            ),
            'dashboardConfig' => [
                'locale' => $locale,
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
