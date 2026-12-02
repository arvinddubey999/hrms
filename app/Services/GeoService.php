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

    /**
     * Search places/buildings/markets/societies across Google Places (if API key configured),
     * ArcGIS World Geocoder, Photon, and OpenStreetMap Nominatim with spelling-variant support.
     */
    public static function searchPlaces(string $query): array
    {
        $q = trim($query);
        if (strlen($q) < 2) {
            return [];
        }

        $results = [];

        // 0. Parse pasted Google Maps URL or raw coordinates (e.g. .../@21.1463055,72.7686142,... or "21.1463, 72.7686")
        if (preg_match('/@([-+]?\d+(?:\.\d+)?),([-+]?\d+(?:\.\d+)?)/', $q, $m)
            || preg_match('/[?&](?:q|ll|query)=([-+]?\d+(?:\.\d+)?),([-+]?\d+(?:\.\d+)?)/', $q, $m)
            || preg_match('/^\s*([-+]?\d+(?:\.\d+)?)\s*,\s*([-+]?\d+(?:\.\d+)?)\s*$/', $q, $m)) {
            $pLat = round((float)$m[1], 6);
            $pLng = round((float)$m[2], 6);
            $resolved = self::reverseGeocode($pLat, $pLng, true) ?: "Coordinates {$pLat}, {$pLng}";
            $results[] = [
                'lat' => number_format($pLat, 6, '.', ''),
                'lon' => number_format($pLng, 6, '.', ''),
                'title' => Str::before($resolved, ',') ?: 'Pinned Google Maps Location',
                'label' => $resolved,
                'source' => 'google_pin',
                'isSuratVerified' => stripos($resolved, 'surat') !== false,
                'baseScore' => 5000,
            ];
            return $results;
        }

        $cacheKey = 'place_search_v1_' . md5(strtolower($q));
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {}

        // 1. Google Places Text Search / Autocomplete (when GOOGLE_MAPS_API_KEY is configured)
        $googleKey = config('services.google.maps_api_key') ?: env('GOOGLE_MAPS_API_KEY') ?: env('GOOGLE_MAP_KEY');
        if (!empty($googleKey)) {
            try {
                $gQuery = stripos($q, 'india') === false ? $q . ', Surat, Gujarat, India' : $q;
                $gUrl = 'https://maps.googleapis.com/maps/api/place/textsearch/json?query=' . urlencode($gQuery) . '&location=21.1702,72.8311&radius=50000&key=' . urlencode($googleKey);
                $gJson = self::fetchJson($gUrl);
                foreach ($gJson['results'] ?? [] as $item) {
                    $gLat = $item['geometry']['location']['lat'] ?? null;
                    $gLng = $item['geometry']['location']['lng'] ?? null;
                    if ($gLat !== null && $gLng !== null) {
                        $addr = $item['formatted_address'] ?? '';
                        $results[] = [
                            'lat' => number_format((float)$gLat, 6, '.', ''),
                            'lon' => number_format((float)$gLng, 6, '.', ''),
                            'title' => $item['name'] ?? $q,
                            'label' => $addr,
                            'source' => 'google',
                            'isSuratVerified' => stripos($addr, 'surat') !== false,
                            'baseScore' => 1500,
                        ];
                    }
                }
            } catch (\Throwable $e) {}
        }

        // Build spelling variants for common Indian transliteration differences (e.g. excelencia <-> excellence)
        $queriesToTry = [$q];
        $variant = str_ireplace(['excelencia', 'excellencia', 'residency', 'complex'], ['excellence', 'excellence', 'residency', 'complex'], $q);
        if (strcasecmp($variant, $q) !== 0) {
            $queriesToTry[] = $variant;
        }
        $ciaVariant = preg_replace('/cia\b/i', 'ce', $q);
        if ($ciaVariant && strcasecmp($ciaVariant, $q) !== 0 && !in_array($ciaVariant, $queriesToTry, true)) {
            $queriesToTry[] = $ciaVariant;
        }

        // 2. ArcGIS World Geocoder (rich POI/apartment/market/society coverage in India without requiring an API key)
        foreach ($queriesToTry as $tryQ) {
            try {
                $sUrl = 'https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/suggest?text=' . urlencode($tryQ) . '&location=72.8311,21.1702&countryCode=IND&maxSuggestions=6&f=json';
                $sJson = self::fetchJson($sUrl);
                $suggestions = $sJson['suggestions'] ?? [];
                foreach (array_slice($suggestions, 0, 5) as $sug) {
                    if (empty($sug['magicKey']) || !empty($sug['isCollection'])) {
                        continue;
                    }
                    $fUrl = 'https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates?magicKey=' . urlencode($sug['magicKey']) . '&maxLocations=1&f=json';
                    $fJson = self::fetchJson($fUrl);
                    $cand = $fJson['candidates'][0] ?? null;
                    if ($cand && isset($cand['location']['y'], $cand['location']['x'])) {
                        $fullAddr = $sug['text'] ?? $cand['address'] ?? $tryQ;
                        $title = trim(Str::before($fullAddr, ',')) ?: $tryQ;
                        $results[] = [
                            'lat' => number_format((float)$cand['location']['y'], 6, '.', ''),
                            'lon' => number_format((float)$cand['location']['x'], 6, '.', ''),
                            'title' => $title,
                            'label' => $fullAddr,
                            'source' => 'arcgis',
                            'isSuratVerified' => stripos($fullAddr, 'surat') !== false,
                            'baseScore' => 1100,
                        ];
                    }
                }
            } catch (\Throwable $e) {}
        }

        // 3. Photon Komoot (OpenStreetMap POIs biased toward Surat, without corrupting non-Surat queries)
        foreach ($queriesToTry as $tryQ) {
            try {
                $pUrl = 'https://photon.komoot.io/api/?q=' . urlencode($tryQ) . '&lat=21.1702&lon=72.8311&limit=6';
                $pJson = self::fetchJson($pUrl);
                foreach ($pJson['features'] ?? [] as $f) {
                    $p = $f['properties'] ?? [];
                    $coords = $f['geometry']['coordinates'] ?? [];
                    if (count($coords) < 2) {
                        continue;
                    }
                    if (!empty($p['countrycode']) && strtoupper($p['countrycode']) !== 'IN') {
                        continue;
                    }
                    $parts = array_values(array_unique(array_filter([
                        $p['name'] ?? null,
                        $p['street'] ?? null,
                        $p['district'] ?? null,
                        $p['city'] ?? null,
                        $p['state'] ?? null,
                        $p['postcode'] ?? null,
                        'India',
                    ])));
                    $fullLabel = implode(', ', $parts);
                    $results[] = [
                        'lat' => number_format((float)$coords[1], 6, '.', ''),
                        'lon' => number_format((float)$coords[0], 6, '.', ''),
                        'title' => $p['name'] ?? $p['street'] ?? $tryQ,
                        'label' => $fullLabel,
                        'source' => 'photon',
                        'isSuratVerified' => stripos($fullLabel, 'surat') !== false,
                        'baseScore' => 950,
                    ];
                }
            } catch (\Throwable $e) {}
        }

        // 4. OpenStreetMap Nominatim (India)
        try {
            $nUrl = 'https://nominatim.openstreetmap.org/search?format=json&countrycodes=in&viewbox=72.65,21.05,73.05,21.35&bounded=0&q=' . urlencode($q) . '&limit=6&addressdetails=1';
            $nJson = self::fetchJson($nUrl);
            if (is_array($nJson)) {
                foreach ($nJson as $r) {
                    $disp = $r['display_name'] ?? '';
                    if (!$disp) continue;
                    $results[] = [
                        'lat' => number_format((float)$r['lat'], 6, '.', ''),
                        'lon' => number_format((float)$r['lon'], 6, '.', ''),
                        'title' => trim(Str::before($disp, ',')) ?: $disp,
                        'label' => $disp,
                        'source' => 'nominatim',
                        'isSuratVerified' => stripos($disp, 'surat') !== false,
                        'baseScore' => 850,
                    ];
                }
            }
        } catch (\Throwable $e) {}

        if (!empty($results)) {
            try {
                Cache::put($cacheKey, $results, 3600);
            } catch (\Throwable $e) {}
        }

        return $results;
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
