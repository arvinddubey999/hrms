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

    public static function applicableGeofencesForUser(?User $user, $geofences = null)
    {
        $geofences = $geofences ?? CompanyGeofence::where('status', 'active')->get();
        if (!$user) {
            return $geofences;
        }

        if ($user->isSuperAdmin() || $user->isAdmin()) {
            return $geofences->filter(fn ($fence) => $fence->appliesToUser($user))->values();
        }

        // If any active geofence explicitly lists this employee in assigned_employees,
        // restrict exclusively to those explicit geofences so broad company defaults do not override.
        $explicitEmployeeFences = $geofences->filter(function ($fence) use ($user) {
            if (empty($fence->assigned_employees)) {
                return false;
            }
            $empIds = array_map('strval', $fence->assigned_employees);
            return in_array((string) $user->id, $empIds, true);
        })->values();

        if ($explicitEmployeeFences->isNotEmpty()) {
            return $explicitEmployeeFences;
        }

        return $geofences->filter(fn ($fence) => $fence->appliesToUser($user))->values();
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

        // 2. Check active company multi-geofences strictly within configured Geofence Radius (meters)
        $geofences = CompanyGeofence::where('status', 'active')->get();
        $applicableFences = self::applicableGeofencesForUser($user, $geofences);

        if ($applicableFences->isNotEmpty()) {
            foreach ($applicableFences as $fence) {
                $m = self::distanceMeters($lat, $lng, (float) $fence->latitude, (float) $fence->longitude);
                $allowedRadius = max((float) ($fence->radius ?: 100), 5.0);
                if ($m <= $allowedRadius) {
                    return true;
                }
            }
        }

        // 3. Global Web Settings office location applies when:
        //    - No active company/branch geofences apply to the user, OR
        //    - User is Admin / Super Admin (who can punch at Web Settings Office OR their company geofences)
        $setting ??= Setting::current();
        $isAdminUser = $user && ($user->isAdmin() || $user->isSuperAdmin());
        if (($applicableFences->isEmpty() || $isAdminUser) && $setting && $setting->office_lat && $setting->office_lng) {
            $meters = self::distanceMeters($lat, $lng, (float) $setting->office_lat, (float) $setting->office_lng);
            $allowedRadius = max((float) ($setting->geofence_radius_m ?: 100), 5.0);
            if ($meters <= $allowedRadius) {
                return true;
            }
            if (!$isAdminUser) {
                return false;
            }
        }

        if ($applicableFences->isNotEmpty()) {
            return false;
        }

        // If other geofences exist in system and none applied, reject; otherwise allow when unconfigured
        if ($geofences->isNotEmpty()) {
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

        // 3. External Reverse Geocode with tight coordinate caching (~1.1m precision)
        $cacheKey = 'rev_geo_v3_' . round($lat, 5) . '_' . round($lng, 5);
        $resolveFn = function () use ($lat, $lng) {
            $googleKey = config('services.google.maps_api_key') ?: env('GOOGLE_MAPS_API_KEY') ?: env('GOOGLE_MAP_KEY');

            // A. Google Places API (New) Nearby Search + Google Reverse Geocoding API
            if (!empty($googleKey)) {
                $googleResolved = self::reverseGeocodeWithGoogle($lat, $lng, $googleKey);
                if (!empty($googleResolved)) {
                    return Str::limit($googleResolved, 140);
                }
            }

            // B. ArcGIS World Geocoder Reverse (accurate building/point address when Google API is unavailable)
            try {
                $arcUrl = "https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/reverseGeocode?location={$lng},{$lat}&featureTypes=PointAddress,BuildingName,POI,StreetAddress&outSR=4326&f=json";
                $arcJson = self::fetchJson($arcUrl);
                $addr = $arcJson['address'] ?? null;
                if (is_array($addr) && !empty($addr['Match_addr'])) {
                    $candidate = trim((string) ($addr['LongLabel'] ?? $addr['Match_addr']));
                    $placeName = trim((string) ($addr['PlaceName'] ?? ''));
                    if ($placeName !== '' && !self::isRoadOrFlyoverName($placeName) && stripos($candidate, $placeName) === false) {
                        $candidate = "{$placeName}, {$candidate}";
                    }
                    if (!self::isRoadOrFlyoverName(Str::before($candidate, ','))) {
                        return Str::limit($candidate, 140);
                    }
                }
            } catch (\Throwable $e) {}

            // C. Photon Reverse Geocoder (avoid flyover/highway as primary building name)
            try {
                $pUrl = "https://photon.komoot.io/reverse?lat={$lat}&lon={$lng}";
                $pJson = self::fetchJson($pUrl);
                $feat = $pJson['features'][0]['properties'] ?? null;
                if ($feat) {
                    $city = $feat['city'] ?? $feat['town'] ?? $feat['village'] ?? $feat['county'] ?? null;
                    $rawName = trim((string) ($feat['name'] ?? ''));
                    $nameOrHouse = ($rawName !== '' && !self::isRoadOrFlyoverName($rawName)) ? $rawName : null;
                    $street = trim((string) ($feat['street'] ?? ''));
                    $houseNo = trim((string) ($feat['housenumber'] ?? ''));
                    $streetFull = trim(($houseNo ? "{$houseNo} " : '') . $street) ?: null;
                    $locality = $feat['locality'] ?? $feat['district'] ?? $feat['suburb'] ?? null;
                    $pParts = array_filter([
                        $nameOrHouse,
                        $streetFull,
                        $locality,
                        $city,
                        $feat['state'] ?? null,
                        $feat['postcode'] ?? null,
                        'India',
                    ]);
                    if (!empty($nameOrHouse) || !empty($streetFull)) {
                        return Str::limit(implode(', ', array_unique($pParts)), 140);
                    }
                }
            } catch (\Throwable $e) {}

            // D. Nominatim OpenStreetMap Reverse Geocoder
            try {
                $url = "https://nominatim.openstreetmap.org/reverse?format=json&lat={$lat}&lon={$lng}&zoom=18&addressdetails=1";
                $json = self::fetchJson($url);
                if ($json) {
                    $addr = $json['address'] ?? [];
                    $building = $addr['building'] ?? $addr['office'] ?? $addr['shop'] ?? $addr['commercial'] ?? $addr['industrial'] ?? $addr['residential'] ?? $addr['amenity'] ?? null;
                    $houseNo = $addr['house_number'] ?? null;
                    $road = $addr['road'] ?? $addr['pedestrian'] ?? null;
                    if ($building && self::isRoadOrFlyoverName((string) $building)) {
                        $building = null;
                    }
                    $specificParts = array_filter([
                        $building,
                        trim(($houseNo ? "{$houseNo}, " : '') . ($road ?? '')) ?: null,
                        $addr['suburb'] ?? $addr['neighbourhood'] ?? null,
                        $addr['city_district'] ?? $addr['district'] ?? null,
                        $addr['city'] ?? $addr['town'] ?? $addr['village'] ?? null,
                        $addr['state'] ?? null,
                        $addr['postcode'] ?? null,
                        'India',
                    ]);
                    if (!empty($specificParts)) {
                        return Str::limit(implode(', ', array_unique($specificParts)), 140);
                    }
                    if (!empty($json['display_name'])) {
                        return Str::limit($json['display_name'], 140);
                    }
                }
            } catch (\Throwable $e) {}

            // E. BigDataCloud Reverse Geocoding (area + city fallback)
            try {
                $bdcUrl = "https://api.bigdatacloud.net/data/reverse-geocode-client?latitude={$lat}&longitude={$lng}&localityLanguage=en";
                $bdcJson = self::fetchJson($bdcUrl);
                if ($bdcJson) {
                    $locality = $bdcJson['locality'] ?? null;
                    $city = $bdcJson['city'] ?? $locality;
                    $state = $bdcJson['principalSubdivision'] ?? null;
                    $bdcParts = array_filter([$locality, $city, $state, 'India']);
                    if (!empty($bdcParts)) {
                        return Str::limit(implode(', ', array_unique($bdcParts)), 140);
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
                'baseScore' => 5000,
            ];
            return $results;
        }

        $cacheKey = 'place_search_v2_' . md5(strtolower($q));
        try {
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        } catch (\Throwable $e) {}

        // 1. Google Places API (New) Text Search (matches Google Maps auto-suggestions cleanly)
        $googleKey = config('services.google.maps_api_key') ?: env('GOOGLE_MAPS_API_KEY') ?: env('GOOGLE_MAP_KEY');
        if (!empty($googleKey)) {
            try {
                $gNew = self::postJson(
                    'https://places.googleapis.com/v1/places:searchText',
                    [
                        'textQuery' => $q,
                        'regionCode' => 'IN',
                        'maxResultCount' => 8,
                    ],
                    [
                        'Content-Type: application/json',
                        "X-Goog-Api-Key: {$googleKey}",
                        'X-Goog-FieldMask: places.id,places.displayName,places.formattedAddress,places.location',
                    ]
                );
                foreach ($gNew['places'] ?? [] as $item) {
                    $gLat = $item['location']['latitude'] ?? null;
                    $gLng = $item['location']['longitude'] ?? null;
                    $title = $item['displayName']['text'] ?? null;
                    $addr = $item['formattedAddress'] ?? '';
                    if ($gLat !== null && $gLng !== null) {
                        $results[] = [
                            'lat' => number_format((float)$gLat, 6, '.', ''),
                            'lon' => number_format((float)$gLng, 6, '.', ''),
                            'title' => $title ?: (Str::before($addr, ',') ?: $q),
                            'label' => $addr,
                            'source' => 'google',
                            'baseScore' => 2500,
                        ];
                    }
                }
                if (!empty($results)) {
                    try {
                        Cache::put($cacheKey, $results, 3600);
                    } catch (\Throwable $e) {}
                    return $results;
                }
            } catch (\Throwable $e) {}

            // Legacy Places Text Search fallback if enabled on key
            try {
                $gUrl = 'https://maps.googleapis.com/maps/api/place/textsearch/json?query=' . urlencode($q) . '&region=in&key=' . urlencode($googleKey);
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
                            'baseScore' => 2400,
                        ];
                    }
                }
                if (!empty($results)) {
                    try {
                        Cache::put($cacheKey, $results, 3600);
                    } catch (\Throwable $e) {}
                    return $results;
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

        // 2. ArcGIS World Geocoder single-request candidate search (fast, avoids 6-12 serial round-trips)
        foreach ($queriesToTry as $tryIdx => $tryQ) {
            if ($tryIdx > 0 && count($results) >= 2) {
                break;
            }
            try {
                $fUrl = 'https://geocode.arcgis.com/arcgis/rest/services/World/GeocodeServer/findAddressCandidates?SingleLine=' . urlencode($tryQ) . '&location=72.8311,21.1702&countryCode=IND&maxLocations=8&outFields=PlaceName,Place_addr,Type&f=json';
                $fJson = self::fetchJson($fUrl, 3);
                foreach ($fJson['candidates'] ?? [] as $cand) {
                    if (!isset($cand['location']['y'], $cand['location']['x'])) {
                        continue;
                    }
                    $attrs = $cand['attributes'] ?? [];
                    $fullAddr = trim((string) ($attrs['Place_addr'] ?? $cand['address'] ?? $tryQ));
                    $title = trim((string) ($attrs['PlaceName'] ?? '')) ?: (trim(Str::before($cand['address'] ?? $fullAddr, ',')) ?: $tryQ);
                    $label = $fullAddr ?: ($cand['address'] ?? $title);
                    $results[] = [
                        'lat' => number_format((float)$cand['location']['y'], 6, '.', ''),
                        'lon' => number_format((float)$cand['location']['x'], 6, '.', ''),
                        'title' => $title,
                        'label' => $label,
                        'source' => 'arcgis',
                        'isSuratVerified' => stripos($label, 'surat') !== false,
                        'baseScore' => 1100,
                    ];
                }
            } catch (\Throwable $e) {}
        }

        // 3. Photon Komoot fallback only if fewer than 3 matches found
        if (count($results) < 3) {
            foreach ($queriesToTry as $tryIdx => $tryQ) {
                if (count($results) >= 3) {
                    break;
                }
                if ($tryIdx > 0 && !empty($results)) {
                    break;
                }
                try {
                    $pUrl = 'https://photon.komoot.io/api/?q=' . urlencode($tryQ) . '&lat=21.1702&lon=72.8311&limit=6';
                    $pJson = self::fetchJson($pUrl, 3);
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
        }

        // 4. OpenStreetMap Nominatim fallback only if fewer than 3 matches found
        if (count($results) < 3) {
            try {
                $nUrl = 'https://nominatim.openstreetmap.org/search?format=json&countrycodes=in&viewbox=72.65,21.05,73.05,21.35&bounded=0&q=' . urlencode($q) . '&limit=6&addressdetails=1';
                $nJson = self::fetchJson($nUrl, 3);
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
        }

        if (!empty($results)) {
            try {
                Cache::put($cacheKey, $results, 3600);
            } catch (\Throwable $e) {}
        }

        return $results;
    }

    /**
     * Resolve exact building / office / factory / shop or street address using
     * Google Places API (New) Nearby Search + Google Reverse Geocoding API.
     */
    protected static function reverseGeocodeWithGoogle(float $lat, float $lng, string $apiKey): ?string
    {
        $nearestPlaceTitle = null;
        $nearestPlaceAddress = null;
        $nearestDist = 9999.0;

        // 1. Google Places API (New) Nearby Search within 30m sorted by DISTANCE
        try {
            $nearby = self::postJson(
                'https://places.googleapis.com/v1/places:searchNearby',
                [
                    'maxResultCount' => 8,
                    'rankPreference' => 'DISTANCE',
                    'locationRestriction' => [
                        'circle' => [
                            'center' => ['latitude' => $lat, 'longitude' => $lng],
                            'radius' => 30.0,
                        ],
                    ],
                ],
                [
                    'Content-Type: application/json',
                    "X-Goog-Api-Key: {$apiKey}",
                    'X-Goog-FieldMask: places.id,places.displayName,places.formattedAddress,places.shortFormattedAddress,places.types,places.location',
                ]
            );

            $excludedTypes = ['route', 'street_address', 'intersection', 'locality', 'political', 'sublocality', 'administrative_area_level_1', 'administrative_area_level_2', 'country'];
            foreach ($nearby['places'] ?? [] as $place) {
                $pLat = $place['location']['latitude'] ?? null;
                $pLng = $place['location']['longitude'] ?? null;
                $pName = trim((string) ($place['displayName']['text'] ?? ''));
                if ($pLat === null || $pLng === null || $pName === '') {
                    continue;
                }
                if (self::isRoadOrFlyoverName($pName)) {
                    continue;
                }
                $types = $place['types'] ?? [];
                if (!empty($types) && empty(array_diff($types, $excludedTypes))) {
                    continue;
                }
                $dist = self::distanceMeters($lat, $lng, (float) $pLat, (float) $pLng);
                if ($dist <= 25.0 && $dist < $nearestDist) {
                    $nearestDist = $dist;
                    $nearestPlaceTitle = $pName;
                    $nearestPlaceAddress = $place['shortFormattedAddress'] ?? ($place['formattedAddress'] ?? null);
                }
            }
        } catch (\Throwable $e) {}

        // 2. Google Reverse Geocoding API (prefer premise/street_address over plus_code/flyover route)
        $bestFormattedAddress = null;
        try {
            $gUrl = "https://maps.googleapis.com/maps/api/geocode/json?latlng={$lat},{$lng}&key=" . urlencode($apiKey);
            $gJson = self::fetchJson($gUrl);
            if (($gJson['status'] ?? '') === 'OK' && !empty($gJson['results'])) {
                $preferredTypes = ['street_address', 'premise', 'subpremise', 'establishment', 'point_of_interest'];
                foreach ($gJson['results'] as $res) {
                    $types = $res['types'] ?? [];
                    $formatted = trim((string) ($res['formatted_address'] ?? ''));
                    if ($formatted === '' || empty(array_intersect($types, $preferredTypes))) {
                        continue;
                    }
                    if (!self::isRoadOrFlyoverName(Str::before($formatted, ','))) {
                        $bestFormattedAddress = $formatted;
                        break;
                    }
                }
                if (!$bestFormattedAddress) {
                    foreach ($gJson['results'] as $res) {
                        $types = $res['types'] ?? [];
                        $formatted = trim((string) ($res['formatted_address'] ?? ''));
                        if ($formatted === '') {
                            continue;
                        }
                        if (in_array('route', $types, true) || in_array('plus_code', $types, true)) {
                            if (self::isRoadOrFlyoverName(Str::before($formatted, ','))) {
                                continue;
                            }
                        }
                        $bestFormattedAddress = $formatted;
                        break;
                    }
                }
                if (!$bestFormattedAddress && !empty($gJson['results'][0]['formatted_address'])) {
                    $bestFormattedAddress = trim((string) $gJson['results'][0]['formatted_address']);
                }
            }
        } catch (\Throwable $e) {}

        if ($nearestPlaceTitle) {
            $baseAddr = $bestFormattedAddress ?: $nearestPlaceAddress;
            if ($baseAddr && stripos($baseAddr, $nearestPlaceTitle) === false) {
                return "{$nearestPlaceTitle}, {$baseAddr}";
            }
            return $baseAddr ?: $nearestPlaceTitle;
        }

        return $bestFormattedAddress ?: $nearestPlaceAddress;
    }

    /**
     * Filter out unrelated flyover, highway, bridge, expressway, or generic bypass names.
     */
    protected static function isRoadOrFlyoverName(string $name): bool
    {
        return (bool) preg_match('/\b(flyover|fly\s*over|highway|expressway|overpass|underpass|bridge|bypass|ring\s*road|nh[-\s]?\d+|sh[-\s]?\d+|main\s*road)\b/i', $name);
    }

    protected static function postJson(string $url, array $payload, array $headers = []): ?array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
            if (!empty($headers)) {
                curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            }
            curl_setopt($ch, CURLOPT_USERAGENT, 'TulsiHRMS/1.0 (admin@tulsifabindia.com)');
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
            $raw = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($raw && $httpCode >= 200 && $httpCode < 300) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    return $decoded;
                }
            }
        }
        return null;
    }

    protected static function fetchJson(string $url, int $timeout = 4): ?array
    {
        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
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
