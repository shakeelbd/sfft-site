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

// Force maxi for groups of 5+
if ($pax >= 5 && $vehicle_class === 'sedan') {
    $vehicle_class = 'maxi';
}

$fare = compute_fare(
    $km, $min,
    (bool) $dest['airport_surcharge'],
    (int) $dest['tolls'],
    $vehicle_class,
    $late_night,
    $route_toll
);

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
