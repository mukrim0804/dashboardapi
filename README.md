# Nusantara Weather API

[![CI](https://github.com/mukrim0804/dashboardapi/actions/workflows/ci.yml/badge.svg)](https://github.com/mukrim0804/dashboardapi/actions/workflows/ci.yml)

Production-minded Laravel 13 public weather API gateway and interactive observatory dashboard wrapping the [Open-Meteo Forecast API](https://open-meteo.com/) for 8 Indonesian cities.

- **Live Demo:** [https://weather.mukrim.my.id/?lang=en](https://weather.mukrim.my.id/?lang=en)
- **Interactive API Docs (OpenAPI 3.1 / Scalar):** `/docs/api` ([OpenAPI JSON](/docs/openapi.json))
- **Health Check:** `/api/health`

---

## Core Capabilities

- **Service-Layer API Gateway (`OpenMeteoService` & `WeatherCodeMapper`):** Consumes Open-Meteo with configurable HTTP timeout and retry backoff, normalizes raw payloads into a stable DTO (`city`, `current`, `summary`, `daily`, `hourly_next_24h`, `meta`), and maps WMO weather codes and compass bearings.
- **Redis 7 TTL Caching & Real-Time Telemetry:** Caches fresh responses for 5 minutes (`WEATHER_CACHE_TTL=300`) and maintains a 24-hour stale backup (`WEATHER_STALE_CACHE_TTL=86400`). Every response returns `X-Weather-Cache-Status`, `X-Response-Time-Ms`, and live TTL countdown metadata.
- **API Rate Limiting (`429 Too Many Requests`):** Protects `/api/weather*` endpoints with a named IP-based `weather-api` rate limiter (default `60 req/min`, configurable via `WEATHER_API_RATE_LIMIT`), returning standard `X-RateLimit-*` / `Retry-After` headers and a structured JSON error payload.
- **Graceful Upstream Fallback & Outage Simulation:** Automatically degrades to `STALE FALLBACK` (cached 24h snapshot) or `EMERGENCY FALLBACK` (city climatology baseline) on upstream failures or `?simulate_down=1`, keeping API availability at HTTP 200.
- **Production Readiness:** Includes `/api/health` (PostgreSQL/MySQL/SQLite + Redis latency probes), structured JSON fallback logging (`weather_json` Monolog channel), OpenAPI 3.1 interactive docs, multi-stage non-root Docker setup, and bilingual ID/EN dashboard UI.

---

## Architecture & Trade-offs

```mermaid
flowchart TD
    Client["Client / Dashboard"] --> RL{"Rate Limiter\n60 req/min per IP"}
    RL -- "Exceeded" --> R429["HTTP 429 JSON\nRetry-After + Error Code"]
    RL -- "Allowed" --> Val["WeatherQueryRequest\nValidate city & days"]
    Val -- "Invalid" --> R422["HTTP 422 JSON\nValidation Errors"]
    Val -- "Valid" --> Fresh{"Fresh Cache Hit?\nRedis 7 / File\nTTL 300s"}
    Fresh -- "Hit & !refresh & !simulate_down" --> Hit["HTTP 200\nCACHE HIT (~1-3 ms)"]
    Fresh -- "Miss / Refresh" --> Upstream["Open-Meteo Public API\nTimeout 6s · Retry 2x"]
    Upstream -- "200 OK" --> Store["Normalize DTO\nWrite Fresh (5m) + Stale (24h)"]
    Store --> Live["HTTP 200\nLIVE FETCH"]
    Upstream -- "Timeout / 5xx / simulate_down=1" --> Log["Log JSON Event\nweather_json channel"]
    Log --> Stale{"Stale Backup\nExists? (24h)"}
    Stale -- "Yes" --> StaleResp["HTTP 200\nSTALE FALLBACK"]
    Stale -- "No" --> EmergResp["HTTP 200\nEMERGENCY FALLBACK"]
```

This service acts as a thin, resilient caching gateway in front of Open-Meteo rather than polling weather data on a background cron schedule. Request-driven read-through caching with Redis 7 keeps infrastructure minimal and avoids wasting upstream calls on unviewed cities, at the trade-off of a single cold-start fetch (~200–600 ms) per city every 5 minutes. Always fetching a 7-day upstream window and slicing down to 3, 5, or 7 days in memory reduces cache-key fragmentation and maximizes hit ratio across forecast filter switches.

To preserve uptime during upstream outages, each successful fetch writes both a short-lived fresh entry (5 minutes) and a 24-hour stale backup. When upstream fails, serving stale or deterministic climatology data trades strict real-time accuracy for uninterrupted HTTP 200 responses while emitting structured JSON logs (`weather_json`) with city, cache hit flag, upstream status, and latency for observability. Finally, keeping the application driver-agnostic (PostgreSQL 16 + Redis 7 in Docker and CI, SQLite/MySQL + file cache on shared cPanel hosting) avoids vendor lock-in and keeps deployments portable without sacrificing production container parity.

---

## API Endpoints

| Method | Endpoint | Description |
| :--- | :--- | :--- |
| `GET` | `/api/weather` | Current weather, 24h hourly points, and 3/5/7-day forecast (`?city=makassar&days=7&refresh=0&simulate_down=0`) |
| `GET` | `/api/weather/cities` | Supported Indonesian cities (8 stations) with coordinates and live cache metadata |
| `POST` | `/api/weather/cache/clear` | Evict fresh cache (and optionally stale backup via `{"city": "makassar", "include_stale": false}`) |
| `GET` | `/api/health` | Runtime health check returning database and Redis probe status (`200` healthy / `503` degraded) |
| `GET` | `/docs/api` | Interactive OpenAPI 3.1 documentation UI powered by Scalar |
| `GET` | `/docs/openapi.json` | Machine-readable OpenAPI 3.1 JSON specification |

---

## Quick Start with Docker (1 Command)

Starts PHP 8.3-FPM (non-root UID 1000), Nginx, PostgreSQL 16, and Redis 7 with automatic migrations:

```bash
docker compose up --build
```

Then open:
- Dashboard: `http://localhost:8080`
- Interactive API Docs: `http://localhost:8080/docs/api`
- Health Check: `http://localhost:8080/api/health`

To customize environment variables, copy `.env.docker.example` to `.env.docker` and pass `--env-file .env.docker`. An optional MySQL 8.4 service is also available via `docker compose --profile mysql up --build`.

---

## Local Development (Without Docker)

```bash
composer install
cp .env.example .env
php artisan key:generate
php -r "file_exists('database/database.sqlite') || touch('database/database.sqlite');"
php artisan migrate
php artisan serve --port=8001
```

---

## Testing & Verification

All feature tests mock outbound HTTP calls via `Http::fake()` and run deterministically against SQLite/array locally and live PostgreSQL 16 + Redis 7 in GitHub Actions CI:

```bash
# Run full PHPUnit suite
php artisan test

# Lint PHP and Vanilla JS
node --check public/js/dashboard.js
```

Test coverage includes live fetch vs. cache hit verification, force refresh, cache eviction, stale and emergency fallback paths, `422` query validation, `429` rate limiting, structured JSON fallback logging, `/api/health` (healthy, cPanel skipped-Redis, and `503` degraded states), OpenAPI 3.1 spec + Scalar UI routes, and bilingual ID/EN locale sync.

---

## Tech Stack

- **Backend:** Laravel 13, PHP 8.3, Laravel HTTP Client, RateLimiter, Monolog JSON Logging
- **Data & Cache:** PostgreSQL 16 & Redis 7 (Docker / CI), SQLite / MySQL & File Cache compatible (cPanel)
- **Frontend:** Blade Templates, Vanilla JS (`public/js/dashboard.js`), Chart.js 4, Bilingual ID/EN UI
- **API Docs & CI:** OpenAPI 3.1 + Scalar CDN, Multi-stage Non-Root Docker, GitHub Actions CI
