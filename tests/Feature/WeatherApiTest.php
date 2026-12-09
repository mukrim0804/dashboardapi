<?php

namespace Tests\Feature;

use App\Services\OpenMeteoService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class WeatherApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        parent::tearDown();
    }

    /**
     * Build realistic Open-Meteo JSON fixture for deterministic HTTP faking.
     *
     * @return array<string, mixed>
     */
    private function fakeOpenMeteoResponse(float $temperature = 31.4, float $lat = -5.1477, float $lon = 119.4327): array
    {
        $dailyDates = [];
        $hourlyTimes = [];
        $hourlyTemps = [];
        $hourlyHumidity = [];
        $hourlyProb = [];
        $hourlyPrecip = [];
        $hourlyWind = [];

        $baseDate = '2026-11-20';
        for ($d = 0; $d < 7; $d++) {
            $date = date('Y-m-d', strtotime("{$baseDate} +{$d} days"));
            $dailyDates[] = $date;

            for ($h = 0; $h < 24; $h++) {
                $hourlyTimes[] = sprintf('%sT%02d:00', $date, $h);
                $hourlyTemps[] = round($temperature - 2.0 + ($h % 6) * 0.5, 1);
                $hourlyHumidity[] = 70 + ($h % 15);
                $hourlyProb[] = 20 + ($h % 5) * 10;
                $hourlyPrecip[] = $h === 15 ? 2.4 : 0.0;
                $hourlyWind[] = 10.5 + ($h % 4);
            }
        }

        return [
            'latitude' => $lat,
            'longitude' => $lon,
            'elevation' => 14.0,
            'timezone' => 'Asia/Makassar',
            'current' => [
                'time' => '2026-11-20T14:00',
                'temperature_2m' => $temperature,
                'relative_humidity_2m' => 76,
                'apparent_temperature' => $temperature + 2.1,
                'precipitation' => 0.2,
                'weather_code' => 2,
                'cloud_cover' => 48,
                'wind_speed_10m' => 12.6,
                'wind_direction_10m' => 135,
                'is_day' => 1,
            ],
            'hourly' => [
                'time' => $hourlyTimes,
                'temperature_2m' => $hourlyTemps,
                'relative_humidity_2m' => $hourlyHumidity,
                'precipitation_probability' => $hourlyProb,
                'precipitation' => $hourlyPrecip,
                'wind_speed_10m' => $hourlyWind,
            ],
            'daily' => [
                'time' => $dailyDates,
                'weather_code' => [2, 61, 1, 80, 3, 63, 0],
                'temperature_2m_max' => [33.2, 31.8, 34.0, 32.1, 31.5, 30.9, 33.5],
                'temperature_2m_min' => [25.4, 24.9, 25.8, 25.1, 24.8, 24.5, 25.6],
                'apparent_temperature_max' => [36.1, 34.8, 37.0, 35.0, 34.4, 33.7, 36.2],
                'apparent_temperature_min' => [27.0, 26.5, 27.4, 26.8, 26.4, 26.1, 27.1],
                'precipitation_sum' => [0.6, 8.4, 0.0, 4.2, 1.1, 12.6, 0.0],
                'precipitation_probability_max' => [25, 75, 10, 60, 35, 85, 15],
                'wind_speed_10m_max' => [16.2, 19.4, 14.0, 17.8, 15.1, 21.0, 13.5],
                'uv_index_max' => [8.2, 6.4, 9.1, 7.3, 6.9, 5.5, 8.8],
                'sunrise' => array_map(fn (string $d): string => "{$d}T05:45", $dailyDates),
                'sunset' => array_map(fn (string $d): string => "{$d}T18:02", $dailyDates),
            ],
        ];
    }

    public function test_cities_endpoint_returns_supported_indonesian_cities_with_cache_metadata(): void
    {
        $response = $this->getJson('/api/weather/cities');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('meta.total_cities', 8)
            ->assertJsonPath('meta.default_city', 'makassar')
            ->assertJsonFragment(['slug' => 'makassar', 'name' => 'Makassar'])
            ->assertJsonFragment(['slug' => 'gowa', 'name' => 'Gowa'])
            ->assertJsonFragment(['slug' => 'jakarta', 'name' => 'Jakarta'])
            ->assertJsonStructure([
                'success',
                'data' => [
                    '*' => [
                        'slug',
                        'name',
                        'province',
                        'region',
                        'timezone',
                        'latitude',
                        'longitude',
                        'cache' => ['is_cached', 'has_stale_backup', 'ttl_remaining_seconds', 'fetched_at'],
                    ],
                ],
                'meta' => ['total_cities', 'default_city', 'allowed_days', 'cache_ttl_seconds', 'response_time_ms'],
            ]);
    }

    public function test_weather_endpoint_fetches_live_then_serves_cache_hit_without_second_upstream_call(): void
    {
        Http::fake([
            'api.open-meteo.com/*' => Http::response($this->fakeOpenMeteoResponse(31.4), 200),
        ]);

        // First call: cold cache => LIVE FETCH
        $first = $this->getJson('/api/weather?city=makassar&days=5');

        $first->assertOk()
            ->assertHeader('X-Weather-Cache-Status', OpenMeteoService::STATUS_LIVE_FETCH)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.city.slug', 'makassar')
            ->assertJsonPath('data.current.temperature_c', 31.4)
            ->assertJsonPath('data.current.weather_label', 'Berawan Sebagian')
            ->assertJsonCount(5, 'data.daily')
            ->assertJsonCount(24, 'data.hourly_next_24h')
            ->assertJsonPath('meta.cache_status', OpenMeteoService::STATUS_LIVE_FETCH)
            ->assertJsonPath('meta.is_cache_hit', false)
            ->assertJsonPath('meta.is_fallback', false)
            ->assertJsonPath('meta.days', 5);

        // Second call: warm cache => CACHE HIT
        $second = $this->getJson('/api/weather?city=makassar&days=3');

        $second->assertOk()
            ->assertHeader('X-Weather-Cache-Status', OpenMeteoService::STATUS_CACHE_HIT)
            ->assertJsonPath('meta.cache_status', OpenMeteoService::STATUS_CACHE_HIT)
            ->assertJsonPath('meta.is_cache_hit', true)
            ->assertJsonPath('meta.is_fallback', false)
            ->assertJsonCount(3, 'data.daily');

        $this->assertGreaterThan(0, $second->json('meta.ttl_remaining_seconds'));
        Http::assertSentCount(1);
    }

    public function test_force_refresh_bypasses_cache_and_updates_payload(): void
    {
        Http::fake([
            'api.open-meteo.com/*' => Http::sequence()
                ->push($this->fakeOpenMeteoResponse(30.1), 200)
                ->push($this->fakeOpenMeteoResponse(32.8), 200),
        ]);

        $this->getJson('/api/weather?city=gowa&days=7')
            ->assertOk()
            ->assertJsonPath('data.current.temperature_c', 30.1)
            ->assertJsonPath('meta.cache_status', OpenMeteoService::STATUS_LIVE_FETCH);

        $refreshed = $this->getJson('/api/weather?city=gowa&days=7&refresh=1');

        $refreshed->assertOk()
            ->assertJsonPath('data.current.temperature_c', 32.8)
            ->assertJsonPath('meta.cache_status', OpenMeteoService::STATUS_LIVE_FETCH)
            ->assertJsonPath('meta.is_cache_hit', false);

        Http::assertSentCount(2);
    }

    public function test_clear_cache_endpoint_evicts_cached_weather_and_forces_next_live_fetch(): void
    {
        Http::fake([
            'api.open-meteo.com/*' => Http::sequence()
                ->push($this->fakeOpenMeteoResponse(29.0), 200)
                ->push($this->fakeOpenMeteoResponse(28.5), 200),
        ]);

        $this->getJson('/api/weather?city=bandung')->assertOk();

        $clearResponse = $this->postJson('/api/weather/cache/clear', ['city' => 'bandung']);

        $clearResponse->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('cleared_cities', ['bandung']);

        $afterClear = $this->getJson('/api/weather?city=bandung');

        $afterClear->assertOk()
            ->assertJsonPath('meta.cache_status', OpenMeteoService::STATUS_LIVE_FETCH)
            ->assertJsonPath('data.current.temperature_c', 28.5);

        Http::assertSentCount(2);
    }

    public function test_graceful_fallback_returns_stale_cache_when_upstream_fails(): void
    {
        Http::fake([
            'api.open-meteo.com/*' => Http::sequence()
                ->push($this->fakeOpenMeteoResponse(31.2), 200)
                ->push(['error' => 'Upstream down'], 503)
                ->push(['error' => 'Upstream down'], 503),
        ]);

        // Prime cache and stale backup
        $this->getJson('/api/weather?city=surabaya')->assertOk();

        // Clear only fresh cache while preserving stale backup
        $this->postJson('/api/weather/cache/clear', ['city' => 'surabaya'])->assertOk();

        // Next call hits failing upstream => STALE FALLBACK (still HTTP 200!)
        $fallback = $this->getJson('/api/weather?city=surabaya&days=7');

        $fallback->assertOk()
            ->assertHeader('X-Weather-Cache-Status', OpenMeteoService::STATUS_STALE_FALLBACK)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.current.temperature_c', 31.2)
            ->assertJsonPath('meta.cache_status', OpenMeteoService::STATUS_STALE_FALLBACK)
            ->assertJsonPath('meta.is_fallback', true)
            ->assertJsonPath('meta.ttl_remaining_seconds', 0);
    }

    public function test_simulate_down_mode_triggers_graceful_fallback_without_calling_external_api(): void
    {
        // Cold cache + simulate_down => EMERGENCY FALLBACK without any HTTP call
        $emergency = $this->getJson('/api/weather?city=denpasar&days=5&simulate_down=1');

        $emergency->assertOk()
            ->assertHeader('X-Weather-Cache-Status', OpenMeteoService::STATUS_EMERGENCY_FALLBACK)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.city.slug', 'denpasar')
            ->assertJsonCount(5, 'data.daily')
            ->assertJsonPath('meta.cache_status', OpenMeteoService::STATUS_EMERGENCY_FALLBACK)
            ->assertJsonPath('meta.is_fallback', true)
            ->assertJsonPath('meta.simulated_outage', true);

        Http::assertNothingSent();
    }

    public function test_weather_endpoint_validates_city_and_days_parameters(): void
    {
        $invalidCity = $this->getJson('/api/weather?city=atlantis');
        $invalidCity->assertUnprocessable()
            ->assertJsonValidationErrors(['city']);

        $invalidDays = $this->getJson('/api/weather?city=jakarta&days=14');
        $invalidDays->assertUnprocessable()
            ->assertJsonValidationErrors(['days']);
    }

    public function test_weather_endpoint_enforces_rate_limit_and_returns_429_json(): void
    {
        config(['weather.rate_limit_per_minute' => 3]);

        Http::fake([
            'api.open-meteo.com/*' => Http::response($this->fakeOpenMeteoResponse(30.8), 200),
        ]);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $this->getJson('/api/weather?city=makassar&days=3')
                ->assertOk()
                ->assertHeader('X-RateLimit-Limit', '3');
        }

        $throttled = $this->getJson('/api/weather?city=makassar&days=3');

        $throttled->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('success', false)
            ->assertJsonPath('error.code', 'RATE_LIMIT_EXCEEDED');

        $this->assertGreaterThan(0, (int) $throttled->json('error.retry_after_seconds'));
    }

    public function test_upstream_fallback_writes_structured_json_log_context(): void
    {
        $tempLogPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'weather_json_test_'.uniqid('', true).'.log';
        config(['logging.channels.weather_json.handler_with.stream' => $tempLogPath]);
        Log::forgetChannel('weather_json');

        Http::fake([
            'api.open-meteo.com/*' => Http::response(['error' => 'Service Unavailable'], 503),
        ]);

        try {
            $this->getJson('/api/weather?city=jakarta&days=3')
                ->assertOk()
                ->assertJsonPath('meta.cache_status', OpenMeteoService::STATUS_EMERGENCY_FALLBACK);

            $this->assertFileExists($tempLogPath);
            $lines = array_values(array_filter(explode("\n", trim((string) file_get_contents($tempLogPath)))));
            $this->assertNotEmpty($lines);

            $record = json_decode($lines[count($lines) - 1], true);
            $this->assertIsArray($record);
            $this->assertSame('weather.upstream.fallback', $record['context']['event'] ?? null);
            $this->assertSame('jakarta', $record['context']['city'] ?? null);
            $this->assertFalse($record['context']['cache_hit'] ?? null);
            $this->assertSame(503, $record['context']['upstream_status'] ?? null);
            $this->assertIsNumeric($record['context']['latency_ms'] ?? null);
        } finally {
            Log::forgetChannel('weather_json');
            if (is_file($tempLogPath)) {
                @unlink($tempLogPath);
            }
        }
    }
}
