<?php
/**
 * api/confirm.php — GET: return the JSON state needed by /confirm.html.
 *
 * Lookup priority: session ID (set by Stripe success redirect) → booking ref.
 *
 *   GET /api/confirm.php?session=cs_live_...
 *   GET /api/confirm.php?booking=BXXXXXXX
 *
 * Response includes everything /confirm.html needs to render the booking
 * summary AND decide whether to show the cross-brand upgrade modal:
 *
 *   { booking_ref, pickup, dropoff, pickup_at_local, pax, bags,
 *     vehicle_class, fare_aud, upgrade_offer: { eligible, threshold,
 *     modal_copy, typical_vehicles, excluded } }
 *
 * The frontend still does a final HEAD probe to the Lux Move endpoint
 * before rendering the modal (CLAUDE.md §15). Here we only signal eligibility
 * based on fare + config.
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

$session = trim((string)($_GET['session'] ?? ''));
$ref     = trim((string)($_GET['booking'] ?? ''));

if ($session === '' && $ref === '') {
    json_response(['error' => 'session or booking is required'], 400);
}

$db = sff_db();
if ($session !== '') {
    // Webhook may be in-flight just after Stripe redirects — poll briefly.
    $stmt = $db->prepare("SELECT * FROM bookings WHERE stripe_session_id = :sid LIMIT 1");
    $tries = 0;
    do {
        $stmt->execute([':sid' => $session]);
        $b = $stmt->fetch();
        if ($b) break;
        usleep(500_000);   // 500ms
        $tries++;
    } while ($tries < 6);   // ~3s total
} else {
    $stmt = $db->prepare("SELECT * FROM bookings WHERE ref = :ref LIMIT 1");
    $stmt->execute([':ref' => $ref]);
    $b = $stmt->fetch();
}

if (!$b) {
    json_response([
        'pending' => true,
        'message' => 'Booking is being confirmed — refresh in a moment.',
    ], 202);
}

// Pretty pickup time in Sydney local
try {
    $localPickup = (new DateTime($b['pickup_at'], new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Australia/Sydney'))
        ->format('D j M Y, g:i a');
} catch (Throwable $e) {
    $localPickup = $b['pickup_at'];
}

$loc = load_locations();
$names = [];
foreach ($loc['suburbs'] as $s)      $names[$s['slug']] = $s['name'];
foreach ($loc['destinations'] as $d) $names[$d['slug']] = $d['short'];

// ---- Upgrade modal eligibility (CLAUDE.md §15) ----
$upgradeCfg = sff_load_upgrade_config();
$upgradeEligible = false;
$upgradeReason   = null;
$threshold = (int)($upgradeCfg['threshold_aud'] ?? 80);

if (empty($upgradeCfg['enabled'])) {
    $upgradeReason = 'disabled';
} elseif (in_array($b['dropoff_slug'], $upgradeCfg['excluded_routes'] ?? [], true)
       || in_array($b['pickup_slug'],  $upgradeCfg['excluded_routes'] ?? [], true)) {
    $upgradeReason = 'route_excluded';
} elseif ((int)$b['fare_aud'] < $threshold) {
    $upgradeReason = 'under_threshold';
} elseif (!empty($b['upgrade_choice'])) {
    $upgradeReason = 'already_chosen:' . $b['upgrade_choice'];
} elseif (!env('LUXMOVE_HANDOFF_KEY')) {
    $upgradeReason = 'handoff_key_missing';
} else {
    $upgradeEligible = true;
}

json_response([
    'booking_ref'      => $b['ref'],
    'status'           => $b['status'],
    'pickup_slug'      => $b['pickup_slug'],
    'pickup_name'      => $names[$b['pickup_slug']] ?? $b['pickup_slug'],
    'dropoff_slug'     => $b['dropoff_slug'],
    'dropoff_name'     => $names[$b['dropoff_slug']] ?? $b['dropoff_slug'],
    'pickup_at_utc'    => $b['pickup_at'],
    'pickup_at_local'  => $localPickup,
    'pax'              => (int)$b['pax'],
    'bags'             => (int)$b['bags'],
    'vehicle_class'    => $b['vehicle_class'],
    'fare_aud'         => (int)$b['fare_aud'],
    'name'             => $b['name'],
    'phone'            => $b['phone'],
    'upgrade_choice'   => $b['upgrade_choice'],
    'upgrade_offer'    => [
        'eligible'          => $upgradeEligible,
        'reason'            => $upgradeReason,
        'threshold_aud'     => $threshold,
        'typical_vehicles'  => $upgradeCfg['typical_vehicles_copy'] ?? [],
    ],
]);


// ---- helpers ----
/**
 * Parse config/upgrade.yml. Tiny YAML reader — we control the file, so we
 * support only the subset used: scalars, scalar lists, and the empty list.
 */
function sff_load_upgrade_config(): array {
    static $cache = null;
    if ($cache !== null) return $cache;
    $path = __DIR__ . '/../config/upgrade.yml';
    $cfg = [
        'enabled'                => false,
        'threshold_aud'          => 80,
        'typical_vehicles_copy'  => [],
        'excluded_routes'        => [],
    ];
    if (!is_readable($path)) return $cache = $cfg;

    $currentList = null;
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $rawLine) {
        $line = rtrim($rawLine);
        if ($line === '' || $line[0] === '#') continue;
        if (preg_match('/^  - "?(.*?)"?$/', $line, $m) && $currentList !== null) {
            $cfg[$currentList][] = trim($m[1], " \"'");
            continue;
        }
        if (preg_match('/^([a-z_]+):\s*(.*)$/', $line, $m)) {
            $key = $m[1];
            $val = trim($m[2]);
            $currentList = null;
            if ($val === '' || $val === '|' || $val === '>') {
                $currentList = $key;
                $cfg[$key] = [];
                continue;
            }
            if ($val === '[]') { $cfg[$key] = []; continue; }
            if ($val === 'true')  { $cfg[$key] = true;  continue; }
            if ($val === 'false') { $cfg[$key] = false; continue; }
            if (is_numeric($val)) { $cfg[$key] = (int)$val; continue; }
            $cfg[$key] = trim($val, " \"'");
        }
    }
    return $cache = $cfg;
}
