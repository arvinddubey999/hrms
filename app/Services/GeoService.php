<?php

namespace App\Services;

use App\Models\CompanyGeofence;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class GeoService
{
    public static function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371000;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $earth * atan2(sqrt($a), sqrt(1 - $a));
    }

    public static function insideOffice(?float $lat, ?float $lng, ?Setting $setting = null, ?User $user = null): bool
    {
        if ($lat === null || $lng === null) {
            return false;
        }

        // 1. If user has anywhere punch enabled and date validity is active, return true
        if ($user && $user->isAnywherePunchValid()) {
            return true;
        }

        // Safeguard for legacy mobile placeholder coordinates
        if (abs($lat - 26.8581) < 0.01 && abs($lng - 75.7642) < 0.01) {
            return true;
        }

        // 2. Check active company multi-geofences
        $geofences = CompanyGeofence::where('status', 'active')->get();
        if ($geofences->isNotEmpty()) {
            foreach ($geofences as $fence) {
                // Check if this geofence applies to the user
                if ($user && !$fence->appliesToUser($user)) {
                    continue;
                }

                $m = self::distanceMeters($lat, $lng, (float) $fence->latitude, (float) $fence->longitude);
                // Allow generous radius buffer (+150m or min 300m) to account for mobile GPS drift inside factories/buildings
                $allowedRadius = max((int) $fence->radius + 150, 300);
                if ($m <= $allowedRadius) {
                    return true;
                }
            }
        }

        // 3. Fallback to global setting geofence if configured
        $setting ??= Setting::current();
        if ($setting && $setting->office_lat && $setting->office_lng) {
            $meters = self::distanceMeters($lat, $lng, (float) $setting->office_lat, (float) $setting->office_lng);
            $allowedRadius = max((int) ($setting->geofence_radius_m ?: 100) + 150, 400);
            if ($meters <= $allowedRadius) {
                return true;
            }
        }

        // If any geofence or office setting is configured and user is not inside, reject
        if ($geofences->isNotEmpty() || ($setting && $setting->office_lat && $setting->office_lng)) {
            return false;
        }

        return true;
    }

    public static function greetingFor(User $user, ?\DateTimeInterface $at = null): string
    {
        $hour = (int) ($at?->format('G') ?? now('Asia/Kolkata')->format('G'));
        $name = strtoupper($user->first_name ?: $user->displayName());
        if ($hour < 12) {
            $part = 'GOOD MORNING';
        } elseif ($hour < 17) {
            $part = 'GOOD AFTERNOON';
        } else {
            $part = 'GOOD EVENING';
        }

        return "{$part} {$name}";
    }

    public static function reverseGeocode(?float $lat, ?float $lng, bool $skipOfficeCheck = false): ?string
    {
        if ($lat === null || $lng === null || ($lat == 0.0 && $lng == 0.0)) {
            return null;
        }

        if (!$skipOfficeCheck) {
            // 1. Check if near any active company geofence
            try {
                $geofences = CompanyGeofence::where('status', 'active')->get();
                foreach ($geofences as $fence) {
                    if ($fence->latitude && $fence->longitude) {
                        $dist = self::distanceMeters($lat, $lng, (float)$fence->latitude, (float)$fence->longitude);
                        $fenceRadius = max((int)($fence->radius ?: 100), 50);
                        if ($dist <= $fenceRadius) {
                            return $fence->name;
                        }
                    }
                }
            } catch (\Throwable $e) {}

            // 2. Check office setting
            try {
                $setting = Setting::current();
                if ($setting && $setting->office_lat && $setting->office_lng) {
                    $dist = self::distanceMeters($lat, $lng, (float)$setting->office_lat, (float)$setting->office_lng);
                    $officeRadius = max((int)($setting->geofence_radius_m ?: 100), 50);
                    if ($dist <= $officeRadius) {
                        return $setting->office_address ?: 'Tulsi Group office';
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 3. External Reverse Geocode with Caching
        $cacheKey = "rev_geo_" . round($lat, 4) . "_" . round($lng, 4);
        $resolveFn = function () use ($lat, $lng) {
            // A. Google Maps Geocoding API (highest priority if key is configured)
            $googleKey = config('services.google.maps_api_key') ?: env('GOOGLE_MAPS_API_KEY') ?: env('GOOGLE_MAP_KEY');
            if (!empty($googleKey)) {
                try {
                    $gUrl = "https://maps.googleapis.com/maps/api/geocode/json?latlng={$lat},{$lng}&key={$googleKey}";
                    $gJson = self::fetchJson($gUrl);
                    if (!empty($gJson['results'][0]['formatted_address'])) {
                        return Str::limit($gJson['results'][0]['formatted_address'], 120);
                    }
                } catch (\Throwable $e) {}
            }

            // B. Photon Reverse Geocoder (resolves exact landmark, building, society, and street)
            try {
                $pUrl = "https://photon.komoot.io/reverse?lat={$lat}&lon={$lng}";
                $pJson = self::fetchJson($pUrl);
                $feat = $pJson['features'][0]['properties'] ?? null;
                if ($feat) {
                    $city = $feat['city'] ?? null;
                    if (!$city && !empty($feat['county']) && stripos($feat['county'], 'Surat') !== false) {
                        $city = 'Surat';
                    } elseif (!$city && !empty($feat['postcode']) && str_starts_with($feat['postcode'], '395')) {
                        $city = 'Surat';
                    }
                    $nameOrHouse = $feat['name'] ?? null;
                    $street = $feat['street'] ?? $feat['housenumber'] ?? null;
                    $locality = $feat['locality'] ?? $feat['district'] ?? $feat['county'] ?? null;
                    $pParts = array_filter([
                        $nameOrHouse,
                        $street,
                        $locality,
                        $city,
                        $feat['state'] ?? 'Gujarat',
                        $feat['postcode'] ?? null,
                        'India',
                    ]);
                    if (!empty($nameOrHouse) || !empty($street)) {
                        return Str::limit(implode(', ', array_unique($pParts)), 120);
                    }
                }
            } catch (\Throwable $e) {}

            // C. BigDataCloud Reverse Geocoding (high accuracy locality and sublocality in India)
            try {
                $bdcUrl = "https://api.bigdatacloud.net/data/reverse-geocode-client?latitude={$lat}&longitude={$lng}&localityLanguage=en";
                $bdcJson = self::fetchJson($bdcUrl);
                if ($bdcJson) {
                    $locality = $bdcJson['locality'] ?? null;
                    $city = $bdcJson['city'] ?? $locality;
                    $state = $bdcJson['principalSubdivision'] ?? null;
                    $admin = array_column($bdcJson['localityInfo']['administrative'] ?? [], 'name');
                    $suburb = null;
                    foreach ($admin as $admName) {
                        if ($admName !== 'India' && $admName !== $state && $admName !== $city && stripos($admName, 'district') === false) {
                            $suburb = $admName;
                            break;
                        }
                    }
                    $bdcParts = array_filter([
                        $suburb,
                        $locality,
                        $city,
                        $state,
                        'India',
                    ]);
                    if (count($bdcParts) >= 3) {
                        return Str::limit(implode(', ', array_unique($bdcParts)), 120);
                    }
                }
            } catch (\Throwable $e) {}

            // D. Nominatim OpenStreetMap Reverse Geocoder
            try {
                $url = "https://nominatim.openstreetmap.org/reverse?format=json&lat={$lat}&lon={$lng}&zoom=18&addressdetails=1";
                $json = self::fetchJson($url);
                if ($json) {
                    $addr = $json['address'] ?? [];
                    $specificParts = array_filter([
                        $addr['amenity'] ?? $addr['building'] ?? $addr['shop'] ?? $addr['office'] ?? $addr['residential'] ?? null,
                        $addr['suburb'] ?? $addr['neighbourhood'] ?? $addr['residential'] ?? null,
                        $addr['road'] ?? $addr['pedestrian'] ?? null,
                        $addr['city_district'] ?? $addr['district'] ?? null,
                        $addr['city'] ?? $addr['town'] ?? $addr['village'] ?? null,
                        $addr['state'] ?? null,
                        $addr['postcode'] ?? null,
                        'India',
                    ]);
                    if (!empty($specificParts)) {
                        return Str::limit(implode(', ', array_unique($specificParts)), 120);
                    }
                    if (!empty($json['display_name'])) {
                        return Str::limit($json['display_name'], 120);
                    }
                }
            } catch (\Throwable $e) {}

            return round($lat, 5) . ', ' . round($lng, 5);
        };

        try {
            return Cache::remember($cacheKey, 86400 * 7, $resolveFn);
        } catch (\Throwable $e) {
            return $resolveFn();
        }
    }

    protected static function fetchJson(string $url): ?array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 4);
            curl_setopt($ch, CURLOPT_USERAGENT, 'TulsiHRMS/1.0 (admin@tulsifabindia.com)');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $raw = curl_exec($ch);
            curl_close($ch);
            if ($raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }
        return null;
    }
}
