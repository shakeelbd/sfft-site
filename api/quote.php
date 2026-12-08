<?php
/**
 * api/quote.php — POST: create a fixed-fare quote.
 *
 * Request (JSON body):
 *   { pickup_slug, dropoff_slug, pickup_at, pax, bags, vehicle_class }
 *   - pickup_at: "YYYY-MM-DDTHH:MM" interpreted as Sydney local time
 *   - vehicle_class: sedan | suv | maxi | wheelchair
 *
 * Response (200):
 *   { ref, fare_aud, distance_km, duration_min, expires_at, late_night }
 *
 * Errors → 400 { error: "..." }
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'method_not_allowed'], 405);
}

$req = read_json_body();

// Honeypot (CLAUDE.md §21): three fields — `company`, `website`, `url` — any
// non-empty value is a bot signal (LMC pattern, ported 2026-05-19). Silently
// reject with a generic error so the bot can't tell which field tripped it.
$honeypot = trim((string)($req['company'] ?? ''))
          . trim((string)($req['website'] ?? ''))
          . trim((string)($req['url']     ?? ''));
if ($honeypot !== '') {
    record_attempt('quote_honeypot', ['ip' => client_ip()]);
    json_response(['error' => 'invalid_request'], 400);
}

// Rate limit (CLAUDE.md §21): 30 quotes per IP per hour.
$ip = client_ip();
if (!rate_limit_check('quote_ip:' . $ip, 30, 3600)) {
    record_attempt('quote_ratelimit_ip', ['ip' => $ip]);
    json_response(['error' => 'rate_limit'], 429);
}

$pickup_slug   = trim((string)($req['pickup_slug']   ?? ''));
$dropoff_slug  = trim((string)($req['dropoff_slug']  ?? ''));
$pickup_at_raw = trim((string)($req['pickup_at']     ?? ''));
$pax           = (int)($req['pax']  ?? 0);
$bags          = (int)($req['bags'] ?? 0);
$vehicle_class = trim((string)($req['vehicle_class'] ?? 'sedan'));

// Validate slugs
if ($pickup_slug === '' || $dropoff_slug === '') {
    json_response(['error' => 'pickup_slug and dropoff_slug are required'], 400);
}
if (!in_array($vehicle_class, ['sedan', 'suv', 'maxi', 'wheelchair'], true)) {
    json_response(['error' => 'invalid vehicle_class'], 400);
}
if ($pax < 1 || $pax > 11) {
    json_response(['error' => 'pax must be 1–11'], 400);
}
if ($bags < 0 || $bags > 20) {
    json_response(['error' => 'bags must be 0–20'], 400);
}
if ($pickup_at_raw === '') {
    json_response(['error' => 'pickup_at is required'], 400);
}

// Parse pickup_at as Sydney local; derive UTC for storage and late-night flag.
$tz = new DateTimeZone('Australia/Sydney');
try {
    $pickup_local = new DateTime($pickup_at_raw, $tz);
} catch (Exception $e) {
    json_response(['error' => 'pickup_at is not a valid datetime'], 400);
}
$now = new DateTime('now', $tz);
if ($pickup_local < $now) {
    json_response(['error' => 'pickup_at is in the past'], 400);
}

$hour = (int) $pickup_local->format('H');
$late_night = ($hour >= 22 || $hour < 6);

$pickup_utc = (clone $pickup_local)->setTimezone(new DateTimeZone('UTC'));
$pickup_at_iso = $pickup_utc->format('Y-m-d\TH:i:s\Z');

// Load locations + look up the route
$loc = load_locations();
$suburbs = [];
foreach ($loc['suburbs'] as $s) $suburbs[$s['slug']] = $s;
$destinations = [];
foreach ($loc['destinations'] as $d) $destinations[$d['slug']] = $d;

if (!isset($suburbs[$pickup_slug])) {
    json_response(['error' => 'unknown pickup_slug'], 400);
}
if (!isset($destinations[$dropoff_slug])) {
    json_response(['error' => 'unknown dropoff_slug'], 400);
}
if (!isset($loc['fares'][$pickup_slug][$dropoff_slug])) {
    json_response(['error' => 'no fare data for this route'], 400);
}

$route = $loc['fares'][$pickup_slug][$dropoff_slug];
$dest  = $destinations[$dropoff_slug];
$km    = (float) $route['km'];
$min   = (int)   $route['min'];
$route_toll = (int) ($route['toll_aud'] ?? 0);
$fare_override = (int) ($route['fare_override'] ?? 0);
// Wave 2 per-tier explicit fares (locations.json::fares[pickup][dropoff].fare_aud)
$fare_aud_tiers = is_array($route['fare_aud'] ?? null) ? $route['fare_aud'] : [];

// Vehicle auto-bump (CLAUDE.md §22):
//   5+ pax or 5+ bags                         → People Mover (maxi)
//   3+ pax at an international-airport/cruise  → People Mover (maxi)  [strict dests]
//   3+ pax or 3+ bags                          → Premium SUV
// Only upgrade automatically — never downgrade what the customer picked.
// Strict-luggage dests (T1/generic airport + cruise terminals; domestic T2 NOT
// strict) mirror fare-calc.js STRICT_LUGGAGE_DESTS + route-fare.php (2026-06-08).
$strict_dest = in_array($dropoff_slug,
    ['sydney-airport-t1', 'sydney-airport', 'white-bay-cruise-terminal', 'overseas-passenger-terminal'], true);
if ($vehicle_class === 'sedan') {
    // Operator 2026-06-19: tier by PEOPLE + destination, not bags. 1–2 pax domestic
    // → sedan; 3–4 pax OR international/cruise → SUV; 5+ pax → People Mover.
    if ($pax >= 5) {
        $vehicle_class = 'maxi';
    } elseif ($pax >= 3 || $strict_dest) {
        $vehicle_class = 'suv';
    }
}

$fare = compute_fare(
    $km, $min,
    (bool) $dest['airport_surcharge'],
    (int) $dest['tolls'],
    $vehicle_class,
    $pickup_at_raw,   // Sydney-local "YYYY-MM-DDTHH:MM" → day/time surcharge
    $route_toll,
    false,            // meet_greet — passed through extras flow elsewhere
    false,            // second_pickup — passed through extras flow elsewhere
    $fare_override,
    $fare_aud_tiers
);

// HILLS DISTRICT → 13cabs-competitive pricing, ALL tiers (operator 2026-06-11/14;
// shared sff_hills_fare() in config.php). CBD and every other region keep the
// standard formula. Skips Wave-2 per-tier routes + >80 km.
// Exact 13cabs-matched fares (config.php) win for ANY region (e.g. western
// Seven Hills); otherwise Hills/North suburbs use the distance-fitted line.
$ff = sff_competitive_fixed_fares($pickup_slug);
if ($ff && isset($ff[$vehicle_class]) && empty($fare_aud_tiers) && $km <= 80) {
    $fare = (int) $ff[$vehicle_class] + sff_weekend_night_surcharge($pickup_at_raw);
} elseif (!$fare_override && empty($fare_aud_tiers) && $km <= 80) {
    // WHOLE-METRO (operator 2026-06-19): any non-hero metro suburb gets the 13cabs
    // line + the weekend-night peak. Hero routes keep their curated fare (!$fare_override).
    $fare = sff_hills_fare($km, $min, $pickup_at_raw, $vehicle_class) + sff_weekend_night_surcharge($pickup_at_raw);
}

// REGIONAL (>80km) FIXED FARE — Lux Move 1:1 auto-quote (operator 2026-06-20), the
// single source of truth for regional. Wins over the data-file tiers + formula above.
// Keyed on whichever end is the regional destination (pickup or dropoff).
$rg = sff_regional_fares_at(sff_regional_fixed_fares($pickup_slug) ?: sff_regional_fixed_fares($dropoff_slug), $pickup_at_raw);
if ($rg && isset($rg[$vehicle_class])) {
    $fare = (int) $rg[$vehicle_class] + (!empty($rg['_tiered']) ? 0 : sff_weekend_night_surcharge($pickup_at_raw));
}

// Insert quote row
$now_utc = gmdate('Y-m-d\TH:i:s\Z');
$expires_at = gmdate('Y-m-d\TH:i:s\Z', time() + 24 * 3600);
$ref = gen_ref('Q');

$db = sff_db();
$stmt = $db->prepare("
    INSERT INTO quotes (ref, pickup_slug, dropoff_slug, pickup_at, pax, bags,
                        vehicle_class, fare_aud, distance_km, duration_min,
                        created_at, expires_at)
    VALUES (:ref, :pickup, :dropoff, :pickup_at, :pax, :bags,
            :vc, :fare, :km, :min, :now, :exp)
");
$stmt->execute([
    ':ref'       => $ref,
    ':pickup'    => $pickup_slug,
    ':dropoff'   => $dropoff_slug,
    ':pickup_at' => $pickup_at_iso,
    ':pax'       => $pax,
    ':bags'      => $bags,
    ':vc'        => $vehicle_class,
    ':fare'      => $fare,
    ':km'        => $km,
    ':min'       => $min,
    ':now'       => $now_utc,
    ':exp'       => $expires_at,
]);

json_response([
    'ref'           => $ref,
    'fare_aud'      => $fare,
    'distance_km'   => $km,
    'duration_min'  => $min,
    'vehicle_class' => $vehicle_class,
    'late_night'    => $late_night,
    'expires_at'    => $expires_at,
    'pickup'        => $suburbs[$pickup_slug],
    'dropoff'       => $dest,
]);
