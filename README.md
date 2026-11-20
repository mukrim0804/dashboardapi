# Nusantara Weather API — Dashboard Public API Cuaca & Iklim Kota Indonesia

Project standalone berbasis **Laravel** yang mendemonstrasikan integrasi **Public REST API** secara production-minded: pemisahan **Service Layer**, normalisasi payload JSON, **Laravel Cache dengan TTL**, **Graceful Fallback** saat upstream API down, visualisasi interaktif **Chart.js**, serta **Internal REST API Explorer**.

Dirancang sebagai project & repository GitHub terpisah untuk didemokan pada portofolio **Mukrim**.

---

## Fitur Utama

- **Service Layer Terpisah (`OpenMeteoService` & `WeatherCodeMapper`)**
  - Konsumsi langsung [Open-Meteo Public API](https://open-meteo.com/) (100% gratis, tanpa API key) menggunakan Laravel HTTP Client dengan timeout & retry policy.
  - Normalisasi struktur JSON mentah menjadi skema konsisten (`city`, `current`, `summary`, `daily`, `hourly_next_24h`, dan `meta`).
  - Pemetaan kode cuaca WMO ke deskripsi Bahasa Indonesia, arah angin kompas, serta metadata ikon & kategori.
- **Caching dengan TTL & Telemetry Real-Time**
  - Menggunakan **Laravel Cache** (default TTL **5 menit / 300 detik**, dapat dikonfigurasi via `WEATHER_CACHE_TTL`).
  - Setiap response API & kartu metrik UI menampilkan:
    - Status sumber data: `CACHE HIT`, `LIVE FETCH`, `STALE FALLBACK`, atau `EMERGENCY FALLBACK`
    - Response time server (`ms`) + HTTP headers `X-Weather-Cache-Status` dan `X-Response-Time-Ms`
    - Hitung mundur sisa Cache TTL secara live
    - Timestamp terakhir data di-fetch
- **Graceful Fallback + Tombol "Simulasi API Down"**
  - Menyimpan *stale backup cache* terpisah (TTL 24 jam). Ketika upstream Open-Meteo mengalami timeout/error 5xx, sistem otomatis menyajikan `STALE FALLBACK` (atau `EMERGENCY FALLBACK` jika belum pernah di-cache) sehingga aplikasi tetap merespons HTTP 200 tanpa crash.
  - Dilengkapi tombol **Simulasi API Down** (`?simulate_down=1`) di dashboard agar mudah didemokan dalam 1 klik.
- **Grafik Interaktif Chart.js & Filter Dinamis**
  - Dukungan **8 kota Indonesia**: Makassar, Gowa, Jakarta, Surabaya, Bandung, Denpasar, Yogyakarta, dan Medan.
  - Filter rentang prakiraan **3 / 5 / 7 hari**.
  - Grafik tren suhu min/max harian, combo chart curah hujan & peluang hujan, serta tab kelembapan & suhu 24 jam ke depan.
- **Internal REST API Explorer**
  - Panel langsung di dashboard untuk mencoba endpoint JSON internal, melihat HTTP status & latensi, serta menyalin response JSON atau perintah `cURL`.

---

## Arsitektur Alur Request

```text
Browser / Client
       │
       ▼
WeatherController (/api/weather) + WeatherQueryRequest (Validation)
       │
       ▼
OpenMeteoService
  ├── [Fresh Cache Valid & !refresh & !simulate_down] ──► Return CACHE HIT (~1-3 ms)
  └── [Cache Miss / Force Refresh]
         ├── Call Open-Meteo API (timeout 6s, retry 2x)
         │     ├── Success ──► Normalize JSON ──► Save Fresh (5m) & Stale (24h) ──► Return LIVE FETCH
         │     └── Error / simulate_down=1
         │           ├── Stale Cache Ada ──► Return STALE FALLBACK (HTTP 200)
         │           └── Belum Ada Cache ──► Return EMERGENCY FALLBACK (HTTP 200)
```

---

## Endpoint REST API Internal

| Method | Endpoint | Query / Body | Deskripsi |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/weather` | `?city=makassar&days=7&refresh=0&simulate_down=0` | Data cuaca real-time, prakiraan 3/5/7 hari, hourly 24 jam, dan metrik cache/fallback |
| `GET` | `/api/weather/cities` | — | Daftar 8 kota Indonesia beserta koordinat dan status cache masing-masing kota |
| `POST` | `/api/weather/cache/clear` | `{"city": "makassar"}` *(opsional)* | Menghapus fresh cache untuk 1 kota tertentu atau seluruh kota sekaligus |

### Contoh Response `GET /api/weather?city=makassar&days=3`

```json
{
  "success": true,
  "data": {
    "city": {
      "slug": "makassar",
      "name": "Makassar",
      "province": "Sulawesi Selatan",
      "timezone": "Asia/Makassar",
      "tz_abbr": "WITA",
      "latitude": -5.1477,
      "longitude": 119.4327
    },
    "current": {
      "temperature_c": 31.4,
      "feels_like_c": 33.5,
      "humidity_pct": 76,
      "wind_speed_kmh": 12.6,
      "wind_direction_label": "TG",
      "weather_label": "Berawan Sebagian"
    },
    "summary": {
      "days_requested": 3,
      "avg_temp_max_c": 33.0,
      "avg_temp_min_c": 25.4,
      "total_precipitation_mm": 9.0
    },
    "daily": [ "..." ],
    "hourly_next_24h": [ "..." ]
  },
  "meta": {
    "cache_status": "CACHE HIT",
    "is_cache_hit": true,
    "is_fallback": false,
    "simulated_outage": false,
    "ttl_seconds": 300,
    "ttl_remaining_seconds": 284,
    "fetched_at_display": "20 Nov 2026, 17:45:10 WITA",
    "response_time_ms": 1.42
  }
}
```

---

## Cara Instalasi & Menjalankan Lokal

### Prasyarat
- PHP 8.3+
- Composer
- SQLite extension aktif (default menggunakan SQLite sehingga tidak perlu setup MySQL/Redis manual)

### Langkah Setup

```bash
git clone https://github.com/mukrim0804/dashboardapi.git
cd dashboardapi

composer install
cp .env.example .env
php artisan key:generate

# Buat file SQLite & jalankan migrasi tabel cache
php -r "file_exists('database/database.sqlite') || touch('database/database.sqlite');"
php artisan migrate
```

### Menjalankan Server

```bash
php artisan serve --port=8001
```

Buka di browser: `http://127.0.0.1:8001`

*(Port `8001` direkomendasikan agar dapat berjalan berdampingan dengan web portofolio utama di port `8000`.)*

---

## Panduan Demo Singkat (Untuk Recruiter)

1. **Uji `LIVE FETCH` vs `CACHE HIT`**:
   - Buka dashboard → request pertama menampilkan badge **`LIVE FETCH`** (~200–600 ms).
   - Klik tombol **Ambil Data** lagi → status berubah menjadi **`CACHE HIT`** (~1–5 ms) dengan timer TTL berjalan mundur.
2. **Uji `Force Refresh` & `Clear Cache`**:
   - Klik **Force Refresh** untuk melewati cache dan menarik data terbaru dari Open-Meteo.
   - Klik **Clear Cache** untuk mengosongkan cache dan melihat indikator titik hijau pada daftar kota kembali netral.
3. **Uji Graceful Fallback (`Simulasi API Down`)**:
   - Klik tombol **Simulasi API Down** → sistem mensimulasikan kegagalan upstream API, menampilkan banner peringatan, badge **`STALE FALLBACK`** (atau **`EMERGENCY FALLBACK`**), dan grafik tetap tampil normal tanpa error 500.
4. **Uji Endpoint JSON di REST API Explorer**:
   - Gulir ke bagian **Internal REST API Explorer**, klik `/api/weather`, `/api/weather/cities`, dan `/api/weather/cache/clear`, atau salin perintah `cURL`.

---

## Menjalankan Automated Test

Seluruh feature test menggunakan `Http::fake()` sehingga berjalan cepat, deterministik, dan tanpa bergantung koneksi internet:

```bash
php artisan test
```

Cakupan test meliputi:
- Render halaman dashboard beserta seluruh kontrol & kota
- Endpoint daftar kota & metadata cache (`/api/weather/cities`)
- Alur `LIVE FETCH` → `CACHE HIT` (verifikasi upstream hanya dipanggil 1 kali)
- `Force Refresh` (`?refresh=1`) & `Clear Cache` (`POST /api/weather/cache/clear`)
- Graceful fallback (`STALE FALLBACK` saat upstream 503 & `EMERGENCY FALLBACK` saat mode `simulate_down=1`)
- Validasi parameter `city` dan `days` (HTTP 422)

---

## Tech Stack

- **Backend**: Laravel 13, PHP 8.3, Laravel HTTP Client, Laravel Cache (TTL)
- **Frontend**: Blade Templates, Editorial Climate Observatory CSS (Warm Paper, Deep Maritime Teal & Thermal Ochre + IBM Plex Sans/Mono), Vanilla JS, Chart.js 4
- **Public API**: Open-Meteo Forecast API
- **Testing**: PHPUnit 12 Feature Tests
