<?php

namespace App\Services;

class WeatherCodeMapper
{
    /**
     * Map WMO weather interpretation code into Indonesian description and UI metadata.
     *
     * @return array{label: string, category: string, icon: string, tone: string}
     */
    public function describe(?int $code): array
    {
        return match ($code) {
            0 => ['label' => 'Cerah', 'category' => 'cerah', 'icon' => 'sun', 'tone' => 'amber'],
            1 => ['label' => 'Cerah Berawan', 'category' => 'cerah', 'icon' => 'sun-cloud', 'tone' => 'amber'],
            2 => ['label' => 'Berawan Sebagian', 'category' => 'berawan', 'icon' => 'cloud-sun', 'tone' => 'slate'],
            3 => ['label' => 'Berawan Tebal', 'category' => 'berawan', 'icon' => 'cloud', 'tone' => 'slate'],
            45, 48 => ['label' => 'Berkabut', 'category' => 'kabut', 'icon' => 'fog', 'tone' => 'slate'],
            51, 53, 55 => ['label' => 'Gerimis Ringan', 'category' => 'gerimis', 'icon' => 'drizzle', 'tone' => 'sky'],
            56, 57 => ['label' => 'Gerimis Dingin', 'category' => 'gerimis', 'icon' => 'drizzle', 'tone' => 'sky'],
            61 => ['label' => 'Hujan Ringan', 'category' => 'hujan', 'icon' => 'rain', 'tone' => 'indigo'],
            63 => ['label' => 'Hujan Sedang', 'category' => 'hujan', 'icon' => 'rain', 'tone' => 'indigo'],
            65 => ['label' => 'Hujan Lebat', 'category' => 'hujan', 'icon' => 'rain-heavy', 'tone' => 'indigo'],
            66, 67 => ['label' => 'Hujan Es Ringan', 'category' => 'hujan', 'icon' => 'rain', 'tone' => 'indigo'],
            80 => ['label' => 'Hujan Lokal Ringan', 'category' => 'hujan', 'icon' => 'rain', 'tone' => 'indigo'],
            81 => ['label' => 'Hujan Lokal Sedang', 'category' => 'hujan', 'icon' => 'rain', 'tone' => 'indigo'],
            82 => ['label' => 'Hujan Lokal Deras', 'category' => 'hujan', 'icon' => 'rain-heavy', 'tone' => 'indigo'],
            95 => ['label' => 'Badai Petir', 'category' => 'badai', 'icon' => 'storm', 'tone' => 'rose'],
            96, 99 => ['label' => 'Badai Petir & Hujan Es', 'category' => 'badai', 'icon' => 'storm', 'tone' => 'rose'],
            default => ['label' => 'Kondisi Tidak Diketahui', 'category' => 'berawan', 'icon' => 'cloud', 'tone' => 'slate'],
        };
    }

    /**
     * Convert wind direction degrees into Indonesian 8-point compass abbreviation.
     */
    public function windDirectionLabel(?float $degrees): string
    {
        if ($degrees === null) {
            return 'N/A';
        }

        $directions = ['U', 'TL', 'T', 'TG', 'S', 'BD', 'B', 'BL'];
        $index = (int) round((fmod($degrees, 360) / 45)) % 8;

        return $directions[$index < 0 ? $index + 8 : $index];
    }

    /**
     * Format an ISO date string into an Indonesian day name.
     */
    public function indonesianDayName(string $dateString): string
    {
        $map = [
            0 => 'Min',
            1 => 'Sen',
            2 => 'Sel',
            3 => 'Rab',
            4 => 'Kam',
            5 => 'Jum',
            6 => 'Sab',
        ];

        $timestamp = strtotime($dateString);
        if ($timestamp === false) {
            return $dateString;
        }

        return $map[(int) date('w', $timestamp)] ?? $dateString;
    }

    /**
     * Format an ISO date string into Indonesian short date (e.g. "20 Nov").
     */
    public function indonesianShortDate(string $dateString): string
    {
        $months = [
            1 => 'Jan',
            2 => 'Feb',
            3 => 'Mar',
            4 => 'Apr',
            5 => 'Mei',
            6 => 'Jun',
            7 => 'Jul',
            8 => 'Agu',
            9 => 'Sep',
            10 => 'Okt',
            11 => 'Nov',
            12 => 'Des',
        ];

        $timestamp = strtotime($dateString);
        if ($timestamp === false) {
            return $dateString;
        }

        $day = (int) date('j', $timestamp);
        $month = $months[(int) date('n', $timestamp)] ?? date('M', $timestamp);

        return "{$day} {$month}";
    }
}
