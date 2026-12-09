<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('dashboard.meta.title') }}</title>
    <meta name="description" content="{{ __('dashboard.meta.description') }}">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600;700&family=IBM+Plex+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/dashboard.css') }}?v=2">
</head>
<body>
    <div id="loadingBar" class="loading-bar" aria-hidden="true"></div>

    <header class="masthead">
        <div class="masthead-inner">
            <a href="{{ route('dashboard.index') }}" class="masthead-brand">
                <span class="station-code">ID-METEO</span>
                <h1 class="masthead-title">Nusantara Weather API</h1>
                <span class="masthead-sep" aria-hidden="true">/</span>
                <span class="masthead-sub">{{ __('dashboard.header.subtitle') }}</span>
            </a>

            <nav class="masthead-nav" aria-label="{{ __('dashboard.header.nav_aria') }}">
                <a href="#observasi">{{ __('dashboard.header.nav_observation') }}</a>
                <a href="#analytics">{{ __('dashboard.header.nav_charts') }}</a>
                <a href="#prakiraan">{{ __('dashboard.header.nav_forecast') }}</a>
                <a href="#api-explorer">{{ __('dashboard.header.nav_console') }}</a>
                <a href="{{ route('docs.api') }}" target="_blank" rel="noopener">API Docs</a>
                <span class="masthead-spec">TTL {{ (int) ($cacheTtlSeconds / 60) }}m · {{ strtoupper($cacheDriver) }}</span>
                <div class="masthead-lang" role="group" aria-label="{{ __('dashboard.header.lang_switcher_aria') }}">
                    <div class="lang-switch">
                        <a
                            href="{{ route('lang.switch', ['locale' => 'id']) }}"
                            class="lang-opt {{ $currentLocale === 'id' ? 'active' : '' }}"
                            @if ($currentLocale === 'id') aria-current="true" @endif
                        >ID</a>
                        <a
                            href="{{ route('lang.switch', ['locale' => 'en']) }}"
                            class="lang-opt {{ $currentLocale === 'en' ? 'active' : '' }}"
                            @if ($currentLocale === 'en') aria-current="true" @endif
                        >EN</a>
                    </div>
                </div>
            </nav>
        </div>
    </header>

    <main class="page-shell">
        {{-- Workbench Control Bar + Station Switcher --}}
        <section class="workbench" aria-label="{{ __('dashboard.workbench.aria') }}">
            <div class="workbench-top">
                <div class="workbench-filters">
                    <div class="field-group">
                        <label for="citySelect" class="field-label">{{ __('dashboard.workbench.city_label') }}</label>
                        <select id="citySelect" class="field-select">
                            @foreach ($cities as $city)
                                <option value="{{ $city['slug'] }}" @selected($city['slug'] === $defaultCity)>
                                    {{ $city['name'] }} — {{ $city['province'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field-group">
                        <span class="field-label">{{ __('dashboard.workbench.range_label') }}</span>
                        <div class="seg-group" role="group" aria-label="{{ __('dashboard.workbench.range_aria') }}">
                            @foreach ($allowedDays as $dayOption)
                                <button
                                    type="button"
                                    class="seg-btn {{ $dayOption === $defaultDays ? 'active' : '' }}"
                                    data-days="{{ $dayOption }}"
                                >
                                    {{ $dayOption }}{{ __('dashboard.workbench.day_suffix') }}
                                </button>
                            @endforeach
                        </div>
                    </div>
                </div>

                <div class="workbench-actions">
                    <button type="button" id="btnFetchNormal" class="btn btn-primary" title="{{ __('dashboard.workbench.btn_fetch_title') }}">
                        {{ __('dashboard.workbench.btn_fetch') }}
                    </button>
                    <button type="button" id="btnForceRefresh" class="btn" title="{{ __('dashboard.workbench.btn_refresh_title') }}">
                        {{ __('dashboard.workbench.btn_refresh') }}
                    </button>
                    <button type="button" id="btnClearCache" class="btn" title="{{ __('dashboard.workbench.btn_clear_title') }}">
                        {{ __('dashboard.workbench.btn_clear') }}
                    </button>
                    <button type="button" id="btnSimulateDown" class="btn btn-outage" title="{{ __('dashboard.workbench.btn_simulate_down_title') }}">
                        <span id="simulateDownLabel">{{ __('dashboard.workbench.btn_simulate_down') }}</span>
                    </button>
                </div>
            </div>

            <div class="station-strip" id="cityPills" role="tablist" aria-label="{{ __('dashboard.workbench.stations_aria') }}">
                @foreach ($cities as $city)
                    <button
                        type="button"
                        role="tab"
                        class="station-tab {{ $city['slug'] === $defaultCity ? 'active' : '' }}"
                        data-city-pill="{{ $city['slug'] }}"
                    >
                        <span class="cache-led {{ $city['cache']['is_cached'] ? 'warm' : '' }}" title="{{ __('dashboard.workbench.cache_led_title') }}"></span>
                        <span>{{ $city['name'] }}</span>
                    </button>
                @endforeach
            </div>
        </section>

        {{-- Graceful Fallback Alert Strip --}}
        <section id="fallbackBanner" class="fallback-strip" role="alert">
            <div>
                <h4 id="fallbackTitle">{{ __('dashboard.fallback.default_title') }}</h4>
                <p id="fallbackMessage">{{ __('dashboard.fallback.default_message') }}</p>
            </div>
        </section>

        {{-- Primary Asymmetric Observatory Grid --}}
        <section id="observasi" class="observatory-grid" aria-label="{{ __('dashboard.observation.aria') }}">
            {{-- Left: Weather Instrument Readout --}}
            <article class="panel observation-panel">
                <div class="obs-header">
                    <div>
                        <p class="panel-kicker">{{ __('dashboard.observation.kicker') }}</p>
                        <h2 id="heroCity" class="obs-city">{{ __('dashboard.observation.loading_city') }}</h2>
                        <p id="heroRegion" class="obs-region">{{ __('dashboard.observation.connecting') }}</p>
                    </div>
                    <span id="heroCoords" class="obs-coords">-- , --</span>
                </div>

                <div class="obs-reading">
                    <div class="obs-temp-wrap">
                        <div id="heroIcon" class="obs-icon" aria-hidden="true"></div>
                        <div>
                            <div id="heroTemp" class="obs-temp">--°C</div>
                            <div id="heroCondition" class="obs-condition">{{ __('dashboard.observation.loading_condition') }}</div>
                            <div id="heroFeels" class="obs-feels">{{ __('dashboard.observation.feels_placeholder') }}</div>
                        </div>
                    </div>

                    <div id="heroSummaryPills" class="obs-summary-inline">
                        <span>{{ __('dashboard.observation.loading_summary') }}</span>
                    </div>
                </div>

                <div class="spec-strip">
                    <div class="spec-cell">
                        <span class="spec-label">{{ __('dashboard.observation.humidity') }}</span>
                        <span id="kpiHumidity" class="spec-value">--%</span>
                        <span id="kpiHumidityFoot" class="spec-note">{{ __('dashboard.observation.humidity_note') }}</span>
                    </div>
                    <div class="spec-cell">
                        <span class="spec-label">{{ __('dashboard.observation.wind') }}</span>
                        <span id="kpiWind" class="spec-value">-- {{ __('dashboard.observation.wind_unit') }}</span>
                        <span id="kpiWindFoot" class="spec-note">{{ __('dashboard.observation.wind_note') }}</span>
                    </div>
                    <div class="spec-cell">
                        <span class="spec-label">{{ __('dashboard.observation.precipitation') }}</span>
                        <span id="kpiRain" class="spec-value">-- mm</span>
                        <span id="kpiRainFoot" class="spec-note">{{ __('dashboard.observation.precipitation_note') }}</span>
                    </div>
                    <div class="spec-cell">
                        <span class="spec-label">{{ __('dashboard.observation.cloud_uv') }}</span>
                        <span id="kpiCloudUv" class="spec-value">--%</span>
                        <span id="kpiCloudUvFoot" class="spec-note">{{ __('dashboard.observation.cloud_uv_note') }}</span>
                    </div>
                </div>
            </article>

            {{-- Right: Monospace API Telemetry Ledger --}}
            <aside class="panel telemetry-panel" aria-label="{{ __('dashboard.telemetry.aria') }}">
                <div class="panel-head">
                    <div>
                        <p class="panel-kicker">{{ __('dashboard.telemetry.kicker') }}</p>
                        <h3 class="panel-title">{{ __('dashboard.telemetry.title') }}</h3>
                    </div>
                    <span class="mono" style="font-size:0.71rem;color:var(--ink-muted);">OPEN-METEO v1</span>
                </div>

                <div class="ledger-list">
                    <div class="ledger-row">
                        <span class="ledger-key">CACHE_STATUS</span>
                        <span id="statusBadge" class="status-tag tag-live">
                            <span class="sq"></span>{{ __('dashboard.telemetry.loading_badge') }}
                        </span>
                    </div>

                    <div class="ledger-row">
                        <span class="ledger-key">RESPONSE_TIME</span>
                        <span id="responseTimeValue" class="ledger-val">-- ms</span>
                    </div>

                    <div class="ledger-row" style="flex-direction:column;align-items:stretch;gap:0.25rem;">
                        <div style="display:flex;justify-content:space-between;align-items:center;">
                            <span class="ledger-key">TTL_REMAINING</span>
                            <span id="ttlCountdown" class="ledger-val">--:--</span>
                        </div>
                        <div class="ttl-meter">
                            <div id="ttlBarFill" class="ttl-meter-fill" style="width:0%;"></div>
                        </div>
                        <span id="ttlSub" class="mono" style="font-size:0.69rem;color:var(--ink-muted);">{{ __('dashboard.telemetry.default_ttl_prefix') }} {{ $cacheTtlSeconds }}s</span>
                    </div>

                    <div class="ledger-row">
                        <span class="ledger-key">LAST_FETCHED</span>
                        <span id="fetchedAtValue" class="ledger-val" style="font-size:0.76rem;">--</span>
                    </div>

                    <div class="ledger-row">
                        <span class="ledger-key">CACHE_DRIVER</span>
                        <span id="responseTimeSub" class="ledger-val" style="font-size:0.76rem;">{{ $cacheDriver }}</span>
                    </div>
                </div>

                <div id="statusSub" class="ledger-sub-note">
                    {{ __('dashboard.telemetry.waiting_response') }}
                </div>
                <span id="fetchedAtSub" style="display:none;"></span>
            </aside>
        </section>

        {{-- Interactive Charts (Climate Atlas Style) --}}
        <section id="analytics" class="charts-grid" aria-label="{{ __('dashboard.charts.aria') }}">
            <div class="panel">
                <div class="panel-head">
                    <div>
                        <p class="panel-kicker">{{ __('dashboard.charts.thermal_kicker') }}</p>
                        <h3 class="panel-title">{{ __('dashboard.charts.thermal_title') }}</h3>
                    </div>
                </div>
                <div class="panel-body">
                    <div class="chart-stage">
                        <canvas id="tempChart"></canvas>
                    </div>
                </div>
            </div>

            <div class="panel">
                <div class="panel-head">
                    <div>
                        <p class="panel-kicker">{{ __('dashboard.charts.hydro_kicker') }}</p>
                        <h3 class="panel-title">{{ __('dashboard.charts.hydro_title') }}</h3>
                    </div>
                    <div class="seg-group" role="tablist">
                        <button type="button" class="seg-btn active" data-chart-tab="precip">{{ __('dashboard.charts.tab_rain') }}</button>
                        <button type="button" class="seg-btn" data-chart-tab="humidity">{{ __('dashboard.charts.tab_24h') }}</button>
                    </div>
                </div>
                <div class="panel-body">
                    <div class="chart-stage">
                        <canvas id="secondaryChart"></canvas>
                    </div>
                </div>
            </div>
        </section>

        {{-- Forecast Ledger Table --}}
        <section id="prakiraan" class="panel" aria-label="{{ __('dashboard.forecast.aria') }}">
            <div class="panel-head">
                <div>
                    <p class="panel-kicker">{{ __('dashboard.forecast.kicker') }}</p>
                    <h3 id="forecastTableTitle" class="panel-title">{{ __('dashboard.forecast.title') }}</h3>
                </div>
                <span class="mono" style="font-size:0.72rem;color:var(--ink-muted);">WMO CODE · NORMALIZED JSON</span>
            </div>
            <div class="table-scroll">
                <table class="ledger-table">
                    <thead>
                        <tr>
                            <th>{{ __('dashboard.forecast.col_date') }}</th>
                            <th>{{ __('dashboard.forecast.col_condition') }}</th>
                            <th>{{ __('dashboard.forecast.col_temp_range') }}</th>
                            <th>{{ __('dashboard.forecast.col_precip') }}</th>
                            <th>{{ __('dashboard.forecast.col_wind') }}</th>
                            <th>{{ __('dashboard.forecast.col_uv') }}</th>
                        </tr>
                    </thead>
                    <tbody id="forecastTableBody">
                        <tr>
                            <td colspan="6" style="text-align:center;color:var(--ink-muted);padding:1.5rem;">{{ __('dashboard.forecast.loading') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Internal REST API Explorer Console --}}
        <section id="api-explorer" class="panel" aria-label="{{ __('dashboard.explorer.aria') }}">
            <div class="panel-head">
                <div>
                    <p class="panel-kicker">{{ __('dashboard.explorer.kicker') }}</p>
                    <h3 class="panel-title">{{ __('dashboard.explorer.title') }}</h3>
                </div>
                <div style="display:flex;gap:0.4rem;flex-wrap:wrap;">
                    <button type="button" id="btnCopyCurl" class="btn btn-xs">{{ __('dashboard.explorer.copy_curl') }}</button>
                    <button type="button" id="btnCopyJson" class="btn btn-xs">{{ __('dashboard.explorer.copy_json') }}</button>
                </div>
            </div>
            <div class="panel-body">
                <div class="console-tabs">
                    <button type="button" class="endpoint-tab active" data-explorer-action="weather">
                        <span class="http-verb verb-get">GET</span>
                        /api/weather
                    </button>
                    <button type="button" class="endpoint-tab" data-explorer-action="cities">
                        <span class="http-verb verb-get">GET</span>
                        /api/weather/cities
                    </button>
                    <button type="button" class="endpoint-tab" data-explorer-action="clear">
                        <span class="http-verb verb-post">POST</span>
                        /api/weather/cache/clear
                    </button>
                </div>

                <div class="console-meta">
                    <span id="explorerUrl" class="console-url">GET /api/weather</span>
                    <div style="display:flex;align-items:center;gap:0.65rem;flex-wrap:wrap;">
                        <span id="explorerLatency" class="mono" style="font-size:0.74rem;color:var(--ink-muted);">-- ms</span>
                        <span id="explorerHttpBadge" class="status-tag tag-live">HTTP --</span>
                    </div>
                </div>

                <pre id="explorerJson" class="console-output">{{ __('dashboard.explorer.waiting') }}</pre>
            </div>
        </section>
    </main>

    <footer class="colophon">
        <div>
            <strong>Nusantara Weather API</strong> — {{ __('dashboard.footer.showcase_by') }} <strong>Mukrim</strong>
        </div>
        <div class="mono" style="font-size:0.72rem;">
            {{ __('dashboard.footer.tech_stack') }}
        </div>
    </footer>

    <div id="toast" class="toast" role="status" aria-live="polite"></div>

    <script>
        window.WEATHER_DASHBOARD_CONFIG = @json($dashboardConfig);
        window.__I18N__ = @json($jsTranslations);
    </script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
    <script src="{{ asset('js/dashboard.js') }}?v=2"></script>
</body>
</html>
