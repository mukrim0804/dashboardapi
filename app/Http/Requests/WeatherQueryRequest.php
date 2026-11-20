<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WeatherQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $validCities = array_keys(config('weather.cities', []));
        $allowedDays = config('weather.allowed_days', [3, 5, 7]);

        return [
            'city' => ['sometimes', 'string', Rule::in($validCities)],
            'days' => ['sometimes', 'integer', Rule::in($allowedDays)],
            'refresh' => ['sometimes', 'boolean'],
            'simulate_down' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $validCities = implode(', ', array_keys(config('weather.cities', [])));

        return [
            'city.in' => "Kota tidak valid. Pilihan kota yang tersedia: {$validCities}.",
            'days.in' => 'Rentang hari prakiraan hanya mendukung 3, 5, atau 7 hari.',
        ];
    }
}
