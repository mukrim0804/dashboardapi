<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

class HealthAndDocsTest extends TestCase
{
    public function test_health_endpoint_reports_healthy_database_and_redis_status(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database.ok', true)
            ->assertJsonPath('checks.redis.ok', true)
            ->assertJsonStructure([
                'status',
                'timestamp',
                'checks' => [
                    'database' => ['ok', 'driver', 'latency_ms'],
                    'redis' => ['ok', 'status', 'latency_ms'],
                ],
            ]);

        $this->assertIsNumeric($response->json('checks.database.latency_ms'));

        if (config('cache.default') === 'redis') {
            $response->assertJsonPath('checks.redis.status', 'ok');
            $this->assertIsNumeric($response->json('checks.redis.latency_ms'));
        } else {
            $response->assertJsonPath('checks.redis.status', 'skipped');
            $this->assertNull($response->json('checks.redis.latency_ms'));
        }
    }

    public function test_health_endpoint_skips_redis_probe_when_using_cpanel_file_cache(): void
    {
        config(['cache.default' => 'file']);

        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database.ok', true)
            ->assertJsonPath('checks.redis.ok', true)
            ->assertJsonPath('checks.redis.status', 'skipped')
            ->assertJsonPath('checks.redis.latency_ms', null);
    }

    public function test_health_endpoint_returns_503_when_database_probe_fails(): void
    {
        DB::partialMock()
            ->shouldReceive('connection')
            ->once()
            ->andThrow(new RuntimeException('Simulated database connection failure'));

        $response = $this->getJson('/api/health');

        $response->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.database.ok', false);
    }

    public function test_openapi_spec_endpoint_returns_valid_openapi_3_1_document(): void
    {
        $response = $this->getJson('/docs/openapi.json');

        $response->assertOk()
            ->assertJsonPath('openapi', '3.1.0')
            ->assertJsonPath('info.title', 'Nusantara Weather API')
            ->assertJsonStructure([
                'openapi',
                'info' => ['title', 'version', 'description'],
                'servers',
                'paths' => [
                    '/api/weather' => ['get' => ['parameters', 'responses' => ['200', '422', '429']]],
                    '/api/weather/cities' => ['get' => ['responses' => ['200', '429']]],
                    '/api/weather/cache/clear' => ['post' => ['responses' => ['200', '422', '429']]],
                    '/api/health' => ['get' => ['responses' => ['200', '503']]],
                ],
                'components' => [
                    'schemas' => [
                        'WeatherMeta',
                        'WeatherResponse',
                        'CitiesResponse',
                        'ClearCacheResponse',
                        'HealthResponse',
                        'ValidationError',
                        'RateLimitError',
                    ],
                ],
            ]);
    }

    public function test_interactive_api_docs_page_renders_scalar_reference(): void
    {
        $response = $this->get('/docs/api');

        $response->assertOk()
            ->assertSee('Nusantara Weather API', false)
            ->assertSee('/docs/openapi.json', false)
            ->assertSee('@scalar/api-reference', false);
    }
}
