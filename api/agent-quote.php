<?php
/**
 * api/agent-quote.php — quote endpoint for the Retell AI voice agent.
 *
 * Identical contract to /api/quote.php BUT:
 *   - Auth via AGENT_API_KEY (Bearer or X-Agent-Key header — accept either)
 *   - No honeypot (agent calls are trusted; not bot-bait surface)
 *   - No IP rate-limit (Retell calls from a small known IP pool; we still
 *     log every call for audit and apply a per-key daily ceiling)
 *   - Logs to storage/booking_attempts.log with kind='agent_quote'
 *
 * Request (JSON):
 *   { pickup_slug, dropoff_slug, pickup_at, pax, bags, vehicle_class? }
 *
 * Response (200):
 *   { ref, fare_aud, distance_km, duration_min, vehicle_class, late_night,
 *     expires_at, pickup, dropoff }
 *
 * Errors:
 *   401 unauthorized            — bad / missing API key
 *   400 …                       — same validation messages as quote.php
 *   429 agent_daily_limit       — > AGENT_DAILY_QUOTE_CAP in last 24h
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/slug_resolver.php';

const AGENT_DAILY_QUOTE_CAP = 500; // generous; tighten after watching real usage

function agent_auth_or_die(): void {
    $expected = (string) (env('AGENT_API_KEY') ?? '');
    if ($expected === '') {
        log_line('agent-quote: AGENT_API_KEY missing in .env');
        json_response(['error' => 'server_misconfigured'], 500);
    }
    $hdr = '';
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        $auth = trim((string)$_SERVER['HTTP_AUTHORIZATION']);
        if (stripos($auth, 'bearer ') === 0) {
            $hdr = trim(substr($auth, 7));
        } else {
            $hdr = $auth;
        }
    }
    if ($hdr === '' && !empty($_SERVER['HTTP_X_AGENT_KEY'])) {
        $hdr = trim((string)$_SERVER['HTTP_X_AGENT_KEY']);
    }
    if ($hdr === '' || !hash_equals($expected, $hdr)) {
        record_attempt('agent_auth_failed', ['ip' => client_ip(), 'path' => $_SERVER['REQUEST_URI'] ?? '']);
        json_response(['error' => 'unauthorized'], 401);
    }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'method_not_allowed'], 405);
}

agent_auth_or_die();

$ip = client_ip();
if (!rate_limit_check('agent_quote_daily', AGENT_DAILY_QUOTE_CAP, 86400)) {
    record_attempt('agent_quote_daily_cap', ['ip' => $ip]);
    json_response(['error' => 'agent_daily_limit'], 429);
}

// DIAGNOSTIC: log every incoming Retell request so we can see what shape
// Retell actually sends (vs our PHP $req parsing). Includes raw body + parsed
// keys so we can spot encoding/nesting issues.
$raw_body_for_log = file_get_contents('php://input') ?: '';
record_attempt('agent_quote_raw', [
    'ip' => $ip,
    'ua' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 80),
    'ct' => $_SERVER['CONTENT_TYPE'] ?? '',
    'body_len' => strlen($raw_body_for_log),
    'body' => substr($raw_body_for_log, 0, 500),
]);

$req = read_json_body();

// Retell sometimes wraps function-call args in {args: "..."} or {"name":"...", "args":{...}}
// Try to unwrap a single layer if the top-level doesn't have our expected keys.
if (!isset($req['pickup_slug']) && !isset($req['dropoff_slug'])) {
    foreach (['args', 'arguments', 'parameters', 'params', 'input', 'data'] as $wrapper) {
        if (isset($req[$wrapper])) {
            $inner = $req[$wrapper];
            if (is_string($inner)) {
                $decoded = json_decode($inner, true);
                if (is_array($decoded)) { $req = $decoded; break; }
            } elseif (is_array($inner)) {
                $req = $inner; break;
            }
        }
    }
}

$pickup_slug   = trim((string)($req['pickup_slug']   ?? ''));
$dropoff_slug  = trim((string)($req['dropoff_slug']  ?? ''));
$pickup_at_raw = trim((string)($req['pickup_at']     ?? ''));
$pax           = (int)($req['pax']  ?? 1);
$bags          = (int)($req['bags'] ?? 0);
$vehicle_class = trim((string)($req['vehicle_class'] ?? 'sedan'));

if ($pickup_slug === '' || $dropoff_slug === '') {
    json_response(['error' => 'pickup_slug and dropoff_slug are required'], 400);
}
if (!in_array($vehicle_class, ['sedan', 'suv', 'maxi', 'wheelchair'], true)) {
    json_response(['error' => 'invalid vehicle_class'], 400);
}
if ($pax < 1 || $pax > 11) {
    json_response(['error' => 'pax must be 1-11'], 400);
}
if ($bags < 0 || $bags > 20) {
    json_response(['error' => 'bags must be 0-20'], 400);
}
if ($pickup_at_raw === '') {
    json_response(['error' => 'pickup_at is required'], 400);
}

$tz = new DateTimeZone('Australia/Sydney');
try {
    $pickup_local = new DateTime($pickup_at_raw, $tz);
} catch (Exception $e) {
    json_response(['error' => 'pickup_at is not a valid datetime'], 400);
}
$now = new DateTime('now', $tz);
if ($pickup_local < $now) {
    // The voice agent only knows today's DATE, not the current time-of-day, so
    // "now / soon / today" bookings can land slightly in the past. Treat any past
    // pickup as an IMMEDIATE booking → bump to now + 15 min instead of rejecting
    // (operator 2026-06-09). Scheduled future bookings are unaffected. This is the
    // common case for a taxi (most calls are ASAP), and it stops same-day quotes
    // collapsing to a $0 manual dispatch.
    record_attempt('agent_quote_past_pickup_bumped', ['was' => $pickup_at_raw]);
    $pickup_local = (clone $now)->modify('+15 minutes');
}
$hour = (int) $pickup_local->format('H');
$late_night = ($hour >= 22 || $hour < 6);
$pickup_utc = (clone $pickup_local)->setTimezone(new DateTimeZone('UTC'));
$pickup_at_iso = $pickup_utc->format('Y-m-d\TH:i:s\Z');

$loc = load_locations();
$suburbs = []; foreach ($loc['suburbs']      as $s) $suburbs[$s['slug']] = $s;
$dests   = []; foreach ($loc['destinations'] as $d) $dests[$d['slug']]   = $d;
$known_pickup_slugs = array_keys($loc['fares']);   // suburbs we have fare data for
$known_dest_slugs   = array_keys($dests);
$known_suburb_slugs = array_keys($suburbs);

// Two-pass resolver: exact → fuzzy (Brookville→brookvale) → Google Geocoding
// (12 Howlin St → Brookvale → brookvale). Catches voice mishears, street
// addresses, hotel names, landmarks, train stations. Niki's prompt doesn't
// have to know the full slug catalog — server handles the mapping.
$pickup_resolved  = resolve_pickup_slug($pickup_slug,  $known_pickup_slugs);
$dropoff_resolved = resolve_dropoff_slug($dropoff_slug, $known_dest_slugs, $known_suburb_slugs);

if (!$pickup_resolved['slug']) {
    json_response([
        'error'              => 'unknown_pickup',
        'detail'             => $pickup_resolved['error'] ?? 'unknown pickup',
        'input'              => $pickup_slug,
        'closest_matches'    => array_slice($pickup_resolved['suggestions'], 0, 5),
        'agent_instruction'  => 'Ask the caller to spell the pickup suburb. Offer one of the closest_matches above as a suggestion (e.g. "did you mean Bondi or Bondi Junction?"). Never mention "system" or "data" — just say you want to make sure you\'ve got the right suburb.',
    ], 400);
}
if (!$dropoff_resolved['slug']) {
    json_response([
        'error'              => 'unknown_dropoff',
        'detail'             => $dropoff_resolved['error'] ?? 'unknown dropoff',
        'input'              => $dropoff_slug,
        'closest_matches'    => array_slice($dropoff_resolved['suggestions'], 0, 5),
        'agent_instruction'  => 'Ask the caller to confirm the drop-off. Offer one of the closest_matches above. Never mention "system" or "data".',
    ], 400);
}

$pickup_slug  = $pickup_resolved['slug'];
$dropoff_slug = $dropoff_resolved['slug'];

$dest            = $dests[$dropoff_slug] ?? null;
$dropoff_display = $dest ?? ($suburbs[$dropoff_slug] ?? ['slug' => $dropoff_slug, 'name' => $dropoff_slug]);

if (isset($loc['fares'][$pickup_slug][$dropoff_slug])) {
    // Priced suburb→terminal route from the static matrix (the core airport/cruise runs).
    $route = $loc['fares'][$pickup_slug][$dropoff_slug];
    $km             = (float) $route['km'];
    $min            = (int)   $route['min'];
    $route_toll     = (int) ($route['toll_aud']      ?? 0);
    $fare_override  = (int) ($route['fare_override'] ?? 0);
    $fare_aud_tiers = is_array($route['fare_aud'] ?? null) ? $route['fare_aud'] : [];
    $is_airport     = (bool) ($dest['airport_surcharge'] ?? false);
    $dest_tolls     = (int)  ($dest['tolls'] ?? 0);
} else {
    // NOT in the static matrix (suburb→suburb, suburb→CBD, reverse legs, etc.).
    // Fall back to LIVE point-to-point pricing via the Routes API — the SAME engine
    // route-fare.php / the homepage use — so Niki quotes ANY route instead of
    // dumping to manual dispatch (operator 2026-06-09: "no manual callbacks").
    require_once __DIR__ . '/lib/routes_api.php';
    $mk_addr = function ($row) {
        if (!$row) return '';
        $a = (string) ($row['name'] ?? '');
        if ($a === '') return '';
        $a .= !empty($row['postcode']) ? (' NSW ' . $row['postcode']) : ' NSW';
        return $a . ', Australia';
    };
    $pickup_addr  = $mk_addr($suburbs[$pickup_slug] ?? null);
    $dropoff_addr = $dest
        ? ((string) $dest['name'] . ', Sydney NSW, Australia')
        : $mk_addr($suburbs[$dropoff_slug] ?? null);
    $departure_iso = ($pickup_local > $now) ? $pickup_at_iso : '';
    $rt = ($pickup_addr !== '' && $dropoff_addr !== '')
        ? routes_compute(['address' => $pickup_addr], ['address' => $dropoff_addr], $departure_iso)
        : ['ok' => false, 'status' => 'NO_ADDRESS'];

    if (empty($rt['ok'])) {
        // Genuinely couldn't route it → manual dispatch as the LAST resort only.
        record_attempt('agent_quote_pointtopoint_failed',
            ['route' => "$pickup_slug->$dropoff_slug", 'status' => $rt['status'] ?? '?']);
        json_response([
            'error'             => 'route_not_priced',
            'detail'            => "Couldn't price {$pickup_slug} to {$dropoff_slug}.",
            'pickup_slug'       => $pickup_slug,
            'dropoff_slug'      => $dropoff_slug,
            'agent_instruction' => 'Take the booking with MANUAL_DISPATCH_REQUIRED and say a supervisor will ring them back to confirm the price, and that in the meantime they can also book online at sydneyfixedfaretaxi.com. Never mention "system" or any technical reason.',
        ], 400);
    }
    $km             = (float) $rt['km'];
    $min            = (int)   $rt['min'];
    $route_toll     = (int) ($rt['toll_aud'] ?? 0);
    $fare_override  = 0;
    $fare_aud_tiers = [];
    $is_airport     = (bool) ($dest['airport_surcharge'] ?? false);
    $dest_tolls     = 0;   // live route_toll IS the real corridor toll (no matrix access fee)
    record_attempt('agent_quote_pointtopoint',
        ['route' => "$pickup_slug->$dropoff_slug", 'km' => $km, 'min' => $min, 'fare_addr' => $dropoff_addr]);
}

// Strict-luggage dests (T1/generic airport + cruise terminals; domestic T2 NOT
// strict): 3+ pax → maxi. Lockstep with fare-calc.js STRICT_LUGGAGE_DESTS +
// route-fare.php + quote.php (2026-06-08).
$strict_dest = in_array($dropoff_slug,
    ['sydney-airport-t1', 'sydney-airport', 'white-bay-cruise-terminal', 'overseas-passenger-terminal'], true);
if ($vehicle_class === 'sedan') {
    // Operator 2026-06-19: tier by PEOPLE + destination, not bags.
    if ($pax >= 5)                          $vehicle_class = 'maxi';
    elseif ($pax >= 3 || $strict_dest)      $vehicle_class = 'suv';
}

$fare = compute_fare(
    $km, $min,
    $is_airport, $dest_tolls,
    $vehicle_class, $pickup_at_raw, $route_toll,
    false, false, $fare_override, $fare_aud_tiers
);

// HILLS DISTRICT → 13cabs-competitive pricing, ALL tiers (operator 2026-06-11/14).
// Hills locals know the 13cabs fixed fares, so our premium formula (Kellyville→T2
// sedan $255 vs 13cabs $168) lost the booking. For HILLS pickups only we use the
// shared sff_hills_fare() helper (≈13cabs + $30). CBD + every other region keep
// the standard formula. Skips Wave-2 per-tier routes + >80 km.
// Exact 13cabs-matched fares (config.php) win for ANY region (e.g. western
// Seven Hills); otherwise Hills/North suburbs use the distance-fitted line.
$ff = sff_competitive_fixed_fares($pickup_slug);
if ($ff && isset($ff[$vehicle_class]) && empty($fare_aud_tiers) && $km <= 80) {
    $fare = (int) $ff[$vehicle_class] + sff_weekend_night_surcharge($pickup_at_raw);
} elseif (!$fare_override && empty($fare_aud_tiers) && $km <= 80) {
    // WHOLE-METRO (operator 2026-06-19): any non-hero metro suburb → 13cabs line + weekend peak.
    $fare = sff_hills_fare($km, $min, $pickup_at_raw, $vehicle_class) + sff_weekend_night_surcharge($pickup_at_raw);
}

// REGIONAL (>80km) FIXED FARE — Lux Move 1:1 auto-quote (operator 2026-06-20), the
// single source of truth for regional. Wins over the data-file tiers + formula above.
// Keyed on whichever end is the regional destination (resolved pickup or dropoff slug).
$rg = sff_regional_fares_at(sff_regional_fixed_fares($pickup_slug) ?: sff_regional_fixed_fares($dropoff_slug), $pickup_at_raw);
if ($rg && isset($rg[$vehicle_class])) {
    $fare = (int) $rg[$vehicle_class] + (!empty($rg['_tiered']) ? 0 : sff_weekend_night_surcharge($pickup_at_raw));
}

$now_utc    = gmdate('Y-m-d\TH:i:s\Z');
$expires_at = gmdate('Y-m-d\TH:i:s\Z', time() + 24 * 3600);
$ref        = gen_ref('Q');

$db = sff_db();
$stmt = $db->prepare("
    INSERT INTO quotes (ref, pickup_slug, dropoff_slug, pickup_at, pax, bags,
                        vehicle_class, fare_aud, distance_km, duration_min,
                        created_at, expires_at)
    VALUES (:ref, :pickup, :dropoff, :pickup_at, :pax, :bags,
            :vc, :fare, :km, :min, :now, :exp)
");
$stmt->execute([
    ':ref' => $ref, ':pickup' => $pickup_slug, ':dropoff' => $dropoff_slug,
    ':pickup_at' => $pickup_at_iso, ':pax' => $pax, ':bags' => $bags,
    ':vc' => $vehicle_class, ':fare' => $fare,
    ':km' => $km, ':min' => $min,
    ':now' => $now_utc, ':exp' => $expires_at,
]);

record_attempt('agent_quote_ok', ['ip' => $ip, 'ref' => $ref, 'fare' => $fare, 'route' => "$pickup_slug->$dropoff_slug"]);

json_response([
    'ref'           => $ref,
    'fare_aud'      => $fare,
    'distance_km'   => $km,
    'duration_min'  => $min,
    'vehicle_class' => $vehicle_class,
    'late_night'    => $late_night,
    'expires_at'    => $expires_at,
    'pickup'        => $suburbs[$pickup_slug],
    'dropoff'       => $dropoff_display,
]);
