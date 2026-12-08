<?php
/**
 * api/quote-lookup.php — GET: fetch a quote by ref.
 *
 *   GET /api/quote-lookup.php?ref=Q1A2B3C4
 *
 * Used by /book.html to render the quote summary before the customer enters
 * contact details. Returns 404 if expired or unknown.
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

$ref = trim((string)($_GET['ref'] ?? ''));
if ($ref === '') json_response(['error' => 'ref is required'], 400);

$db = sff_db();
$stmt = $db->prepare("SELECT * FROM quotes WHERE ref = :ref LIMIT 1");
$stmt->execute([':ref' => $ref]);
$q = $stmt->fetch();

if (!$q) json_response(['error' => 'quote_not_found'], 404);

if (strtotime($q['expires_at']) < time()) {
    json_response(['error' => 'quote_expired', 'expires_at' => $q['expires_at']], 410);
}

// Enrich with location names for display.
$loc = load_locations();
$names = [];
foreach ($loc['suburbs'] as $s)      $names[$s['slug']] = $s['name'];
foreach ($loc['destinations'] as $d) $names[$d['slug']] = $d['short'];

json_response([
    'ref'           => $q['ref'],
    'pickup_slug'   => $q['pickup_slug'],
    'pickup_name'   => $names[$q['pickup_slug']]   ?? $q['pickup_slug'],
    'dropoff_slug'  => $q['dropoff_slug'],
    'dropoff_name'  => $names[$q['dropoff_slug']]  ?? $q['dropoff_slug'],
    'pickup_at'     => $q['pickup_at'],
    'pax'           => (int)$q['pax'],
    'bags'          => (int)$q['bags'],
    'vehicle_class' => $q['vehicle_class'],
    'fare_aud'      => (int)$q['fare_aud'],
    'distance_km'   => (float)$q['distance_km'],
    'duration_min'  => (int)$q['duration_min'],
    'expires_at'    => $q['expires_at'],
]);
