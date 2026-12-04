(() => {
    const config = window.WEATHER_DASHBOARD_CONFIG || {};
    const i18n = window.__I18N__ || {};

    function t(key, vars = {}, fallback = '') {
        const raw = typeof i18n[key] === 'string' ? i18n[key] : fallback;
        return raw.replace(/\{(\w+)\}/g, (_, name) => (
            Object.prototype.hasOwnProperty.call(vars, name) ? String(vars[name]) : `{${name}}`
        ));
    }

    function localizeWmoLabel(code, fallbackLabel) {
        if (i18n.wmo && code !== null && code !== undefined) {
            const mapped = i18n.wmo[String(code)];
            if (mapped) {
                return mapped;
            }
        }
        return fallbackLabel || (i18n.wmo && i18n.wmo.unknown) || 'Kondisi Tidak Diketahui';
    }

    function localizeCompass(label) {
        if (!label) {
            return 'N/A';
        }
        if (i18n.compass && i18n.compass[label]) {
            return i18n.compass[label];
        }
        return label;
    }

    function parseIsoDateParts(dateStr) {
        if (typeof dateStr !== 'string') {
            return null;
        }
        const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(dateStr);
        if (!match) {
            return null;
        }
        const year = Number(match[1]);
        const month = Number(match[2]) - 1;
        const day = Number(match[3]);
        return new Date(Date.UTC(year, month, day));
    }

    function localizeDayName(dateStr, fallbackName) {
        const dt = parseIsoDateParts(dateStr);
        if (dt && Array.isArray(i18n.days) && i18n.days.length === 7) {
            return i18n.days[dt.getUTCDay()] || fallbackName;
        }
        return fallbackName || dateStr;
    }

    function localizeShortDate(dateStr, fallbackShort) {
        const dt = parseIsoDateParts(dateStr);
        if (dt && Array.isArray(i18n.months) && i18n.months.length === 12) {
            const monthLabel = i18n.months[dt.getUTCMonth()];
            if (monthLabel) {
                return `${dt.getUTCDate()} ${monthLabel}`;
            }
        }
        return fallbackShort || dateStr;
    }

    const state = {
        city: config.defaultCity || 'makassar',
        days: Number(config.defaultDays || 7),
        simulateDown: false,
        secondaryChartTab: 'precip',
        lastWeatherResponse: null,
        lastExplorerUrl: '',
        lastExplorerMethod: 'GET',
        lastExplorerJson: null,
        ttlRemaining: 0,
        ttlTotal: Number(config.cacheTtlSeconds || 300),
        ttlInterval: null,
    };

    const el = {
        loadingBar: document.getElementById('loadingBar'),
        toast: document.getElementById('toast'),
        citySelect: document.getElementById('citySelect'),
        cityPills: document.getElementById('cityPills'),
        daysButtons: document.querySelectorAll('[data-days]'),
        btnFetchNormal: document.getElementById('btnFetchNormal'),
        btnForceRefresh: document.getElementById('btnForceRefresh'),
        btnClearCache: document.getElementById('btnClearCache'),
        btnSimulateDown: document.getElementById('btnSimulateDown'),
        simulateDownLabel: document.getElementById('simulateDownLabel'),

        // Telemetry
        statusBadge: document.getElementById('statusBadge'),
        statusSub: document.getElementById('statusSub'),
        responseTimeValue: document.getElementById('responseTimeValue'),
        responseTimeSub: document.getElementById('responseTimeSub'),
        ttlCountdown: document.getElementById('ttlCountdown'),
        ttlBarFill: document.getElementById('ttlBarFill'),
        ttlSub: document.getElementById('ttlSub'),
        fetchedAtValue: document.getElementById('fetchedAtValue'),
        fetchedAtSub: document.getElementById('fetchedAtSub'),

        // Fallback banner
        fallbackBanner: document.getElementById('fallbackBanner'),
        fallbackTitle: document.getElementById('fallbackTitle'),
        fallbackMessage: document.getElementById('fallbackMessage'),

        // Hero & Specs
        heroCity: document.getElementById('heroCity'),
        heroRegion: document.getElementById('heroRegion'),
        heroCoords: document.getElementById('heroCoords'),
        heroIcon: document.getElementById('heroIcon'),
        heroTemp: document.getElementById('heroTemp'),
        heroCondition: document.getElementById('heroCondition'),
        heroFeels: document.getElementById('heroFeels'),
        heroSummaryPills: document.getElementById('heroSummaryPills'),

        kpiHumidity: document.getElementById('kpiHumidity'),
        kpiHumidityFoot: document.getElementById('kpiHumidityFoot'),
        kpiWind: document.getElementById('kpiWind'),
        kpiWindFoot: document.getElementById('kpiWindFoot'),
        kpiRain: document.getElementById('kpiRain'),
        kpiRainFoot: document.getElementById('kpiRainFoot'),
        kpiCloudUv: document.getElementById('kpiCloudUv'),
        kpiCloudUvFoot: document.getElementById('kpiCloudUvFoot'),

        // Forecast table & charts
        forecastTableTitle: document.getElementById('forecastTableTitle'),
        forecastTableBody: document.getElementById('forecastTableBody'),
        secondaryTabs: document.querySelectorAll('[data-chart-tab]'),

        // API Explorer
        explorerButtons: document.querySelectorAll('[data-explorer-action]'),
        explorerUrl: document.getElementById('explorerUrl'),
        explorerHttpBadge: document.getElementById('explorerHttpBadge'),
        explorerLatency: document.getElementById('explorerLatency'),
        explorerJson: document.getElementById('explorerJson'),
        btnCopyJson: document.getElementById('btnCopyJson'),
        btnCopyCurl: document.getElementById('btnCopyCurl'),
    };

    let tempChart = null;
    let secondaryChart = null;
    let toastTimer = null;

    const palette = {
        ochre: '#c85a17',
        ochreFill: 'rgba(200, 90, 23, 0.09)',
        teal: '#0f5c5c',
        tealFill: 'rgba(15, 92, 92, 0.09)',
        ocean: '#1d6f8a',
        oceanBar: 'rgba(29, 111, 138, 0.78)',
        grid: '#e6e3da',
        tick: '#70757c',
        ink: '#16181a',
    };

    function showToast(message) {
        if (!el.toast) {
            return;
        }
        el.toast.textContent = message;
        el.toast.classList.add('show');
        clearTimeout(toastTimer);
        toastTimer = setTimeout(() => {
            el.toast.classList.remove('show');
        }, 3000);
    }

    function setLoading(isLoading) {
        if (!el.loadingBar) {
            return;
        }
        el.loadingBar.classList.toggle('active', isLoading);
        [el.btnFetchNormal, el.btnForceRefresh, el.btnClearCache].forEach((btn) => {
            if (btn) {
                btn.disabled = isLoading;
            }
        });
    }

    function formatSeconds(sec) {
        const safe = Math.max(0, Math.floor(sec));
        const m = String(Math.floor(safe / 60)).padStart(2, '0');
        const s = String(safe % 60).padStart(2, '0');
        return `${m}:${s}`;
    }

    function weatherIconSvg(iconName, size = 30) {
        const common = `width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"`;
        switch (iconName) {
            case 'sun':
                return `<svg ${common}><circle cx="12" cy="12" r="4"/><path d="M12 2v2m0 16v2M4.93 4.93l1.41 1.41m11.32 11.32 1.41 1.41M2 12h2m16 0h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"/></svg>`;
            case 'sun-cloud':
            case 'cloud-sun':
                return `<svg ${common}><path d="M12 2v2m-7.07.93 1.41 1.41M20 12h2M19.07 4.93l-1.41 1.41M15.947 12.65a4 4 0 0 0-5.925-4.128"/><path d="M13 22H7a5 5 0 1 1 4.9-6H13a3 3 0 0 1 0 6Z"/></svg>`;
            case 'rain':
            case 'rain-heavy':
            case 'drizzle':
                return `<svg ${common}><path d="M4 14.899A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 2.5 8.242"/><path d="M8 19v2m4-4v4m4-2v2"/></svg>`;
            case 'storm':
                return `<svg ${common}><path d="M6 16.326A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 .5 8.973"/><path d="m13 12-3 5h4l-3 5"/></svg>`;
            case 'fog':
                return `<svg ${common}><path d="M4 14.899A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 2.5 8.242"/><path d="M3 19h18M5 22h14"/></svg>`;
            default:
                return `<svg ${common}><path d="M17.5 19H9a7 7 0 1 1 6.71-9h1.79a4.5 4.5 0 1 1 0 9Z"/></svg>`;
        }
    }

    function startTtlTimer(remainingSeconds, totalSeconds, isFallback) {
        clearInterval(state.ttlInterval);
        state.ttlRemaining = Math.max(0, Number(remainingSeconds || 0));
        state.ttlTotal = Math.max(1, Number(totalSeconds || 300));

        const renderTtl = () => {
            if (isFallback) {
                el.ttlCountdown.textContent = '00:00';
                el.ttlBarFill.style.width = '0%';
                el.ttlSub.textContent = t('ttl_fallback_active', {}, 'Fallback aktif — fresh cache tidak digunakan');
                return;
            }

            el.ttlCountdown.textContent = formatSeconds(state.ttlRemaining);
            const pct = Math.min(100, Math.max(0, (state.ttlRemaining / state.ttlTotal) * 100));
            el.ttlBarFill.style.width = `${pct}%`;
            el.ttlSub.textContent = state.ttlRemaining > 0
                ? t('ttl_window', { seconds: state.ttlTotal, minutes: Math.round(state.ttlTotal / 60) }, `Jendela cache ${state.ttlTotal}s`)
                : t('ttl_expired', {}, 'TTL habis — request berikutnya memicu LIVE FETCH');
        };

        renderTtl();

        if (!isFallback && state.ttlRemaining > 0) {
            state.ttlInterval = setInterval(() => {
                if (state.ttlRemaining > 0) {
                    state.ttlRemaining -= 1;
                    renderTtl();
                } else {
                    clearInterval(state.ttlInterval);
                }
            }, 1000);
        }
    }

    function renderTelemetry(meta) {
        const status = meta.cache_status || 'LIVE FETCH';
        let tagClass = 'tag-live';
        let statusHint = t('status_live', {}, 'Diambil langsung dari Open-Meteo Public API lalu disimpan ke Laravel Cache.');

        if (status === 'CACHE HIT') {
            tagClass = 'tag-hit';
            statusHint = t('status_hit', {}, 'Disajikan langsung dari Laravel Cache tanpa panggilan HTTP ke upstream.');
        } else if (status === 'STALE FALLBACK') {
            tagClass = 'tag-stale';
            statusHint = t('status_stale', {}, 'Upstream tidak tersedia — menyajikan snapshot terakhir dari stale cache 24 jam.');
        } else if (status === 'EMERGENCY FALLBACK') {
            tagClass = 'tag-emergency';
            statusHint = t('status_emergency', {}, 'Upstream tidak tersedia & cache kota kosong — menyajikan baseline fallback.');
        }

        el.statusBadge.className = `status-tag ${tagClass}`;
        el.statusBadge.innerHTML = `<span class="sq"></span>${status}`;
        el.statusSub.textContent = statusHint;

        const ms = Number(meta.response_time_ms || 0).toFixed(2);
        el.responseTimeValue.textContent = `${ms} ms`;
        el.responseTimeSub.textContent = String(meta.cache_driver || 'database').toUpperCase();

        startTtlTimer(meta.ttl_remaining_seconds, meta.ttl_seconds, Boolean(meta.is_fallback));

        el.fetchedAtValue.textContent = meta.fetched_at_display || meta.fetched_at || '-';
        if (el.fetchedAtSub) {
            el.fetchedAtSub.textContent = meta.source || 'Open-Meteo Public API';
        }

        // Graceful Fallback Banner
        if (meta.is_fallback) {
            const isEmergency = status === 'EMERGENCY FALLBACK';
            el.fallbackBanner.classList.add('show');
            el.fallbackBanner.classList.toggle('emergency', isEmergency);
            el.fallbackTitle.textContent = isEmergency
                ? t('fallback_emergency_title', {}, 'EMERGENCY FALLBACK — Upstream Tidak Terjangkau & Cache Kosong')
                : t('fallback_stale_title', {}, 'STALE FALLBACK — Menyajikan Snapshot Cache Terakhir');
            const reason = meta.simulated_outage
                ? t('fallback_simulated_reason', {}, meta.fallback_reason || 'Simulasi gangguan upstream Open-Meteo API diaktifkan.')
                : (i18n.locale === 'en'
                    ? t('fallback_default_reason', {}, 'Upstream API is unreachable.')
                    : (meta.fallback_reason || t('fallback_default_reason', {}, 'API upstream tidak dapat dijangkau.')));
            const http200Note = t('fallback_http_200_note', {}, 'Respons tetap HTTP 200 tanpa error 500.');
            el.fallbackMessage.textContent = `${reason} ${http200Note}`;
        } else {
            el.fallbackBanner.classList.remove('show', 'emergency');
        }
    }

    function renderWeatherHeroAndKpis(data) {
        const { city, current, summary } = data;
        const windUnit = t('wind_unit', {}, 'km/j');

        el.heroCity.textContent = city.name;
        el.heroRegion.textContent = `${city.province} · ${city.region} (${city.tz_abbr})`;
        el.heroCoords.textContent = `${Number(city.latitude).toFixed(4)}, ${Number(city.longitude).toFixed(4)}`;
        el.heroIcon.innerHTML = weatherIconSvg(current.weather_icon, 30);
        el.heroTemp.textContent = `${current.temperature_c}°C`;
        el.heroCondition.textContent = localizeWmoLabel(current.weather_code, current.weather_label);
        el.heroFeels.textContent = t('feels_observed', {
            feels: current.feels_like_c,
            time: current.observed_at.replace('T', ' '),
        }, `Terasa ${current.feels_like_c}°C · Observasi ${current.observed_at.replace('T', ' ')}`);

        el.heroSummaryPills.innerHTML = `
            <span>${t('avg_max', { days: summary.days_requested }, `Rerata Max (${summary.days_requested}h)`)}: <strong>${summary.avg_temp_max_c}°C</strong></span>
            <span>${t('avg_min', { days: summary.days_requested }, `Rerata Min (${summary.days_requested}h)`)}: <strong>${summary.avg_temp_min_c}°C</strong></span>
            <span>${t('total_rain', {}, 'Akumulasi Hujan')}: <strong>${summary.total_precipitation_mm} mm</strong></span>
        `;

        el.kpiHumidity.textContent = `${current.humidity_pct}%`;
        el.kpiHumidityFoot.textContent = current.humidity_pct >= 80
            ? t('humidity_high', {}, 'Lembap tinggi khas tropis')
            : t('humidity_stable', {}, 'Kelembapan udara stabil');

        el.kpiWind.textContent = `${current.wind_speed_kmh} ${windUnit}`;
        el.kpiWindFoot.textContent = t('wind_foot', {
            dir: localizeCompass(current.wind_direction_label),
            deg: current.wind_direction_deg ?? '-',
            max: summary.max_wind_speed_kmh,
        }, `Arah ${current.wind_direction_label} (${current.wind_direction_deg ?? '-'}°) · Maks ${summary.max_wind_speed_kmh}`);

        el.kpiRain.textContent = `${current.precipitation_mm} mm`;
        el.kpiRainFoot.textContent = t('rain_foot', { prob: summary.max_precipitation_prob_pct }, `Peluang puncak ${summary.max_precipitation_prob_pct}%`);

        el.kpiCloudUv.textContent = `${current.cloud_cover_pct}%`;
        el.kpiCloudUvFoot.textContent = t('uv_foot', { uv: summary.max_uv_index }, `UV maks ${summary.max_uv_index}`);
    }

    function renderForecastTable(daily, days) {
        el.forecastTableTitle.textContent = t('forecast_title_days', { days }, `Detail Prakiraan Harian (${days} Hari)`);

        if (!daily || daily.length === 0) {
            el.forecastTableBody.innerHTML = `<tr><td colspan="6" style="text-align:center;color:#70757c;padding:1.5rem;">${t('forecast_empty', {}, 'Data prakiraan tidak tersedia.')}</td></tr>`;
            return;
        }

        const windUnit = t('wind_unit', {}, 'km/j');
        const todayLabel = t('today', {}, 'Hari Ini');
        const minAll = Math.min(...daily.map((d) => d.temp_min_c));
        const maxAll = Math.max(...daily.map((d) => d.temp_max_c));
        const span = Math.max(1, maxAll - minAll);

        el.forecastTableBody.innerHTML = daily.map((day, index) => {
            const leftPct = ((day.temp_min_c - minAll) / span) * 100;
            const widthPct = Math.max(14, ((day.temp_max_c - day.temp_min_c) / span) * 100);
            const dayLabel = index === 0 ? todayLabel : localizeDayName(day.date, day.day_name);
            const shortDate = localizeShortDate(day.date, day.short_date);
            const weatherLabel = localizeWmoLabel(day.weather_code, day.weather_label);

            return `
                <tr>
                    <td>
                        <div style="font-weight:600;">${dayLabel}</div>
                        <div class="mono" style="font-size:0.72rem;color:#70757c;">${shortDate}</div>
                    </td>
                    <td>
                        <span class="cond-badge tone-${day.weather_tone || 'slate'}">
                            ${weatherIconSvg(day.weather_icon, 14)}
                            ${weatherLabel}
                        </span>
                    </td>
                    <td>
                        <div class="thermal-cell">
                            <span style="color:#70757c;">${day.temp_min_c}°</span>
                            <div class="thermal-track">
                                <div class="thermal-span" style="left:${leftPct.toFixed(1)}%;width:${Math.min(100 - leftPct, widthPct).toFixed(1)}%;"></div>
                            </div>
                            <span style="font-weight:700;color:#16181a;">${day.temp_max_c}°</span>
                        </div>
                    </td>
                    <td class="mono">
                        <strong>${day.precipitation_mm} mm</strong>
                        <span style="color:#70757c;font-size:0.74rem;">(${day.precipitation_prob_pct}%)</span>
                    </td>
                    <td class="mono">${day.wind_speed_max_kmh} ${windUnit}</td>
                    <td class="mono">
                        <span style="font-weight:600;color:${day.uv_index_max >= 8 ? '#9f1239' : '#0f5c5c'};">
                            ${day.uv_index_max}
                        </span>
                    </td>
                </tr>
            `;
        }).join('');
    }

    function baseChartOptions() {
        return {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: {
                legend: {
                    position: 'top',
                    align: 'end',
                    labels: {
                        boxWidth: 10,
                        boxHeight: 10,
                        color: '#4a4e54',
                        font: { family: "'IBM Plex Mono', monospace", size: 11, weight: '500' },
                    },
                },
                tooltip: {
                    backgroundColor: palette.ink,
                    titleFont: { family: "'IBM Plex Mono', monospace", size: 11 },
                    bodyFont: { family: "'IBM Plex Mono', monospace", size: 11 },
                    padding: 10,
                    cornerRadius: 2,
                },
            },
        };
    }

    function renderCharts(data) {
        if (typeof Chart === 'undefined') {
            return;
        }

        const daily = data.daily || [];
        const todayLabel = t('today', {}, 'Hari Ini');
        const labels = daily.map((d, idx) => {
            const shortDate = localizeShortDate(d.date, d.short_date);
            const dayName = localizeDayName(d.date, d.day_name);
            return idx === 0 ? `${todayLabel} (${shortDate})` : `${dayName} ${shortDate}`;
        });

        const tempCtx = document.getElementById('tempChart');
        if (tempCtx) {
            if (tempChart) {
                tempChart.destroy();
            }
            const opts = baseChartOptions();
            tempChart = new Chart(tempCtx, {
                type: 'line',
                data: {
                    labels,
                    datasets: [
                        {
                            label: t('chart_max', {}, 'Max (°C)'),
                            data: daily.map((d) => d.temp_max_c),
                            borderColor: palette.ochre,
                            backgroundColor: palette.ochreFill,
                            borderWidth: 2,
                            pointRadius: 3,
                            pointHoverRadius: 5,
                            pointBackgroundColor: palette.ochre,
                            tension: 0.25,
                            fill: true,
                        },
                        {
                            label: t('chart_min', {}, 'Min (°C)'),
                            data: daily.map((d) => d.temp_min_c),
                            borderColor: palette.teal,
                            backgroundColor: palette.tealFill,
                            borderWidth: 2,
                            pointRadius: 3,
                            pointHoverRadius: 5,
                            pointBackgroundColor: palette.teal,
                            tension: 0.25,
                            fill: true,
                        },
                    ],
                },
                options: {
                    ...opts,
                    plugins: {
                        ...opts.plugins,
                        tooltip: {
                            ...opts.plugins.tooltip,
                            callbacks: {
                                label: (ctx) => `${ctx.dataset.label}: ${ctx.parsed.y}°C`,
                            },
                        },
                    },
                    scales: {
                        x: {
                            grid: { display: false },
                            ticks: { color: palette.tick, font: { family: "'IBM Plex Mono', monospace", size: 10 } },
                        },
                        y: {
                            grid: { color: palette.grid },
                            ticks: { color: palette.tick, font: { family: "'IBM Plex Mono', monospace", size: 10 }, callback: (v) => `${v}°` },
                        },
                    },
                },
            });
        }

        renderSecondaryChart(data);
    }

    function renderSecondaryChart(data) {
        if (typeof Chart === 'undefined' || !data) {
            return;
        }
        const ctx = document.getElementById('secondaryChart');
        if (!ctx) {
            return;
        }
        if (secondaryChart) {
            secondaryChart.destroy();
        }

        const opts = baseChartOptions();

        if (state.secondaryChartTab === 'humidity') {
            const hourly = (data.hourly_next_24h || []).filter((_, i) => i % 2 === 0);
            secondaryChart = new Chart(ctx, {
                type: 'line',
                data: {
                    labels: hourly.map((h) => h.hour_label),
                    datasets: [
                        {
                            label: t('chart_humidity', {}, 'Kelembapan (%)'),
                            data: hourly.map((h) => h.humidity_pct),
                            borderColor: palette.teal,
                            backgroundColor: palette.tealFill,
                            borderWidth: 2,
                            pointRadius: 2.5,
                            fill: true,
                            tension: 0.25,
                            yAxisID: 'y',
                        },
                        {
                            label: t('chart_temp', {}, 'Suhu (°C)'),
                            data: hourly.map((h) => h.temperature_c),
                            borderColor: palette.ochre,
                            backgroundColor: 'transparent',
                            borderWidth: 2,
                            borderDash: [4, 3],
                            pointRadius: 2.5,
                            tension: 0.25,
                            yAxisID: 'y1',
                        },
                    ],
                },
                options: {
                    ...opts,
                    scales: {
                        x: { grid: { display: false }, ticks: { color: palette.tick, font: { family: "'IBM Plex Mono', monospace", size: 10 } } },
                        y: {
                            position: 'left',
                            min: 0,
                            max: 100,
                            grid: { color: palette.grid },
                            ticks: { color: palette.tick, font: { family: "'IBM Plex Mono', monospace", size: 10 }, callback: (v) => `${v}%` },
                        },
                        y1: {
                            position: 'right',
                            grid: { drawOnChartArea: false },
                            ticks: { color: palette.ochre, font: { family: "'IBM Plex Mono', monospace", size: 10 }, callback: (v) => `${v}°` },
                        },
                    },
                },
            });
            return;
        }

        const daily = data.daily || [];
        const todayLabel = t('today', {}, 'Hari Ini');
        const labels = daily.map((d, idx) => (
            idx === 0
                ? todayLabel
                : `${localizeDayName(d.date, d.day_name)} ${localizeShortDate(d.date, d.short_date)}`
        ));

        secondaryChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels,
                datasets: [
                    {
                        type: 'bar',
                        label: t('chart_rain', {}, 'Hujan (mm)'),
                        data: daily.map((d) => d.precipitation_mm),
                        backgroundColor: palette.oceanBar,
                        borderRadius: 2,
                        maxBarThickness: 28,
                        yAxisID: 'y',
                    },
                    {
                        type: 'line',
                        label: t('chart_prob', {}, 'Peluang (%)'),
                        data: daily.map((d) => d.precipitation_prob_pct),
                        borderColor: palette.ochre,
                        backgroundColor: 'transparent',
                        borderWidth: 2,
                        pointRadius: 3.5,
                        pointBackgroundColor: palette.ochre,
                        tension: 0.25,
                        yAxisID: 'y1',
                    },
                ],
            },
            options: {
                ...opts,
                scales: {
                    x: { grid: { display: false }, ticks: { color: palette.tick, font: { family: "'IBM Plex Mono', monospace", size: 10 } } },
                    y: {
                        position: 'left',
                        beginAtZero: true,
                        grid: { color: palette.grid },
                        ticks: { color: palette.tick, font: { family: "'IBM Plex Mono', monospace", size: 10 }, callback: (v) => `${v}mm` },
                    },
                    y1: {
                        position: 'right',
                        min: 0,
                        max: 100,
                        grid: { drawOnChartArea: false },
                        ticks: { color: palette.ochre, font: { family: "'IBM Plex Mono', monospace", size: 10 }, callback: (v) => `${v}%` },
                    },
                },
            },
        });
    }

    function updateExplorerView(method, url, statusCode, payload, clientLatencyMs) {
        state.lastExplorerMethod = method;
        state.lastExplorerUrl = url;
        state.lastExplorerJson = payload;

        el.explorerUrl.textContent = `${method} ${url}`;
        el.explorerHttpBadge.textContent = `HTTP ${statusCode}`;
        el.explorerHttpBadge.className = `status-tag ${statusCode >= 200 && statusCode < 300 ? 'tag-hit' : 'tag-emergency'}`;
        el.explorerLatency.textContent = t('round_trip', { ms: clientLatencyMs }, `${clientLatencyMs} ms (round-trip)`);
        el.explorerJson.textContent = JSON.stringify(payload, null, 2);
    }

    async function refreshCityPillsStatus() {
        try {
            const res = await fetch(config.endpoints.cities, { headers: { Accept: 'application/json' } });
            if (!res.ok) {
                return;
            }
            const json = await res.json();
            if (!Array.isArray(json.data)) {
                return;
            }

            json.data.forEach((city) => {
                const tab = el.cityPills.querySelector(`[data-city-pill="${city.slug}"]`);
                if (!tab) {
                    return;
                }
                const led = tab.querySelector('.cache-led');
                if (led) {
                    led.classList.toggle('warm', Boolean(city.cache && city.cache.is_cached));
                }
                tab.classList.toggle('active', city.slug === state.city);
            });
        } catch {
            // Silent indicator refresh
        }
    }

    async function fetchWeather({ forceRefresh = false } = {}) {
        setLoading(true);
        const params = new URLSearchParams({
            city: state.city,
            days: String(state.days),
        });
        if (forceRefresh) {
            params.set('refresh', '1');
        }
        if (state.simulateDown) {
            params.set('simulate_down', '1');
        }

        const url = `${config.endpoints.weather}?${params.toString()}`;
        const t0 = performance.now();

        try {
            const res = await fetch(url, { headers: { Accept: 'application/json' } });
            const json = await res.json();
            const roundTrip = (performance.now() - t0).toFixed(1);

            updateExplorerView('GET', url, res.status, json, roundTrip);

            if (!res.ok || !json.success) {
                showToast(json.message || t('toast_fetch_error', {}, 'Gagal mengambil data cuaca.'));
                return;
            }

            state.lastWeatherResponse = json;
            renderTelemetry(json.meta);
            renderWeatherHeroAndKpis(json.data);
            renderForecastTable(json.data.daily, json.meta.days);
            renderCharts(json.data);
            refreshCityPillsStatus();

            if (forceRefresh) {
                showToast(t('toast_force_refresh_done', {
                    status: json.meta.cache_status,
                    ms: json.meta.response_time_ms,
                }, `Force refresh selesai [${json.meta.cache_status} · ${json.meta.response_time_ms} ms]`));
            }
        } catch (err) {
            showToast(t('toast_network_error', { error: err.message }, `Kesalahan jaringan: ${err.message}`));
        } finally {
            setLoading(false);
        }
    }

    async function runClearCache(targetCity = null) {
        setLoading(true);
        const url = config.endpoints.clearCache;
        const body = targetCity ? { city: targetCity } : {};
        const t0 = performance.now();

        try {
            const res = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(body),
            });
            const json = await res.json();
            const roundTrip = (performance.now() - t0).toFixed(1);

            updateExplorerView('POST', url, res.status, json, roundTrip);

            let toastMessage = t('toast_cache_cleared', {}, 'Cache berhasil dibersihkan.');
            if (Array.isArray(json.cleared_cities) && json.cleared_cities.length === 1) {
                toastMessage = t('toast_cache_cleared_single', { city: json.cleared_cities[0] }, json.message || toastMessage);
            } else if (Array.isArray(json.cleared_cities) && json.cleared_cities.length > 1) {
                toastMessage = t('toast_cache_cleared_all', { count: json.cleared_cities.length }, json.message || toastMessage);
            } else if (json.message && i18n.locale !== 'en') {
                toastMessage = json.message;
            }

            showToast(toastMessage);
            startTtlTimer(0, state.ttlTotal, false);
            refreshCityPillsStatus();
        } catch (err) {
            showToast(t('toast_cache_clear_error', { error: err.message }, `Gagal membersihkan cache: ${err.message}`));
        } finally {
            setLoading(false);
        }
    }

    async function runExplorerEndpoint(action) {
        el.explorerButtons.forEach((b) => b.classList.toggle('active', b.dataset.explorerAction === action));

        if (action === 'weather') {
            await fetchWeather();
            return;
        }

        if (action === 'clear') {
            await runClearCache();
            return;
        }

        if (action === 'cities') {
            setLoading(true);
            const url = config.endpoints.cities;
            const t0 = performance.now();
            try {
                const res = await fetch(url, { headers: { Accept: 'application/json' } });
                const json = await res.json();
                const roundTrip = (performance.now() - t0).toFixed(1);
                updateExplorerView('GET', url, res.status, json, roundTrip);
                showToast(t('toast_cities_done', { ms: roundTrip }, `GET /api/weather/cities selesai (${roundTrip} ms)`));
            } catch (err) {
                showToast(t('toast_cities_error', { error: err.message }, `Gagal memanggil /api/weather/cities: ${err.message}`));
            } finally {
                setLoading(false);
            }
        }
    }

    function selectCity(slug) {
        state.city = slug;
        if (el.citySelect) {
            el.citySelect.value = slug;
        }
        el.cityPills.querySelectorAll('.station-tab').forEach((tab) => {
            tab.classList.toggle('active', tab.dataset.cityPill === slug);
        });
        fetchWeather();
    }

    // Event bindings
    if (el.citySelect) {
        el.citySelect.addEventListener('change', (e) => selectCity(e.target.value));
    }

    if (el.cityPills) {
        el.cityPills.addEventListener('click', (e) => {
            const tab = e.target.closest('[data-city-pill]');
            if (tab) {
                selectCity(tab.dataset.cityPill);
            }
        });
    }

    el.daysButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            state.days = Number(btn.dataset.days);
            el.daysButtons.forEach((b) => b.classList.toggle('active', Number(b.dataset.days) === state.days));
            fetchWeather();
        });
    });

    if (el.btnFetchNormal) {
        el.btnFetchNormal.addEventListener('click', () => fetchWeather({ forceRefresh: false }));
    }

    if (el.btnForceRefresh) {
        el.btnForceRefresh.addEventListener('click', () => fetchWeather({ forceRefresh: true }));
    }

    if (el.btnClearCache) {
        el.btnClearCache.addEventListener('click', () => runClearCache());
    }

    if (el.btnSimulateDown) {
        el.btnSimulateDown.addEventListener('click', () => {
            state.simulateDown = !state.simulateDown;
            el.btnSimulateDown.classList.toggle('btn-outage-active', state.simulateDown);
            el.btnSimulateDown.classList.toggle('btn-outage', !state.simulateDown);
            el.simulateDownLabel.textContent = state.simulateDown
                ? t('btn_simulate_active', {}, 'API Down: AKTIF')
                : t('btn_simulate_idle', {}, 'Simulasi API Down');
            showToast(state.simulateDown
                ? t('toast_simulate_on', {}, 'Mode Simulasi API Down AKTIF — menguji graceful fallback...')
                : t('toast_simulate_off', {}, 'Simulasi API Down dimatikan — kembali normal.'));
            fetchWeather();
        });
    }

    el.secondaryTabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            state.secondaryChartTab = tab.dataset.chartTab;
            el.secondaryTabs.forEach((t) => t.classList.toggle('active', t.dataset.chartTab === state.secondaryChartTab));
            if (state.lastWeatherResponse && state.lastWeatherResponse.data) {
                renderSecondaryChart(state.lastWeatherResponse.data);
            }
        });
    });

    el.explorerButtons.forEach((btn) => {
        btn.addEventListener('click', () => runExplorerEndpoint(btn.dataset.explorerAction));
    });

    if (el.btnCopyJson) {
        el.btnCopyJson.addEventListener('click', async () => {
            if (!state.lastExplorerJson) {
                return;
            }
            try {
                await navigator.clipboard.writeText(JSON.stringify(state.lastExplorerJson, null, 2));
                showToast(t('toast_json_copied', {}, 'Response JSON disalin ke clipboard.'));
            } catch {
                showToast(t('toast_json_copy_error', {}, 'Gagal menyalin JSON.'));
            }
        });
    }

    if (el.btnCopyCurl) {
        el.btnCopyCurl.addEventListener('click', async () => {
            const fullUrl = new URL(state.lastExplorerUrl, window.location.origin).toString();
            const curlCmd = state.lastExplorerMethod === 'POST'
                ? `curl -X POST "${fullUrl}" -H "Accept: application/json"`
                : `curl -X GET "${fullUrl}" -H "Accept: application/json"`;
            try {
                await navigator.clipboard.writeText(curlCmd);
                showToast(t('toast_curl_copied', {}, 'Perintah cURL disalin ke clipboard.'));
            } catch {
                showToast(t('toast_curl_copy_error', {}, 'Gagal menyalin cURL.'));
            }
        });
    }

    // Initial load
    fetchWeather();
})();
