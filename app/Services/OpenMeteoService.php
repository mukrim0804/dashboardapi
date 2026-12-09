<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class OpenMeteoService
{
    public const STATUS_CACHE_HIT = 'CACHE HIT';

    public const STATUS_LIVE_FETCH = 'LIVE FETCH';

    public const STATUS_STALE_FALLBACK = 'STALE FALLBACK';

    public const STATUS_EMERGENCY_FALLBACK = 'EMERGENCY FALLBACK';

    public function __construct(
        private readonly WeatherCodeMapper $mapper,
    ) {}

    /**
     * Return all configured Indonesian cities along with live cache metadata.
     *
     * @return list<array<string, mixed>>
     */
    public function getCitiesWithCacheStatus(): array
    {
        $cities = config('weather.cities', []);
        $nowUnix = Carbon::now()->getTimestamp();
        $result = [];

        foreach ($cities as $slug => $city) {
            $cached = Cache::get($this->freshCacheKey($slug));
            $hasStale = Cache::has($this->staleCacheKey($slug));
            $ttlRemaining = 0;

            if (is_array($cached) && isset($cached['expires_at_unix'])) {
                $ttlRemaining = max(0, (int) $cached['expires_at_unix'] - $nowUnix);
            }

            $result[] = [
                'slug' => $city['slug'],
                'name' => $city['name'],
                'province' => $city['province'],
                'region' => $city['region'],
                'timezone' => $city['timezone'],
                'tz_abbr' => $city['tz_abbr'],
                'latitude' => $city['latitude'],
                'longitude' => $city['longitude'],
                'cache' => [
                    'is_cached' => is_array($cached) && $ttlRemaining > 0,
                    'has_stale_backup' => $hasStale,
                    'ttl_remaining_seconds' => $ttlRemaining,
                    'fetched_at' => is_array($cached) ? ($cached['fetched_at'] ?? null) : null,
                ],
            ];
        }

        return $result;
    }

    /**
     * Retrieve a single configured city definition by slug.
     *
     * @return array<string, mixed>
     */
    public function findCity(string $slug): array
    {
        $cities = config('weather.cities', []);
        $normalizedSlug = strtolower(trim($slug));

        if (! isset($cities[$normalizedSlug])) {
            throw new InvalidArgumentException("Kota '{$slug}' tidak ditemukan dalam daftar kota Indonesia yang didukung.");
        }

        return $cities[$normalizedSlug];
    }

    /**
     * Get normalized weather data with TTL caching and graceful upstream fallback.
     *
     * @return array{
     *     success: bool,
     *     data: array<string, mixed>,
     *     meta: array<string, mixed>
     * }
     */
    public function getWeather(
        string $citySlug,
        int $days = 7,
        bool $forceRefresh = false,
        bool $simulateDown = false,
    ): array {
        $startedAt = hrtime(true);
        $city = $this->findCity($citySlug);
        $slug = $city['slug'];
        $days = in_array($days, config('weather.allowed_days', [3, 5, 7]), true) ? $days : 7;
        $ttlSeconds = (int) config('weather.cache_ttl_seconds', 300);
        $staleTtlSeconds = (int) config('weather.stale_ttl_seconds', 86400);
        $freshKey = $this->freshCacheKey($slug);
        $staleKey = $this->staleCacheKey($slug);

        // Serve from fresh cache unless refresh or outage simulation is explicitly requested.
        if (! $forceRefresh && ! $simulateDown) {
            $cachedEntry = Cache::get($freshKey);

            if (is_array($cachedEntry) && isset($cachedEntry['payload'])) {
                $nowUnix = Carbon::now()->getTimestamp();
                $ttlRemaining = max(0, (int) ($cachedEntry['expires_at_unix'] ?? $nowUnix) - $nowUnix);

                return $this->formatEnvelope(
                    normalizedData: $this->sliceForDays($cachedEntry['payload'], $days),
                    status: self::STATUS_CACHE_HIT,
                    isCacheHit: true,
                    isFallback: false,
                    simulatedOutage: false,
                    ttlSeconds: $ttlSeconds,
                    ttlRemainingSeconds: $ttlRemaining,
                    fetchedAtIso: (string) $cachedEntry['fetched_at'],
                    expiresAtIso: (string) $cachedEntry['expires_at'],
                    timezone: $city['timezone'],
                    tzAbbr: $city['tz_abbr'],
                    days: $days,
                    startedAtNs: $startedAt,
                    fallbackReason: null,
                );
            }
        }

        $upstreamStatus = null;

        try {
            if ($simulateDown) {
                throw new RuntimeException('Simulasi gangguan upstream Open-Meteo API diaktifkan untuk demo graceful fallback.');
            }

            $rawPayload = $this->fetchFromUpstream($city, $upstreamStatus);
            $normalized = $this->normalizePayload($rawPayload, $city);

            $now = Carbon::now($city['timezone']);
            $expiresAt = $now->copy()->addSeconds($ttlSeconds);

            $cacheEntry = [
                'payload' => $normalized,
                'fetched_at' => $now->toIso8601String(),
                'fetched_at_unix' => $now->getTimestamp(),
                'expires_at' => $expiresAt->toIso8601String(),
                'expires_at_unix' => $expiresAt->getTimestamp(),
                'ttl_seconds' => $ttlSeconds,
            ];

            Cache::put($freshKey, $cacheEntry, $ttlSeconds);
            Cache::put($staleKey, $cacheEntry, $staleTtlSeconds);

            return $this->formatEnvelope(
                normalizedData: $this->sliceForDays($normalized, $days),
                status: self::STATUS_LIVE_FETCH,
                isCacheHit: false,
                isFallback: false,
                simulatedOutage: false,
                ttlSeconds: $ttlSeconds,
                ttlRemainingSeconds: $ttlSeconds,
                fetchedAtIso: $cacheEntry['fetched_at'],
                expiresAtIso: $cacheEntry['expires_at'],
                timezone: $city['timezone'],
                tzAbbr: $city['tz_abbr'],
                days: $days,
                startedAtNs: $startedAt,
                fallbackReason: null,
            );
        } catch (Throwable $exception) {
            $staleEntry = Cache::get($staleKey);
            $hasStale = is_array($staleEntry) && isset($staleEntry['payload']);
            $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

            $logContext = [
                'event' => 'weather.upstream.fallback',
                'city' => $slug,
                'days' => $days,
                'cache_hit' => $hasStale,
                'fallback_status' => $hasStale ? self::STATUS_STALE_FALLBACK : self::STATUS_EMERGENCY_FALLBACK,
                'simulated_outage' => $simulateDown,
                'upstream_status' => $upstreamStatus,
                'cache_driver' => (string) config('cache.default'),
                'latency_ms' => $latencyMs,
                'error' => $exception->getMessage(),
            ];

            Log::channel('weather_json')->warning('Open-Meteo upstream fetch failed; triggering graceful fallback.', $logContext);

            if ($hasStale) {
                return $this->formatEnvelope(
                    normalizedData: $this->sliceForDays($staleEntry['payload'], $days),
                    status: self::STATUS_STALE_FALLBACK,
                    isCacheHit: true,
                    isFallback: true,
                    simulatedOutage: $simulateDown,
                    ttlSeconds: $ttlSeconds,
                    ttlRemainingSeconds: 0,
                    fetchedAtIso: (string) $staleEntry['fetched_at'],
                    expiresAtIso: (string) $staleEntry['expires_at'],
                    timezone: $city['timezone'],
                    tzAbbr: $city['tz_abbr'],
                    days: $days,
                    startedAtNs: $startedAt,
                    fallbackReason: $exception->getMessage(),
                );
            }

            $emergencyNormalized = $this->buildEmergencyFallbackPayload($city);
            $now = Carbon::now($city['timezone']);

            return $this->formatEnvelope(
                normalizedData: $this->sliceForDays($emergencyNormalized, $days),
                status: self::STATUS_EMERGENCY_FALLBACK,
                isCacheHit: false,
                isFallback: true,
                simulatedOutage: $simulateDown,
                ttlSeconds: $ttlSeconds,
                ttlRemainingSeconds: 0,
                fetchedAtIso: $now->toIso8601String(),
                expiresAtIso: $now->toIso8601String(),
                timezone: $city['timezone'],
                tzAbbr: $city['tz_abbr'],
                days: $days,
                startedAtNs: $startedAt,
                fallbackReason: $exception->getMessage(),
            );
        }
    }

    /**
     * Clear fresh weather cache for one city or all configured cities.
     *
     * @return array{
     *     success: bool,
     *     message: string,
     *     cleared_cities: list<string>,
     *     stale_cleared: bool,
     *     cleared_at: string,
     *     response_time_ms: float
     * }
     */
    public function clearCache(?string $citySlug = null, bool $includeStale = false): array
    {
        $startedAt = hrtime(true);
        $cities = config('weather.cities', []);

        if ($citySlug !== null && trim($citySlug) !== '') {
            $city = $this->findCity($citySlug);
            $targets = [$city['slug']];
        } else {
            $targets = array_keys($cities);
        }

        foreach ($targets as $slug) {
            Cache::forget($this->freshCacheKey($slug));
            if ($includeStale) {
                Cache::forget($this->staleCacheKey($slug));
            }
        }

        $elapsedMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

        return [
            'success' => true,
            'message' => count($targets) === 1
                ? "Cache cuaca untuk kota '{$targets[0]}' berhasil dibersihkan."
                : 'Seluruh cache cuaca kota Indonesia ('.count($targets).' kota) berhasil dibersihkan.',
            'cleared_cities' => array_values($targets),
            'stale_cleared' => $includeStale,
            'cleared_at' => Carbon::now('Asia/Makassar')->toIso8601String(),
            'response_time_ms' => $elapsedMs,
        ];
    }

    /**
     * Call Open-Meteo Forecast API with timeout and retry policy.
     *
     * @param  array<string, mixed>  $city
     * @return array<string, mixed>
     *
     * @throws ConnectionException
     */
    private function fetchFromUpstream(array $city, ?int &$upstreamStatus = null): array
    {
        $response = Http::acceptJson()
            ->timeout((int) config('weather.timeout_seconds', 6))
            ->retry(
                (int) config('weather.retry_times', 2),
                (int) config('weather.retry_sleep_ms', 150),
                throw: false,
            )
            ->get((string) config('weather.base_url'), [
                'latitude' => $city['latitude'],
                'longitude' => $city['longitude'],
                'current' => implode(',', [
                    'temperature_2m',
                    'relative_humidity_2m',
                    'apparent_temperature',
                    'precipitation',
                    'weather_code',
                    'cloud_cover',
                    'wind_speed_10m',
                    'wind_direction_10m',
                    'is_day',
                ]),
                'hourly' => implode(',', [
                    'temperature_2m',
                    'relative_humidity_2m',
                    'precipitation_probability',
                    'precipitation',
                    'wind_speed_10m',
                ]),
                'daily' => implode(',', [
                    'weather_code',
                    'temperature_2m_max',
                    'temperature_2m_min',
                    'apparent_temperature_max',
                    'apparent_temperature_min',
                    'precipitation_sum',
                    'precipitation_probability_max',
                    'wind_speed_10m_max',
                    'uv_index_max',
                    'sunrise',
                    'sunset',
                ]),
                'timezone' => $city['timezone'],
                'forecast_days' => 7,
            ]);

        $upstreamStatus = $response->status();

        if (! $response->successful()) {
            throw new RuntimeException("Open-Meteo API mengembalikan HTTP status {$upstreamStatus}.");
        }

        $json = $response->json();

        if (! is_array($json) || ! isset($json['current'], $json['daily'])) {
            throw new RuntimeException('Format respons JSON dari Open-Meteo API tidak lengkap.');
        }

        return $json;
    }

    /**
     * Normalize raw Open-Meteo response into a clean application DTO array.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $city
     * @return array<string, mixed>
     */
    private function normalizePayload(array $raw, array $city): array
    {
        $currentRaw = $raw['current'] ?? [];
        $dailyRaw = $raw['daily'] ?? [];
        $hourlyRaw = $raw['hourly'] ?? [];

        $currentCode = isset($currentRaw['weather_code']) ? (int) $currentRaw['weather_code'] : null;
        $currentWeather = $this->mapper->describe($currentCode);
        $windDeg = isset($currentRaw['wind_direction_10m']) ? (float) $currentRaw['wind_direction_10m'] : null;

        $dailyDates = $dailyRaw['time'] ?? [];
        $dailyItems = [];

        foreach ($dailyDates as $index => $dateString) {
            $code = isset($dailyRaw['weather_code'][$index]) ? (int) $dailyRaw['weather_code'][$index] : null;
            $desc = $this->mapper->describe($code);

            $dailyItems[] = [
                'date' => (string) $dateString,
                'day_name' => $this->mapper->indonesianDayName((string) $dateString),
                'short_date' => $this->mapper->indonesianShortDate((string) $dateString),
                'temp_max_c' => round((float) ($dailyRaw['temperature_2m_max'][$index] ?? 0), 1),
                'temp_min_c' => round((float) ($dailyRaw['temperature_2m_min'][$index] ?? 0), 1),
                'feels_like_max_c' => round((float) ($dailyRaw['apparent_temperature_max'][$index] ?? 0), 1),
                'feels_like_min_c' => round((float) ($dailyRaw['apparent_temperature_min'][$index] ?? 0), 1),
                'precipitation_mm' => round((float) ($dailyRaw['precipitation_sum'][$index] ?? 0), 1),
                'precipitation_prob_pct' => (int) round((float) ($dailyRaw['precipitation_probability_max'][$index] ?? 0)),
                'wind_speed_max_kmh' => round((float) ($dailyRaw['wind_speed_10m_max'][$index] ?? 0), 1),
                'uv_index_max' => round((float) ($dailyRaw['uv_index_max'][$index] ?? 0), 1),
                'weather_code' => $code,
                'weather_label' => $desc['label'],
                'weather_category' => $desc['category'],
                'weather_icon' => $desc['icon'],
                'weather_tone' => $desc['tone'],
                'sunrise' => isset($dailyRaw['sunrise'][$index]) ? substr((string) $dailyRaw['sunrise'][$index], 11, 5) : null,
                'sunset' => isset($dailyRaw['sunset'][$index]) ? substr((string) $dailyRaw['sunset'][$index], 11, 5) : null,
            ];
        }

        $hourlyItems = $this->extractNext24Hours($hourlyRaw, (string) ($currentRaw['time'] ?? ''));

        return [
            'city' => [
                'slug' => $city['slug'],
                'name' => $city['name'],
                'province' => $city['province'],
                'region' => $city['region'],
                'timezone' => $city['timezone'],
                'tz_abbr' => $city['tz_abbr'],
                'latitude' => (float) ($raw['latitude'] ?? $city['latitude']),
                'longitude' => (float) ($raw['longitude'] ?? $city['longitude']),
                'elevation_m' => isset($raw['elevation']) ? round((float) $raw['elevation'], 1) : null,
            ],
            'current' => [
                'temperature_c' => round((float) ($currentRaw['temperature_2m'] ?? 0), 1),
                'feels_like_c' => round((float) ($currentRaw['apparent_temperature'] ?? 0), 1),
                'humidity_pct' => (int) round((float) ($currentRaw['relative_humidity_2m'] ?? 0)),
                'precipitation_mm' => round((float) ($currentRaw['precipitation'] ?? 0), 1),
                'wind_speed_kmh' => round((float) ($currentRaw['wind_speed_10m'] ?? 0), 1),
                'wind_direction_deg' => $windDeg !== null ? round($windDeg, 0) : null,
                'wind_direction_label' => $this->mapper->windDirectionLabel($windDeg),
                'cloud_cover_pct' => (int) round((float) ($currentRaw['cloud_cover'] ?? 0)),
                'is_day' => (bool) ($currentRaw['is_day'] ?? 1),
                'weather_code' => $currentCode,
                'weather_label' => $currentWeather['label'],
                'weather_category' => $currentWeather['category'],
                'weather_icon' => $currentWeather['icon'],
                'weather_tone' => $currentWeather['tone'],
                'observed_at' => (string) ($currentRaw['time'] ?? Carbon::now($city['timezone'])->format('Y-m-d\TH:i')),
            ],
            'daily' => $dailyItems,
            'hourly_next_24h' => $hourlyItems,
        ];
    }

    /**
     * Extract next 24 hourly forecast points starting near current observation hour.
     *
     * @param  array<string, mixed>  $hourlyRaw
     * @return list<array<string, mixed>>
     */
    private function extractNext24Hours(array $hourlyRaw, string $currentTime): array
    {
        $times = $hourlyRaw['time'] ?? [];
        if (! is_array($times) || $times === []) {
            return [];
        }

        $startIndex = 0;
        $targetPrefix = substr($currentTime, 0, 13);

        if ($targetPrefix !== '') {
            foreach ($times as $idx => $timeValue) {
                if (str_starts_with((string) $timeValue, $targetPrefix)) {
                    $startIndex = (int) $idx;
                    break;
                }
            }
        }

        $slice = array_slice($times, $startIndex, 24, true);
        $items = [];

        foreach ($slice as $idx => $timeString) {
            $items[] = [
                'time' => (string) $timeString,
                'hour_label' => substr((string) $timeString, 11, 5),
                'temperature_c' => round((float) ($hourlyRaw['temperature_2m'][$idx] ?? 0), 1),
                'humidity_pct' => (int) round((float) ($hourlyRaw['relative_humidity_2m'][$idx] ?? 0)),
                'precipitation_prob_pct' => (int) round((float) ($hourlyRaw['precipitation_probability'][$idx] ?? 0)),
                'precipitation_mm' => round((float) ($hourlyRaw['precipitation'][$idx] ?? 0), 1),
                'wind_speed_kmh' => round((float) ($hourlyRaw['wind_speed_10m'][$idx] ?? 0), 1),
            ];
        }

        return $items;
    }

    /**
     * Slice 7-day normalized data to requested day range (3, 5, or 7) and compute summary KPIs.
     *
     * @param  array<string, mixed>  $normalized
     * @return array<string, mixed>
     */
    private function sliceForDays(array $normalized, int $days): array
    {
        $daily = array_slice($normalized['daily'] ?? [], 0, $days);
        $count = max(1, count($daily));

        $avgTempMax = round(array_sum(array_column($daily, 'temp_max_c')) / $count, 1);
        $avgTempMin = round(array_sum(array_column($daily, 'temp_min_c')) / $count, 1);
        $totalPrecip = round(array_sum(array_column($daily, 'precipitation_mm')), 1);
        $maxPrecipProb = $daily !== [] ? max(array_column($daily, 'precipitation_prob_pct')) : 0;
        $maxWind = $daily !== [] ? max(array_column($daily, 'wind_speed_max_kmh')) : 0.0;
        $maxUv = $daily !== [] ? max(array_column($daily, 'uv_index_max')) : 0.0;

        $normalized['daily'] = $daily;
        $normalized['summary'] = [
            'days_requested' => $days,
            'avg_temp_max_c' => $avgTempMax,
            'avg_temp_min_c' => $avgTempMin,
            'total_precipitation_mm' => $totalPrecip,
            'max_precipitation_prob_pct' => (int) $maxPrecipProb,
            'max_wind_speed_kmh' => round((float) $maxWind, 1),
            'max_uv_index' => round((float) $maxUv, 1),
        ];

        return $normalized;
    }

    /**
     * Build deterministic climatology fallback when upstream is unreachable and no cache exists yet.
     *
     * @param  array<string, mixed>  $city
     * @return array<string, mixed>
     */
    private function buildEmergencyFallbackPayload(array $city): array
    {
        $now = Carbon::now($city['timezone']);
        $baseTemp = (float) ($city['baseline_temp'] ?? 29.5);
        $baseHumidity = (int) ($city['baseline_humidity'] ?? 75);
        $daily = [];
        $hourly = [];

        $tempOffsets = [0.2, 0.6, -0.4, 0.1, -0.8, 0.4, 0.0];
        $rainPattern = [1.2, 0.0, 5.4, 2.8, 8.6, 0.4, 3.1];
        $probPattern = [30, 15, 65, 45, 75, 20, 50];
        $codes = [2, 1, 61, 80, 63, 2, 61];

        for ($i = 0; $i < 7; $i++) {
            $date = $now->copy()->addDays($i)->format('Y-m-d');
            $code = $codes[$i];
            $desc = $this->mapper->describe($code);
            $maxT = round($baseTemp + 2.2 + $tempOffsets[$i], 1);
            $minT = round($baseTemp - 4.3 + ($tempOffsets[$i] * 0.5), 1);

            $daily[] = [
                'date' => $date,
                'day_name' => $this->mapper->indonesianDayName($date),
                'short_date' => $this->mapper->indonesianShortDate($date),
                'temp_max_c' => $maxT,
                'temp_min_c' => $minT,
                'feels_like_max_c' => round($maxT + 1.8, 1),
                'feels_like_min_c' => round($minT + 0.6, 1),
                'precipitation_mm' => $rainPattern[$i],
                'precipitation_prob_pct' => $probPattern[$i],
                'wind_speed_max_kmh' => round(11.5 + ($i * 0.9), 1),
                'uv_index_max' => round(7.4 - ($i % 3) * 0.8, 1),
                'weather_code' => $code,
                'weather_label' => $desc['label'],
                'weather_category' => $desc['category'],
                'weather_icon' => $desc['icon'],
                'weather_tone' => $desc['tone'],
                'sunrise' => '05:52',
                'sunset' => '18:04',
            ];
        }

        for ($h = 0; $h < 24; $h++) {
            $point = $now->copy()->startOfHour()->addHours($h);
            $wave = sin(($h - 6) * M_PI / 12);
            $hourly[] = [
                'time' => $point->format('Y-m-d\TH:i'),
                'hour_label' => $point->format('H:i'),
                'temperature_c' => round($baseTemp + ($wave * 2.6), 1),
                'humidity_pct' => max(55, min(95, (int) round($baseHumidity - ($wave * 9)))),
                'precipitation_prob_pct' => $h >= 13 && $h <= 19 ? 45 : 20,
                'precipitation_mm' => $h === 15 || $h === 16 ? 1.4 : 0.0,
                'wind_speed_kmh' => round(9.2 + abs($wave) * 3.5, 1),
            ];
        }

        $currentDesc = $this->mapper->describe(2);

        return [
            'city' => [
                'slug' => $city['slug'],
                'name' => $city['name'],
                'province' => $city['province'],
                'region' => $city['region'],
                'timezone' => $city['timezone'],
                'tz_abbr' => $city['tz_abbr'],
                'latitude' => (float) $city['latitude'],
                'longitude' => (float) $city['longitude'],
                'elevation_m' => null,
            ],
            'current' => [
                'temperature_c' => $baseTemp,
                'feels_like_c' => round($baseTemp + 1.5, 1),
                'humidity_pct' => $baseHumidity,
                'precipitation_mm' => 0.0,
                'wind_speed_kmh' => 10.4,
                'wind_direction_deg' => 135.0,
                'wind_direction_label' => 'TG',
                'cloud_cover_pct' => 52,
                'is_day' => $now->hour >= 6 && $now->hour < 18,
                'weather_code' => 2,
                'weather_label' => $currentDesc['label'],
                'weather_category' => $currentDesc['category'],
                'weather_icon' => $currentDesc['icon'],
                'weather_tone' => $currentDesc['tone'],
                'observed_at' => $now->format('Y-m-d\TH:i'),
            ],
            'daily' => $daily,
            'hourly_next_24h' => $hourly,
        ];
    }

    /**
     * Build uniform API response envelope with telemetry metadata.
     *
     * @param  array<string, mixed>  $normalizedData
     * @return array{
     *     success: bool,
     *     data: array<string, mixed>,
     *     meta: array<string, mixed>
     * }
     */
    private function formatEnvelope(
        array $normalizedData,
        string $status,
        bool $isCacheHit,
        bool $isFallback,
        bool $simulatedOutage,
        int $ttlSeconds,
        int $ttlRemainingSeconds,
        string $fetchedAtIso,
        string $expiresAtIso,
        string $timezone,
        string $tzAbbr,
        int $days,
        int $startedAtNs,
        ?string $fallbackReason,
    ): array {
        $elapsedMs = round((hrtime(true) - $startedAtNs) / 1_000_000, 2);
        $fetchedDisplay = Carbon::parse($fetchedAtIso)->setTimezone($timezone)->format('d M Y, H:i:s')." {$tzAbbr}";

        return [
            'success' => true,
            'data' => $normalizedData,
            'meta' => [
                'cache_status' => $status,
                'is_cache_hit' => $isCacheHit,
                'is_fallback' => $isFallback,
                'simulated_outage' => $simulatedOutage,
                'fallback_reason' => $fallbackReason,
                'source' => 'Open-Meteo Public API (v1/forecast)',
                'cache_driver' => (string) config('cache.default'),
                'days' => $days,
                'ttl_seconds' => $ttlSeconds,
                'ttl_remaining_seconds' => $ttlRemainingSeconds,
                'fetched_at' => $fetchedAtIso,
                'fetched_at_display' => $fetchedDisplay,
                'expires_at' => $expiresAtIso,
                'response_time_ms' => $elapsedMs,
            ],
        ];
    }

    private function freshCacheKey(string $slug): string
    {
        return "weather:open_meteo:fresh:{$slug}";
    }

    private function staleCacheKey(string $slug): string
    {
        return "weather:open_meteo:stale:{$slug}";
    }
}
