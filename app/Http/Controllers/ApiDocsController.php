<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApiDocsController extends Controller
{
    /**
     * Render interactive Scalar OpenAPI 3.1 documentation UI.
     */
    public function ui(): View
    {
        return view('docs.api', [
            'specUrl' => route('docs.openapi', [], false),
        ]);
    }

    /**
     * Return zero-dependency OpenAPI 3.1 specification JSON.
     */
    public function spec(Request $request): JsonResponse
    {
        $citySlugs = array_values(array_keys(config('weather.cities', [])));
        $allowedDays = array_values(array_map('intval', (array) config('weather.allowed_days', [3, 5, 7])));
        $rateLimit = (int) config('weather.rate_limit_per_minute', 60);
        $cacheTtl = (int) config('weather.cache_ttl_seconds', 300);

        $currentOrigin = rtrim($request->getSchemeAndHttpHost(), '/');
        $servers = [
            [
                'url' => $currentOrigin !== '' ? $currentOrigin : 'http://localhost:8080',
                'description' => 'Current server',
            ],
        ];

        if ($currentOrigin !== 'https://weather.mukrim.my.id') {
            $servers[] = [
                'url' => 'https://weather.mukrim.my.id',
                'description' => 'Production demo server',
            ];
        }

        $spec = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Nusantara Weather API',
                'version' => '1.1.0',
                'summary' => 'Production-minded Public Weather API gateway with TTL caching, rate limiting, and graceful upstream fallback.',
                'description' => "Normalized REST API wrapping the Open-Meteo Public Forecast API for 8 Indonesian cities. Features configurable TTL caching (default {$cacheTtl}s on Redis 7 or file/database stores), stale & emergency fallback on upstream outages, IP-based rate limiting ({$rateLimit} requests/minute), structured JSON fallback logs, and a database/Redis health endpoint.",
            ],
            'servers' => $servers,
            'tags' => [
                ['name' => 'Weather', 'description' => 'Normalized weather forecasts, city catalog, and cache management'],
                ['name' => 'Operations', 'description' => 'Service health and infrastructure readiness probes'],
            ],
            'paths' => [
                '/api/weather' => [
                    'get' => [
                        'tags' => ['Weather'],
                        'operationId' => 'getWeather',
                        'summary' => 'Fetch normalized current weather, 24h hourly points, and 3/5/7-day forecast',
                        'description' => 'Serves warm data from cache (`CACHE HIT`) when available, fetches upstream from Open-Meteo (`LIVE FETCH`) on miss or `refresh=1`, and gracefully degrades to `STALE FALLBACK` or `EMERGENCY FALLBACK` when the upstream API fails or `simulate_down=1` is passed.',
                        'parameters' => [
                            [
                                'name' => 'city',
                                'in' => 'query',
                                'required' => false,
                                'description' => 'Supported Indonesian city slug.',
                                'schema' => [
                                    'type' => 'string',
                                    'enum' => $citySlugs,
                                    'default' => (string) config('weather.default_city', 'makassar'),
                                ],
                            ],
                            [
                                'name' => 'days',
                                'in' => 'query',
                                'required' => false,
                                'description' => 'Number of daily forecast days to return.',
                                'schema' => [
                                    'type' => 'integer',
                                    'enum' => $allowedDays,
                                    'default' => (int) config('weather.default_days', 7),
                                ],
                            ],
                            [
                                'name' => 'refresh',
                                'in' => 'query',
                                'required' => false,
                                'description' => 'Bypass fresh cache and force a live upstream fetch (`0` or `1`).',
                                'schema' => [
                                    'type' => 'boolean',
                                    'default' => false,
                                ],
                            ],
                            [
                                'name' => 'simulate_down',
                                'in' => 'query',
                                'required' => false,
                                'description' => 'Simulate an Open-Meteo outage to test `STALE FALLBACK` / `EMERGENCY FALLBACK` without making an outbound call.',
                                'schema' => [
                                    'type' => 'boolean',
                                    'default' => false,
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'Normalized weather payload with cache and timing telemetry.',
                                'headers' => [
                                    'X-Weather-Cache-Status' => [
                                        'description' => 'Source status (`CACHE HIT`, `LIVE FETCH`, `STALE FALLBACK`, or `EMERGENCY FALLBACK`).',
                                        'schema' => ['type' => 'string'],
                                    ],
                                    'X-Response-Time-Ms' => [
                                        'description' => 'Server processing duration in milliseconds.',
                                        'schema' => ['type' => 'string'],
                                    ],
                                    'X-RateLimit-Limit' => [
                                        'description' => 'Maximum requests allowed per minute for this client IP.',
                                        'schema' => ['type' => 'integer'],
                                    ],
                                    'X-RateLimit-Remaining' => [
                                        'description' => 'Remaining requests in the current 1-minute window.',
                                        'schema' => ['type' => 'integer'],
                                    ],
                                ],
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/WeatherResponse'],
                                    ],
                                ],
                            ],
                            '422' => [
                                'description' => 'Validation error for unsupported `city`, `days`, or boolean query parameters.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/ValidationError'],
                                    ],
                                ],
                            ],
                            '429' => [
                                'description' => 'Client exceeded the per-minute API rate limit.',
                                'headers' => [
                                    'Retry-After' => [
                                        'description' => 'Seconds until the rate-limit window resets.',
                                        'schema' => ['type' => 'integer'],
                                    ],
                                ],
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/RateLimitError'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/api/weather/cities' => [
                    'get' => [
                        'tags' => ['Weather'],
                        'operationId' => 'listWeatherCities',
                        'summary' => 'List supported Indonesian cities and their live cache states',
                        'responses' => [
                            '200' => [
                                'description' => 'List of configured cities with coordinates and fresh/stale cache telemetry.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/CitiesResponse'],
                                    ],
                                ],
                            ],
                            '429' => [
                                'description' => 'Client exceeded the per-minute API rate limit.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/RateLimitError'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/api/weather/cache/clear' => [
                    'post' => [
                        'tags' => ['Weather'],
                        'operationId' => 'clearWeatherCache',
                        'summary' => 'Evict fresh cache (and optionally stale fallback cache) for one city or all cities',
                        'requestBody' => [
                            'required' => false,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'city' => [
                                                'type' => ['string', 'null'],
                                                'enum' => [...$citySlugs, null],
                                                'description' => 'Specific city slug to evict, or omit/null to evict all cities.',
                                            ],
                                            'include_stale' => [
                                                'type' => 'boolean',
                                                'default' => false,
                                                'description' => 'Also remove the 24-hour stale fallback entry.',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => [
                                'description' => 'Cache entries cleared.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/ClearCacheResponse'],
                                    ],
                                ],
                            ],
                            '422' => [
                                'description' => 'Invalid city slug or request body.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/ValidationError'],
                                    ],
                                ],
                            ],
                            '429' => [
                                'description' => 'Client exceeded the per-minute API rate limit.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/RateLimitError'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                '/api/health' => [
                    'get' => [
                        'tags' => ['Operations'],
                        'operationId' => 'getHealth',
                        'summary' => 'Check database connectivity and Redis cache availability',
                        'description' => 'Returns HTTP `200` when the database probe succeeds and Redis is healthy (or `skipped` when `CACHE_STORE` is not `redis`). Returns HTTP `503` if a required dependency fails.',
                        'responses' => [
                            '200' => [
                                'description' => 'All active dependencies are healthy.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/HealthResponse'],
                                    ],
                                ],
                            ],
                            '503' => [
                                'description' => 'Database or active Redis dependency failed health check.',
                                'content' => [
                                    'application/json' => [
                                        'schema' => ['$ref' => '#/components/schemas/HealthResponse'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'components' => [
                'schemas' => [
                    'WeatherMeta' => [
                        'type' => 'object',
                        'required' => [
                            'cache_status',
                            'is_cache_hit',
                            'is_fallback',
                            'simulated_outage',
                            'source',
                            'cache_driver',
                            'days',
                            'ttl_seconds',
                            'ttl_remaining_seconds',
                            'fetched_at',
                            'expires_at',
                            'response_time_ms',
                        ],
                        'properties' => [
                            'cache_status' => [
                                'type' => 'string',
                                'enum' => ['CACHE HIT', 'LIVE FETCH', 'STALE FALLBACK', 'EMERGENCY FALLBACK'],
                            ],
                            'is_cache_hit' => ['type' => 'boolean'],
                            'is_fallback' => ['type' => 'boolean'],
                            'simulated_outage' => ['type' => 'boolean'],
                            'fallback_reason' => ['type' => ['string', 'null']],
                            'source' => ['type' => 'string', 'example' => 'Open-Meteo Public API (v1/forecast)'],
                            'cache_driver' => ['type' => 'string', 'example' => 'redis'],
                            'days' => ['type' => 'integer', 'example' => 7],
                            'ttl_seconds' => ['type' => 'integer', 'example' => $cacheTtl],
                            'ttl_remaining_seconds' => ['type' => 'integer', 'example' => 284],
                            'fetched_at' => ['type' => 'string', 'format' => 'date-time'],
                            'fetched_at_display' => ['type' => 'string'],
                            'expires_at' => ['type' => 'string', 'format' => 'date-time'],
                            'response_time_ms' => ['type' => 'number', 'format' => 'float', 'example' => 1.84],
                        ],
                    ],
                    'WeatherResponse' => [
                        'type' => 'object',
                        'required' => ['success', 'data', 'meta'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'example' => true],
                            'data' => [
                                'type' => 'object',
                                'required' => ['city', 'current', 'summary', 'daily', 'hourly_next_24h'],
                                'properties' => [
                                    'city' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'slug' => ['type' => 'string', 'example' => 'makassar'],
                                            'name' => ['type' => 'string', 'example' => 'Makassar'],
                                            'province' => ['type' => 'string', 'example' => 'Sulawesi Selatan'],
                                            'region' => ['type' => 'string', 'example' => 'Sulawesi'],
                                            'timezone' => ['type' => 'string', 'example' => 'Asia/Makassar'],
                                            'tz_abbr' => ['type' => 'string', 'example' => 'WITA'],
                                            'latitude' => ['type' => 'number', 'format' => 'float'],
                                            'longitude' => ['type' => 'number', 'format' => 'float'],
                                            'elevation_m' => ['type' => ['number', 'null'], 'format' => 'float'],
                                        ],
                                    ],
                                    'current' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'temperature_c' => ['type' => 'number', 'format' => 'float'],
                                            'feels_like_c' => ['type' => 'number', 'format' => 'float'],
                                            'humidity_pct' => ['type' => 'integer'],
                                            'precipitation_mm' => ['type' => 'number', 'format' => 'float'],
                                            'wind_speed_kmh' => ['type' => 'number', 'format' => 'float'],
                                            'wind_direction_deg' => ['type' => ['number', 'null']],
                                            'wind_direction_label' => ['type' => 'string'],
                                            'cloud_cover_pct' => ['type' => 'integer'],
                                            'is_day' => ['type' => 'boolean'],
                                            'weather_code' => ['type' => ['integer', 'null']],
                                            'weather_label' => ['type' => 'string'],
                                            'observed_at' => ['type' => 'string'],
                                        ],
                                    ],
                                    'summary' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'days_requested' => ['type' => 'integer'],
                                            'avg_temp_max_c' => ['type' => 'number', 'format' => 'float'],
                                            'avg_temp_min_c' => ['type' => 'number', 'format' => 'float'],
                                            'total_precipitation_mm' => ['type' => 'number', 'format' => 'float'],
                                            'max_precipitation_prob_pct' => ['type' => 'integer'],
                                            'max_wind_speed_kmh' => ['type' => 'number', 'format' => 'float'],
                                            'max_uv_index' => ['type' => 'number', 'format' => 'float'],
                                        ],
                                    ],
                                    'daily' => [
                                        'type' => 'array',
                                        'items' => ['type' => 'object'],
                                    ],
                                    'hourly_next_24h' => [
                                        'type' => 'array',
                                        'items' => ['type' => 'object'],
                                    ],
                                ],
                            ],
                            'meta' => ['$ref' => '#/components/schemas/WeatherMeta'],
                        ],
                    ],
                    'CitiesResponse' => [
                        'type' => 'object',
                        'required' => ['success', 'data', 'meta'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'example' => true],
                            'data' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'slug' => ['type' => 'string'],
                                        'name' => ['type' => 'string'],
                                        'province' => ['type' => 'string'],
                                        'region' => ['type' => 'string'],
                                        'timezone' => ['type' => 'string'],
                                        'tz_abbr' => ['type' => 'string'],
                                        'latitude' => ['type' => 'number'],
                                        'longitude' => ['type' => 'number'],
                                        'cache' => [
                                            'type' => 'object',
                                            'properties' => [
                                                'is_cached' => ['type' => 'boolean'],
                                                'has_stale_backup' => ['type' => 'boolean'],
                                                'ttl_remaining_seconds' => ['type' => 'integer'],
                                                'fetched_at' => ['type' => ['string', 'null']],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            'meta' => [
                                'type' => 'object',
                                'properties' => [
                                    'total_cities' => ['type' => 'integer'],
                                    'default_city' => ['type' => 'string'],
                                    'allowed_days' => ['type' => 'array', 'items' => ['type' => 'integer']],
                                    'cache_ttl_seconds' => ['type' => 'integer'],
                                    'cache_driver' => ['type' => 'string'],
                                    'response_time_ms' => ['type' => 'number'],
                                ],
                            ],
                        ],
                    ],
                    'ClearCacheResponse' => [
                        'type' => 'object',
                        'required' => ['success', 'message', 'cleared_cities', 'stale_cleared', 'cleared_at', 'response_time_ms'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'example' => true],
                            'message' => ['type' => 'string'],
                            'cleared_cities' => ['type' => 'array', 'items' => ['type' => 'string']],
                            'stale_cleared' => ['type' => 'boolean'],
                            'cleared_at' => ['type' => 'string', 'format' => 'date-time'],
                            'response_time_ms' => ['type' => 'number'],
                        ],
                    ],
                    'HealthResponse' => [
                        'type' => 'object',
                        'required' => ['status', 'timestamp', 'checks'],
                        'properties' => [
                            'status' => ['type' => 'string', 'enum' => ['ok', 'degraded']],
                            'timestamp' => ['type' => 'string', 'format' => 'date-time'],
                            'checks' => [
                                'type' => 'object',
                                'required' => ['database', 'redis'],
                                'properties' => [
                                    'database' => [
                                        'type' => 'object',
                                        'required' => ['ok', 'driver', 'latency_ms'],
                                        'properties' => [
                                            'ok' => ['type' => 'boolean'],
                                            'driver' => ['type' => 'string', 'example' => 'pgsql'],
                                            'latency_ms' => ['type' => 'number', 'format' => 'float'],
                                        ],
                                    ],
                                    'redis' => [
                                        'type' => 'object',
                                        'required' => ['ok', 'status', 'latency_ms'],
                                        'properties' => [
                                            'ok' => ['type' => 'boolean'],
                                            'status' => ['type' => 'string', 'enum' => ['ok', 'skipped', 'error']],
                                            'latency_ms' => ['type' => ['number', 'null'], 'format' => 'float'],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'ValidationError' => [
                        'type' => 'object',
                        'required' => ['message', 'errors'],
                        'properties' => [
                            'message' => ['type' => 'string'],
                            'errors' => [
                                'type' => 'object',
                                'additionalProperties' => [
                                    'type' => 'array',
                                    'items' => ['type' => 'string'],
                                ],
                            ],
                        ],
                    ],
                    'RateLimitError' => [
                        'type' => 'object',
                        'required' => ['success', 'message', 'error'],
                        'properties' => [
                            'success' => ['type' => 'boolean', 'example' => false],
                            'message' => ['type' => 'string', 'example' => 'Too many weather API requests. Please wait before retrying.'],
                            'error' => [
                                'type' => 'object',
                                'required' => ['code', 'retry_after_seconds'],
                                'properties' => [
                                    'code' => ['type' => 'string', 'example' => 'RATE_LIMIT_EXCEEDED'],
                                    'retry_after_seconds' => ['type' => 'integer', 'example' => 60],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        return response()->json($spec);
    }
}
