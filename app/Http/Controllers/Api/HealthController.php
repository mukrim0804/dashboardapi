<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HealthController extends Controller
{
    /**
     * Report runtime health for database and Redis cache dependencies.
     */
    public function __invoke(): JsonResponse
    {
        $databaseCheck = $this->checkDatabase();
        $redisCheck = $this->checkRedis();

        $healthy = $databaseCheck['ok'] && $redisCheck['ok'];

        return response()->json([
            'status' => $healthy ? 'ok' : 'degraded',
            'timestamp' => Carbon::now('UTC')->toIso8601String(),
            'checks' => [
                'database' => $databaseCheck,
                'redis' => $redisCheck,
            ],
        ], $healthy ? 200 : 503);
    }

    /**
     * @return array{ok: bool, driver: string, latency_ms: float}
     */
    private function checkDatabase(): array
    {
        $driver = (string) config('database.default');
        $startedAt = hrtime(true);

        try {
            DB::connection()->select('SELECT 1');

            return [
                'ok' => true,
                'driver' => $driver,
                'latency_ms' => round((hrtime(true) - $startedAt) / 1_000_000, 2),
            ];
        } catch (Throwable $exception) {
            $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

            Log::channel('weather_json')->error('Health check database probe failed.', [
                'event' => 'health.database.error',
                'driver' => $driver,
                'latency_ms' => $latencyMs,
                'error' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'driver' => $driver,
                'latency_ms' => $latencyMs,
            ];
        }
    }

    /**
     * @return array{ok: bool, status: string, latency_ms: ?float}
     */
    private function checkRedis(): array
    {
        $cacheStore = (string) config('cache.default');

        if ($cacheStore !== 'redis') {
            return [
                'ok' => true,
                'status' => 'skipped',
                'latency_ms' => null,
            ];
        }

        $connection = (string) config('cache.stores.redis.connection', 'cache');
        $startedAt = hrtime(true);

        try {
            $pong = Redis::connection($connection)->ping();
            $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
            $ok = $pong !== false;

            return [
                'ok' => $ok,
                'status' => $ok ? 'ok' : 'error',
                'latency_ms' => $latencyMs,
            ];
        } catch (Throwable $exception) {
            $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

            Log::channel('weather_json')->error('Health check Redis probe failed.', [
                'event' => 'health.redis.error',
                'connection' => $connection,
                'latency_ms' => $latencyMs,
                'error' => $exception->getMessage(),
            ]);

            return [
                'ok' => false,
                'status' => 'error',
                'latency_ms' => $latencyMs,
            ];
        }
    }
}
