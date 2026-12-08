<?php
/**
 * /api/upgrade-handoff.php
 *
 * Records the customer's choice on the complimentary hire-car upgrade modal
 * (CLAUDE.md §15) and, if accepted, POSTs the booking to Lux Move's handoff
 * endpoint. Falls back gracefully when the upgrade can't be fulfilled — the
 * customer never sees a broken luxury promise; their original fixed-fare taxi
 * booking remains in place.
 *
 * Requests (JSON body):
 *   { booking_ref, session_id, choice: "accepted" | "declined" | "closed" }
 *
 * Responses:
 *   accepted + fulfilled       → 200 { result: "fulfilled",   luxmove_handoff_ref }
 *   accepted + unavailable     → 200 { result: "unfulfilled", reason }
 *   declined / closed          → 200 { result: "declined" }
 *   error                      → 4xx/5xx { error }
 *
 * The 200 status on "unfulfilled" is deliberate: from the customer's perspective
 * their booking is still confirmed — the upgrade attempt is what failed, and the
 * UI handles that as a soft outcome, not an error.
 */

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/config.php';   // expects: db handle, sff_db(), env(), log_line()

// ----- Read + validate request -----
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

$raw = file_get_contents('php://input') ?: '';
$req = json_decode($raw, true);
if (!is_array($req)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_json']);
    exit;
}

$bookingRef = isset($req['booking_ref']) ? trim((string)$req['booking_ref']) : '';
$sessionId  = isset($req['session_id'])  ? trim((string)$req['session_id'])  : '';
$choice     = isset($req['choice'])      ? trim((string)$req['choice'])      : '';

if ($bookingRef === '' && $sessionId === '') {
    http_response_code(400);
    echo json_encode(['error' => 'missing_booking_identifier']);
    exit;
}
if (!in_array($choice, ['accepted', 'declined', 'closed'], true)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_choice']);
    exit;
}

// ----- Load config (config/upgrade.yml) -----
$cfgPath = __DIR__ . '/../config/upgrade.yml';
$cfg = parse_upgrade_yaml($cfgPath);

if (!$cfg['enabled']) {
    // Kill switch: record the click but do not handoff.
    echo json_encode(['result' => 'declined', 'reason' => 'upgrade_disabled']);
    exit;
}

// ----- Load booking from SQLite -----
$db = sff_db();
$stmt = $db->prepare(
    'SELECT id, ref, name, phone, email, pickup_slug, dropoff_slug, pickup_at,
            pax, bags, vehicle_class, fare_aud, status, upgrade_choice
     FROM bookings
     WHERE ref = :ref OR stripe_session_id = :sid
     LIMIT 1'
);
$stmt->execute([':ref' => $bookingRef, ':sid' => $sessionId]);
$b = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$b) {
    http_response_code(404);
    echo json_encode(['error' => 'booking_not_found']);
    exit;
}
if ($b['status'] !== 'confirmed' && $b['status'] !== 'upgrade_offered') {
    // CLAUDE.md §15: modal is post-confirmation only.
    http_response_code(409);
    echo json_encode(['error' => 'booking_not_confirmed', 'status' => $b['status']]);
    exit;
}
if ($b['upgrade_choice']) {
    // Idempotent — return the prior outcome rather than re-handing-off.
    echo json_encode(['result' => $b['upgrade_choice'] === 'accepted' ? 'fulfilled' : 'declined', 'idempotent' => true]);
    exit;
}

// ----- Declined / closed: record + exit -----
if ($choice === 'declined' || $choice === 'closed') {
    $upd = $db->prepare(
        'UPDATE bookings SET upgrade_choice = :c, upgrade_offered_at = COALESCE(upgrade_offered_at, CURRENT_TIMESTAMP)
         WHERE id = :id'
    );
    $upd->execute([':c' => 'declined', ':id' => $b['id']]);
    echo json_encode(['result' => 'declined']);
    exit;
}

// ----- Accepted: validate threshold + excluded route -----
$fare = (float)$b['fare_aud'];
if ($fare < (float)$cfg['threshold_aud']) {
    http_response_code(409);
    echo json_encode(['error' => 'fare_below_threshold']);
    exit;
}
$routeKey = $b['pickup_slug'] . '__' . $b['dropoff_slug'];
if (in_array($routeKey, $cfg['excluded_routes'], true)) {
    echo json_encode(['result' => 'unfulfilled', 'reason' => 'route_excluded']);
    exit;
}

// ----- POST to Lux Move handoff endpoint -----
$apiKey = getenv($cfg['luxmove_api_key_env']) ?: '';
$payload = [
    'source'         => 'sff_taxi',
    'source_ref'     => $b['ref'],
    'pickup_slug'    => $b['pickup_slug'],
    'dropoff_slug'   => $b['dropoff_slug'],
    'pickup_at'      => $b['pickup_at'],
    'pax'            => (int)$b['pax'],
    'bags'           => (int)$b['bags'],
    'fare_locked_aud'=> $fare,
    'customer_name'  => $b['name'],
    'customer_phone' => $b['phone'],
    'customer_email' => $b['email'],
];

