<?php

namespace App\Services\Widget;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class BrowserLocationResolver
{
    /**
     * @return array{city: string, state: ?string}|null
     */
    public function reverse(float $latitude, float $longitude): ?array
    {
        try {
            $response = Http::timeout(5)
                ->withHeaders([
                    'Accept' => 'application/json',
                    'User-Agent' => (string) config('widget.geocoding.user_agent', 'AI-Counsellor-Widget/1.0'),
                ])
                ->get('https://nominatim.openstreetmap.org/reverse', [
                    'format' => 'jsonv2',
                    'lat' => $latitude,
                    'lon' => $longitude,
                    'zoom' => 10,
                    'addressdetails' => 1,
                ]);

            if (! $response->successful()) {
                return null;
            }

            $address = $response->json('address');

            if (! is_array($address)) {
                return null;
            }

            $city = $address['city']
                ?? $address['town']
                ?? $address['village']
                ?? $address['municipality']
                ?? $address['suburb']
                ?? $address['county']
                ?? $address['state_district']
                ?? null;

            $state = $address['state'] ?? null;

            if (! is_string($city) || trim($city) === '') {
                return null;
            }

            return [
                'city' => trim($city),
                'state' => is_string($state) && trim($state) !== '' ? trim($state) : null,
            ];
        } catch (\Throwable $exception) {
            Log::warning('Browser location reverse geocode failed', [
                'latitude' => $latitude,
                'longitude' => $longitude,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
