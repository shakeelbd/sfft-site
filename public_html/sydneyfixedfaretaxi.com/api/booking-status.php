<?php
/**
 * api/booking-status.php — GET: customer-facing booking lookup.
 *
 *   GET /api/booking-status.php?ref=BXXXXXXX&phone_last4=5678
 *
 * Returns trimmed booking state. Requires the last 4 digits of the phone on
 * the booking as a light auth check (we don't want booking refs to be
 * enumerable). Returns 404 on bad ref OR mismatched phone — no info-leak
 * about whether the ref existed.
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

$ref = trim((string)($_GET['ref'] ?? ''));
$last4 = trim((string)($_GET['phone_last4'] ?? ''));

if ($ref === '' || $last4 === '') {
    json_response(['error' => 'ref and phone_last4 are required'], 400);
}
if (!preg_match('/^\d{4}$/', $last4)) {
    json_response(['error' => 'phone_last4 must be 4 digits'], 400);
}

$db = sff_db();
$stmt = $db->prepare("SELECT * FROM bookings WHERE ref = :ref LIMIT 1");
$stmt->execute([':ref' => $ref]);
$b = $stmt->fetch();

if (!$b) json_response(['error' => 'not_found'], 404);

$phoneDigits = preg_replace('/\D+/', '', (string)$b['phone']);
if (substr($phoneDigits, -4) !== $last4) {
    json_response(['error' => 'not_found'], 404);   // intentional ambiguity
}

$loc = load_locations();
$names = [];
foreach ($loc['suburbs'] as $s)      $names[$s['slug']] = $s['name'];
foreach ($loc['destinations'] as $d) $names[$d['slug']] = $d['short'];

try {
    $localPickup = (new DateTime($b['pickup_at'], new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Australia/Sydney'))
        ->format('D j M Y, g:i a');
} catch (Throwable $e) {
    $localPickup = $b['pickup_at'];
}

// Human-friendly status label
$statusLabel = [
    'pending'         => 'Pending payment',
    'confirmed'       => 'Confirmed — driver to be dispatched',
    'upgrade_offered' => 'Confirmed',
    'upgraded'        => 'Confirmed — complimentary luxury upgrade arranged',
    'dispatched'      => 'Driver assigned',
    'completed'       => 'Completed',
    'cancelled'       => 'Cancelled',
][$b['status']] ?? ucfirst($b['status']);

json_response([
    'booking_ref'     => $b['ref'],
    'status'          => $b['status'],
    'status_label'    => $statusLabel,
    'route'           => ($names[$b['pickup_slug']] ?? $b['pickup_slug']) . ' → '
                         . ($names[$b['dropoff_slug']] ?? $b['dropoff_slug']),
    'pickup_at_local' => $localPickup,
    'pax'             => (int)$b['pax'],
    'bags'            => (int)$b['bags'],
    'fare_aud'        => (int)$b['fare_aud'],
    'upgraded'        => $b['upgrade_choice'] === 'accepted',
    'luxmove_vehicle' => $b['luxmove_assigned_vehicle'],
]);
