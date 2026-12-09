<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if ($this->app->isProduction() && str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        RateLimiter::for('weather-api', function (Request $request): Limit {
            $maxAttempts = max(1, (int) config('weather.rate_limit_per_minute', 60));

            return Limit::perMinute($maxAttempts)
                ->by($request->ip() ?: 'global')
                ->response(function (Request $request, array $headers): JsonResponse {
                    $retryAfter = isset($headers['Retry-After']) ? (int) $headers['Retry-After'] : 60;

                    return response()->json([
                        'success' => false,
                        'message' => 'Too many weather API requests. Please wait before retrying.',
                        'error' => [
                            'code' => 'RATE_LIMIT_EXCEEDED',
                            'retry_after_seconds' => $retryAfter,
                        ],
                    ], 429, $headers);
                });
        });
    }
}
