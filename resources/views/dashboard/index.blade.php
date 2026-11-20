<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nusantara Weather API — Observatorium Cuaca &amp; Iklim Kota Indonesia</title>
    <meta name="description" content="Dashboard Public REST API Cuaca &amp; Iklim Kota Indonesia berbasis Laravel, Service Layer, Cache TTL, Graceful Fallback, dan Chart.js menggunakan Open-Meteo API.">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@400;500;600;700&family=IBM+Plex+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('css/dashboard.css') }}">
</head>
<body>
    <div id="loadingBar" class="loading-bar" aria-hidden="true"></div>

    <header class="masthead">
        <div class="masthead-inner">
            <a href="{{ route('dashboard.index') }}" class="masthead-brand">
                <span class="station-code">ID-METEO</span>
                <h1 class="masthead-title">Nusantara Weather API</h1>
                <span class="masthead-sep" aria-hidden="true">/</span>
                <span class="masthead-sub">Cuaca &amp; Iklim Kota Indonesia</span>
            </a>

            <nav class="masthead-nav" aria-label="Navigasi Dashboard">
                <a href="#observasi">Observasi</a>
                <a href="#analytics">Grafik</a>
                <a href="#prakiraan">Prakiraan</a>
                <a href="#api-explorer">API Console</a>
                <span class="masthead-spec">TTL {{ (int) ($cacheTtlSeconds / 60) }}m · {{ strtoupper($cacheDriver) }}</span>
            </nav>
        </div>
    </header>

    <main class="page-shell">
        {{-- Workbench Control Bar + Station Switcher --}}
        <section class="workbench" aria-label="Kontrol Stasiun dan Simulasi Cache">
            <div class="workbench-top">
                <div class="workbench-filters">
                    <div class="field-group">
                        <label for="citySelect" class="field-label">Stasiun Kota</label>
                        <select id="citySelect" class="field-select">
                            @foreach ($cities as $city)
                                <option value="{{ $city['slug'] }}" @selected($city['slug'] === $defaultCity)>
                                    {{ $city['name'] }} — {{ $city['province'] }}
                                </option>
                            @endforeach
                        </select>
                    </div>

                    <div class="field-group">
                        <span class="field-label">Rentang Prakiraan</span>
                        <div class="seg-group" role="group" aria-label="Rentang Hari Prakiraan">
                            @foreach ($allowedDays as $dayOption)
                                <button
                                    type="button"
                                    class="seg-btn {{ $dayOption === $defaultDays ? 'active' : '' }}"
                                    data-days="{{ $dayOption }}"
                                >
                                    {{ $dayOption }}H
                                </button>
                            @endforeach
                        </div>
                    </div>
                </div>

                <div class="workbench-actions">
                    <button type="button" id="btnFetchNormal" class="btn btn-primary" title="Ambil data menggunakan cache bila masih aktif">
                        Ambil Data
                    </button>
                    <button type="button" id="btnForceRefresh" class="btn" title="Lewati cache dan tarik langsung dari Open-Meteo">
                        Force Refresh
                    </button>
                    <button type="button" id="btnClearCache" class="btn" title="Kosongkan fresh cache Laravel">
                        Clear Cache
                    </button>
                    <button type="button" id="btnSimulateDown" class="btn btn-outage" title="Aktifkan simulasi API upstream down untuk uji fallback">
                        <span id="simulateDownLabel">Simulasi API Down</span>
                    </button>
                </div>
            </div>

            <div class="station-strip" id="cityPills" role="tablist" aria-label="Pintasan Stasiun Kota">
                @foreach ($cities as $city)
                    <button
                        type="button"
                        role="tab"
                        class="station-tab {{ $city['slug'] === $defaultCity ? 'active' : '' }}"
                        data-city-pill="{{ $city['slug'] }}"
                    >
                        <span class="cache-led {{ $city['cache']['is_cached'] ? 'warm' : '' }}" title="Indikator fresh cache"></span>
                        <span>{{ $city['name'] }}</span>
                    </button>
                @endforeach
            </div>
        </section>

        {{-- Graceful Fallback Alert Strip --}}
        <section id="fallbackBanner" class="fallback-strip" role="alert">
            <div>
                <h4 id="fallbackTitle">Graceful Fallback Aktif</h4>
                <p id="fallbackMessage">API upstream sedang tidak dapat dijangkau. Sistem tetap menyajikan data terakhir yang tersedia.</p>
            </div>
        </section>

        {{-- Primary Asymmetric Observatory Grid --}}
        <section id="observasi" class="observatory-grid" aria-label="Pembacaan Cuaca dan Telemetri API">
            {{-- Left: Weather Instrument Readout --}}
            <article class="panel observation-panel">
                <div class="obs-header">
                    <div>
                        <p class="panel-kicker">PEMBACAAN STASIUN SAAT INI</p>
                        <h2 id="heroCity" class="obs-city">Memuat Kota...</h2>
                        <p id="heroRegion" class="obs-region">Menghubungkan ke OpenMeteoService...</p>
                    </div>
                    <span id="heroCoords" class="obs-coords">-- , --</span>
                </div>

                <div class="obs-reading">
                    <div class="obs-temp-wrap">
                        <div id="heroIcon" class="obs-icon" aria-hidden="true"></div>
                        <div>
                            <div id="heroTemp" class="obs-temp">--°C</div>
                            <div id="heroCondition" class="obs-condition">Memuat kondisi...</div>
                            <div id="heroFeels" class="obs-feels">Terasa seperti --°C</div>
                        </div>
                    </div>

                    <div id="heroSummaryPills" class="obs-summary-inline">
                        <span>Memuat ringkasan iklim...</span>
                    </div>
                </div>

                <div class="spec-strip">
                    <div class="spec-cell">
                        <span class="spec-label">Kelembapan</span>
                        <span id="kpiHumidity" class="spec-value">--%</span>
                        <span id="kpiHumidityFoot" class="spec-note">Relatif 2m</span>
                    </div>
                    <div class="spec-cell">
                        <span class="spec-label">Angin</span>
                        <span id="kpiWind" class="spec-value">-- km/j</span>
                        <span id="kpiWindFoot" class="spec-note">Arah 10m</span>
                    </div>
                    <div class="spec-cell">
                        <span class="spec-label">Presipitasi</span>
                        <span id="kpiRain" class="spec-value">-- mm</span>
                        <span id="kpiRainFoot" class="spec-note">Peluang hujan</span>
                    </div>
                    <div class="spec-cell">
                        <span class="spec-label">Awan &amp; UV</span>
                        <span id="kpiCloudUv" class="spec-value">--%</span>
                        <span id="kpiCloudUvFoot" class="spec-note">Indeks UV maks</span>
                    </div>
                </div>
            </article>

            {{-- Right: Monospace API Telemetry Ledger --}}
            <aside class="panel telemetry-panel" aria-label="Telemetri Cache dan API Real-Time">
                <div class="panel-head">
                    <div>
                        <p class="panel-kicker">TELEMETRI REST API</p>
                        <h3 class="panel-title">Status Sumber Data &amp; Cache</h3>
                    </div>
                    <span class="mono" style="font-size:0.71rem;color:var(--ink-muted);">OPEN-METEO v1</span>
                </div>

                <div class="ledger-list">
                    <div class="ledger-row">
                        <span class="ledger-key">CACHE_STATUS</span>
                        <span id="statusBadge" class="status-tag tag-live">
                            <span class="sq"></span>MEMUAT...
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
                        <span id="ttlSub" class="mono" style="font-size:0.69rem;color:var(--ink-muted);">TTL default {{ $cacheTtlSeconds }}s</span>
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
                    Menunggu respons dari endpoint internal /api/weather...
                </div>
                <span id="fetchedAtSub" style="display:none;"></span>
            </aside>
        </section>

        {{-- Interactive Charts (Climate Atlas Style) --}}
        <section id="analytics" class="charts-grid" aria-label="Grafik Interaktif Cuaca">
            <div class="panel">
                <div class="panel-head">
                    <div>
                        <p class="panel-kicker">ANALISIS TERMAL</p>
                        <h3 class="panel-title">Suhu Maksimum &amp; Minimum Harian (°C)</h3>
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
                        <p class="panel-kicker">HIDROMETEOROLOGI</p>
                        <h3 class="panel-title">Curah Hujan &amp; Kelembapan</h3>
                    </div>
                    <div class="seg-group" role="tablist">
                        <button type="button" class="seg-btn active" data-chart-tab="precip">Hujan</button>
                        <button type="button" class="seg-btn" data-chart-tab="humidity">24 Jam</button>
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
        <section id="prakiraan" class="panel" aria-label="Tabel Prakiraan Harian">
            <div class="panel-head">
                <div>
                    <p class="panel-kicker">LOG PRAKIRAAN</p>
                    <h3 id="forecastTableTitle" class="panel-title">Detail Prakiraan Harian</h3>
                </div>
                <span class="mono" style="font-size:0.72rem;color:var(--ink-muted);">WMO CODE · NORMALIZED JSON</span>
            </div>
            <div class="table-scroll">
                <table class="ledger-table">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Kondisi WMO</th>
                            <th>Rentang Suhu (Min / Max)</th>
                            <th>Curah Hujan</th>
                            <th>Angin Maks</th>
                            <th>UV Maks</th>
                        </tr>
                    </thead>
                    <tbody id="forecastTableBody">
                        <tr>
                            <td colspan="6" style="text-align:center;color:var(--ink-muted);padding:1.5rem;">Memuat data prakiraan...</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        {{-- Internal REST API Explorer Console --}}
        <section id="api-explorer" class="panel" aria-label="REST API Explorer">
            <div class="panel-head">
                <div>
                    <p class="panel-kicker">ENDPOINT INSPECTOR</p>
                    <h3 class="panel-title">Internal REST API Explorer</h3>
                </div>
                <div style="display:flex;gap:0.4rem;flex-wrap:wrap;">
                    <button type="button" id="btnCopyCurl" class="btn btn-xs">Salin cURL</button>
                    <button type="button" id="btnCopyJson" class="btn btn-xs">Salin JSON</button>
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

                <pre id="explorerJson" class="console-output">// Menunggu respons REST API...</pre>
            </div>
        </section>
    </main>

    <footer class="colophon">
        <div>
            <strong>Nusantara Weather API</strong> — Standalone Laravel REST API &amp; Caching Showcase oleh <strong>Mukrim</strong>
        </div>
        <div class="mono" style="font-size:0.72rem;">
            Upstream: Open-Meteo Forecast API · Service Layer + Cache TTL + Graceful Fallback
        </div>
    </footer>

    <div id="toast" class="toast" role="status" aria-live="polite"></div>

    <script>
        window.WEATHER_DASHBOARD_CONFIG = @json($dashboardConfig);
    </script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.7/dist/chart.umd.min.js"></script>
    <script src="{{ asset('js/dashboard.js') }}"></script>
</body>
</html>
