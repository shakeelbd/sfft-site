<?php
/**
 * api/lib/routes_api.php — server-side Google Routes API (computeRoutes) caller.
 *
 * PHP port of scripts/backfill_distances.py::call_routes_api +
 * parse_route_response. Mirrors that file EXACTLY:
 *   - endpoint  https://routes.googleapis.com/directions/v2:computeRoutes
 *   - X-Goog-Api-Key header (server key — GOOGLE_MAPS_SERVER_KEY)
 *   - X-Goog-FieldMask routes.duration,routes.distanceMeters,routes.travelAdvisory.tollInfo
 *   - extraComputations=["TOLLS"], travelMode DRIVE, TRAFFIC_AWARE, METRIC, AU.
 *
 * This is a SERVER call (no HTTP referrer) so it MUST use the no-referrer
 * server key, NOT the referrer-locked browser key in locations.json.
 *
 * A waypoint can be given as:
 *   ['address' => '12 Smith St, Parramatta NSW 2150']     (free text)
 *   ['placeId' => 'ChIJ...']                                (Places place_id)
 *   ['lat' => -33.81, 'lng' => 151.00]                      (geocoded lat/lng)
 *
 * Public API:
 *   routes_api_key(): ?string
 *   routes_compute(array $origin, array $dest, string $departure_iso = ''): array
 *      → ['ok'=>true, 'km'=>float, 'min'=>int, 'toll_aud'=>int]
 *      → ['ok'=>false, 'error'=>string, 'status'=>string]
 */

declare(strict_types=1);

const ROUTES_API_URL = 'https://routes.googleapis.com/directions/v2:computeRoutes';
const ROUTES_API_TIMEOUT_S = 20;

function routes_api_key(): ?string {
    // Prefer the no-referrer server key (Routes API enabled). Fall back to the
    // generic key for back-compat (matches backfill_distances.py precedence).
    $k = env('GOOGLE_MAPS_SERVER_KEY') ?: env('GOOGLE_MAPS_API_KEY');
    return $k ?: null;
}

/**
 * Turn an internal waypoint array into a Routes API waypoint object.
 * Order of precedence matches the Routes API: placeId > location(latLng) > address.
 */
function routes_waypoint(array $wp): ?array {
    if (!empty($wp['placeId'])) {
        return ['placeId' => (string) $wp['placeId']];
    }
    if (isset($wp['lat'], $wp['lng']) && is_numeric($wp['lat']) && is_numeric($wp['lng'])) {
        return ['location' => ['latLng' => [
            'latitude'  => (float) $wp['lat'],
            'longitude' => (float) $wp['lng'],
        ]]];
    }
    if (!empty($wp['address'])) {
        return ['address' => (string) $wp['address']];
    }
    return null;
}

/**
 * One computeRoutes call for a single (origin, destination) pair with
 * extraComputations=["TOLLS"]. Returns parsed {km, min, toll_aud} on success.
 */
function routes_compute(array $origin, array $dest, string $departure_iso = ''): array {
    $key = routes_api_key();
    if (!$key) {
        return ['ok' => false, 'status' => 'NO_KEY',
                'error' => 'no server Maps key — set GOOGLE_MAPS_SERVER_KEY in .env'];
    }
    $o = routes_waypoint($origin);
    $d = routes_waypoint($dest);
    if ($o === null || $d === null) {
        return ['ok' => false, 'status' => 'BAD_WAYPOINT',
                'error' => 'origin and destination must each provide address, placeId, or lat/lng'];
    }

    $body = [
        'origin'            => $o,
        'destination'       => $d,
        'travelMode'        => 'DRIVE',
        'routingPreference' => 'TRAFFIC_AWARE',
        'extraComputations' => ['TOLLS'],
        'languageCode'      => 'en-AU',
        'regionCode'        => 'AU',
        'units'             => 'METRIC',
    ];
    // departureTime must be in the future; only send when we have one (Routes
    // rejects past departureTime). Empty → live "now" traffic-aware estimate.
    if ($departure_iso !== '') {
        $body['departureTime'] = $departure_iso;
    }

    $headers = [
        'Content-Type: application/json',
        'X-Goog-Api-Key: ' . $key,
        'X-Goog-FieldMask: routes.duration,routes.distanceMeters,routes.travelAdvisory.tollInfo',
    ];

    $ch = curl_init(ROUTES_API_URL);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => ROUTES_API_TIMEOUT_S,
        CURLOPT_CONNECTTIMEOUT => 5,
    ]);
    $raw    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $cerr   = curl_error($ch);
    curl_close($ch);

    if ($raw === false) {
        log_line("routes_api: curl error: {$cerr}");
        return ['ok' => false, 'status' => 'CURL_ERROR', 'error' => $cerr ?: 'request failed'];
    }
    $data = json_decode((string) $raw, true);
    if ($status >= 400) {
        $err = (is_array($data) && isset($data['error'])) ? $data['error'] : [];
        $st  = $err['status'] ?? "HTTP_{$status}";
        $msg = $err['message'] ?? substr((string) $raw, 0, 200);
        log_line("routes_api: {$st} (http {$status}): {$msg}");
        return ['ok' => false, 'status' => $st, 'error' => $msg];
    }
    if (!is_array($data)) {
        return ['ok' => false, 'status' => 'BAD_JSON', 'error' => 'non-JSON response'];
    }
    return routes_parse_response($data);
}

/**
 * Extract km / min / toll_aud from a computeRoutes response.
 * Mirrors backfill_distances.py::parse_route_response.
 */
function routes_parse_response(array $data): array {
    $routes = $data['routes'] ?? [];
    if (!$routes || !isset($routes[0])) {
        return ['ok' => false, 'status' => 'NO_ROUTE', 'error' => 'no_route_found'];
    }
    $r = $routes[0];
    $dist_m = (int) ($r['distanceMeters'] ?? 0);

    // duration is an RFC-3339 duration like "1500s"
    $dur_raw = (string) ($r['duration'] ?? '0s');
    $dur_s = (int) rtrim($dur_raw, 's');

    // Sum every AUD toll estimate present.
    $toll_aud = 0.0;
    $toll_info = $r['travelAdvisory']['tollInfo'] ?? [];
    foreach (($toll_info['estimatedPrice'] ?? []) as $price) {
        if (($price['currencyCode'] ?? '') !== 'AUD') continue;
        $units = (int) ($price['units'] ?? 0);
        $nanos = (int) ($price['nanos'] ?? 0);
        $toll_aud += $units + ($nanos / 1000000000.0);
    }

    return [
        'ok'       => true,
        'km'       => round($dist_m / 1000.0, 1),
        'min'      => (int) round($dur_s / 60.0),
        'toll_aud' => (int) round($toll_aud),
    ];
}