$handoff = post_json($cfg['luxmove_endpoint'], $payload, $apiKey, 8);

if ($handoff['status'] === 200 && !empty($handoff['body']['booking_ref'])) {
    // Fulfilled — mark booking upgraded, store Lux Move ref, drop from SFF dispatch.
    $luxRef = (string)$handoff['body']['booking_ref'];
    $upd = $db->prepare(
        'UPDATE bookings
         SET upgrade_choice = "accepted",
             upgrade_offered_at = COALESCE(upgrade_offered_at, CURRENT_TIMESTAMP),
             luxmove_handoff_ref = :lux,
             status = "upgraded"
         WHERE id = :id'
    );
    $upd->execute([':lux' => $luxRef, ':id' => $b['id']]);

    log_line("upgrade_fulfilled ref={$b['ref']} luxmove_ref={$luxRef} fare={$fare}");
    echo json_encode(['result' => 'fulfilled', 'luxmove_handoff_ref' => $luxRef]);
    exit;
}

// ----- Lux Move could not fulfil (503 / network / bad response) -----
// CLAUDE.md §15 fallback: keep upgrade_choice NULL, log to upgrade_attempts,
// leave taxi booking intact, send the unfulfilled SMS.
$reason = $handoff['status'] === 503 ? 'no_vehicle_available'
        : ($handoff['status'] === 0  ? 'network_error'
        : 'handoff_error_' . $handoff['status']);

$ins = $db->prepare(
    'INSERT INTO upgrade_attempts(booking_ref, attempted_at, result, error_message)
     VALUES (:ref, CURRENT_TIMESTAMP, :result, :err)'
);
$ins->execute([
    ':ref'    => $b['ref'],
    ':result' => 'unfulfilled',
    ':err'    => $reason,
]);

send_unfulfilled_sms($b['phone'], $b['ref'], $cfg['unfulfilled_sms_template']);

log_line("upgrade_unfulfilled ref={$b['ref']} reason={$reason}");
echo json_encode(['result' => 'unfulfilled', 'reason' => $reason]);
exit;


// =====================================================================
// Helpers
// =====================================================================

/**
 * Minimal YAML reader for the small config/upgrade.yml shape. Avoids a
 * runtime YAML dependency since the config is shallow and operator-edited.
 */
function parse_upgrade_yaml(string $path): array {
    $out = [
        'enabled'                  => true,
        'threshold_aud'            => 80,
        'typical_vehicles_copy'    => [],
        'excluded_routes'          => [],
        'luxmove_endpoint'         => '',
        'luxmove_api_key_env'      => 'LUXMOVE_HANDOFF_KEY',
        'unfulfilled_sms_template' => '',
    ];
    if (!is_readable($path)) return $out;

    $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $listKey = null;
    foreach ($lines as $line) {
        if (preg_match('/^\s*#/', $line)) continue;
        if (preg_match('/^\s+-\s+"?([^"]*)"?$/', $line, $m) && $listKey) {
            $out[$listKey][] = trim($m[1]);
            continue;
        }
        if (preg_match('/^([a-z_]+):\s*(.*)$/i', $line, $m)) {
            $key = $m[1]; $val = trim($m[2]);
            if ($val === '' || $val === '[]') {
                $listKey = $val === '[]' ? null : $key;
                if ($val === '[]') $out[$key] = [];
                else $out[$key] = [];
                continue;
            }
            $listKey = null;
            $val = trim($val, "\"'");
            if ($val === 'true')  { $out[$key] = true; continue; }
            if ($val === 'false') { $out[$key] = false; continue; }
            if (is_numeric($val)) { $out[$key] = $val + 0; continue; }
            $out[$key] = $val;
        }
    }
    return $out;
}

function post_json(string $url, array $payload, string $apiKey, int $timeoutSec): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeoutSec,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . $apiKey,
            'X-Source: sff_taxi',
        ],
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    $body = $resp === false ? null : json_decode((string)$resp, true);
    return ['status' => $resp === false ? 0 : $code, 'body' => is_array($body) ? $body : []];
}

function send_unfulfilled_sms(string $phone, string $ref, string $template): void {
    if ($phone === '' || $template === '') return;
    $msg = str_replace('{ref}', $ref, $template);
    // Operator's existing SMS gateway lives in /api/lib/sms.php — fail-quiet
    // if absent so the upgrade flow never blocks on SMS infra.
    $smsLib = __DIR__ . '/lib/sms.php';
    if (is_readable($smsLib)) {
        require_once $smsLib;
        if (function_exists('sff_send_sms')) {
            try { sff_send_sms($phone, $msg); } catch (Throwable $e) { log_line('sms_fail ' . $e->getMessage()); }
        }
    } else {
        log_line("sms_skipped (lib missing) phone={$phone} msg={$msg}");
    }
}
