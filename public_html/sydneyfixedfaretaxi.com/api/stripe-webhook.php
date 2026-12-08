<?php
/**
 * api/stripe-webhook.php — Stripe webhook handler.
 *
 * Verifies Stripe-Signature header against STRIPE_WEBHOOK_SECRET, then on
 * `checkout.session.completed` events:
 *   1. Looks up the quote
 *   2. Inserts a booking row (UNIQUE on stripe_session_id makes re-deliveries
 *      idempotent — duplicate inserts fail silently and we still return 200)
 *   3. Sends the customer a confirmation email via Resend
 *   4. Dispatches via Telegram (stubbed: logs the message until the bot
 *      token + group ID are populated in .env)
 *
 * Stripe will retry on non-2xx, so we ALWAYS return 200 unless the signature
 * itself is bad. Internal failures are logged, not surfaced.
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/resend.php';

$raw = file_get_contents('php://input') ?: '';
$sig = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
$whsec = env('STRIPE_WEBHOOK_SECRET');

if (!$whsec) {
    log_line('webhook: STRIPE_WEBHOOK_SECRET missing');
    http_response_code(500);
    echo 'misconfigured';
    exit;
}

// ---- Verify signature ----
// Header shape: "t=<unix>,v1=<hex>,v0=..."
$parts = [];
foreach (explode(',', $sig) as $pair) {
    if (strpos($pair, '=') !== false) {
        [$k, $v] = explode('=', $pair, 2);
        $parts[trim($k)] = trim($v);
    }
}
$ts = $parts['t'] ?? null;
$v1 = $parts['v1'] ?? null;
if (!$ts || !$v1) {
    log_line('webhook: missing t or v1 in Stripe-Signature header');
    http_response_code(400);
    echo 'bad_signature_header';
    exit;
}
// Reject events older than 5 minutes (replay protection)
if (abs(time() - (int)$ts) > 300) {
    log_line("webhook: timestamp drift {$ts} vs " . time());
    http_response_code(400);
    echo 'timestamp_drift';
    exit;
}
$expected = hash_hmac('sha256', $ts . '.' . $raw, $whsec);
if (!hash_equals($expected, $v1)) {
    log_line('webhook: signature mismatch');
    http_response_code(400);
    echo 'signature_mismatch';
    exit;
}

// ---- Parse event ----
$event = json_decode($raw, true);
if (!is_array($event) || !isset($event['type'])) {
    log_line('webhook: invalid event JSON');
    http_response_code(200);   // ack so Stripe doesn't retry junk
    echo 'ok';
    exit;
}
$type = $event['type'];
log_line("webhook: received {$type}");

if ($type !== 'checkout.session.completed') {
    // Acknowledge but no action for events we don't handle today.
    http_response_code(200);
    echo 'ok';
    exit;
}

$session   = $event['data']['object'] ?? [];
$sessionId = $session['id'] ?? '';
$meta      = $session['metadata'] ?? [];

if (!$sessionId || !is_array($meta) || empty($meta['quote_ref'])) {
    log_line('webhook: missing session id or metadata.quote_ref');
    http_response_code(200);   // ack — Stripe shouldn't retry malformed
    echo 'ok';
    exit;
}

$db = sff_db();

// Idempotency check — webhook may be re-delivered.
$stmt = $db->prepare("SELECT ref FROM bookings WHERE stripe_session_id = :sid LIMIT 1");
$stmt->execute([':sid' => $sessionId]);
$existing = $stmt->fetch();
if ($existing) {
    log_line("webhook: booking already exists for session {$sessionId} (ref={$existing['ref']})");
    http_response_code(200);
    echo 'ok';
    exit;
}

// Pull quote — denormalised fields go into the booking row.
$stmt = $db->prepare("SELECT * FROM quotes WHERE ref = :ref LIMIT 1");
$stmt->execute([':ref' => $meta['quote_ref']]);
$q = $stmt->fetch();
if (!$q) {
    log_line("webhook: quote {$meta['quote_ref']} not found");
    http_response_code(200);
    echo 'ok';
    exit;
}

$bookingRef = gen_ref('B');
$now = gmdate('Y-m-d\TH:i:s\Z');

try {
    $ins = $db->prepare("
        INSERT INTO bookings (
            ref, quote_ref, name, phone, email, notes,
            pickup_slug, dropoff_slug, pickup_at, pax, bags, vehicle_class,
            fare_aud, stripe_session_id, status, created_at, confirmed_at
        ) VALUES (
            :ref, :qref, :name, :phone, :email, :notes,
            :pickup, :dropoff, :pickup_at, :pax, :bags, :vc,
            :fare, :sid, 'confirmed', :now, :now
        )
    ");
    $ins->execute([
        ':ref'       => $bookingRef,
        ':qref'      => $q['ref'],
        ':name'      => $meta['name']  ?? '(unknown)',
        ':phone'     => $meta['phone'] ?? '',
        ':email'     => $meta['email'] ?? ($session['customer_details']['email'] ?? ''),
        ':notes'     => $meta['notes'] ?? null,
        ':pickup'    => $q['pickup_slug'],
        ':dropoff'   => $q['dropoff_slug'],
        ':pickup_at' => $q['pickup_at'],
        ':pax'       => (int)$q['pax'],
        ':bags'      => (int)$q['bags'],
        ':vc'        => $q['vehicle_class'],
        ':fare'      => (int)$q['fare_aud'],
        ':sid'       => $sessionId,
        ':now'       => $now,
    ]);
} catch (PDOException $e) {
    // UNIQUE on stripe_session_id — race with another concurrent delivery.
    log_line("webhook: insert failed (likely concurrent re-delivery): " . $e->getMessage());
    http_response_code(200);
    echo 'ok';
    exit;
}

log_line("webhook: booking {$bookingRef} confirmed for session {$sessionId}");

// ---- Customer confirmation email ----
$emailTo   = $meta['email'] ?? ($session['customer_details']['email'] ?? '');
$emailName = $meta['name']  ?? '';
if ($emailTo) {
    $loc = load_locations();
    $names = [];
    foreach ($loc['suburbs'] as $s)      $names[$s['slug']] = $s['name'];
    foreach ($loc['destinations'] as $d) $names[$d['slug']] = $d['short'];
    $routeText = ($names[$q['pickup_slug']] ?? $q['pickup_slug']) . ' → '
               . ($names[$q['dropoff_slug']] ?? $q['dropoff_slug']);

    try {
        $emailResult = sff_send_template_email(
            $emailTo,
            "Booking confirmed #{$bookingRef} · Sydney Fixed Fare Taxi",
            'booking-confirmation',
            [
                'booking_ref'   => $bookingRef,
                'customer_name' => $emailName,
                'route'         => $routeText,
                'pickup_at'     => $q['pickup_at'],
                'pax'           => (int)$q['pax'],
                'bags'          => (int)$q['bags'],
                'vehicle_class' => $q['vehicle_class'],
                'fare_aud'      => (int)$q['fare_aud'],
            ],
            ['idempotency_key' => 'bk:' . $bookingRef]
        );
        if (!empty($emailResult['ok'])) {
            log_line("webhook: confirmation email sent to {$emailTo} (resend id={$emailResult['id']})");
        } else {
            log_line("webhook: confirmation email failed to {$emailTo}: " . ($emailResult['error'] ?? 'unknown'));
        }
    } catch (Throwable $e) {
        log_line("webhook: confirmation email exception: " . $e->getMessage());
    }
}

// ---- Telegram dispatch (stub when token blank) ----
$tgToken   = env('TELEGRAM_BOT_TOKEN');
$tgChat    = env('TELEGRAM_DRIVER_GROUP_ID');
$loc       = $loc ?? load_locations();
$names     = $names ?? [];
if (!$names) {
    foreach ($loc['suburbs'] as $s)      $names[$s['slug']] = $s['name'];
    foreach ($loc['destinations'] as $d) $names[$d['slug']] = $d['short'];
}
$pickupAt = $q['pickup_at'];
try {
    $local = (new DateTime($pickupAt, new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('Australia/Sydney'))
        ->format('Y-m-d H:i');
} catch (Throwable $e) {
    $local = $pickupAt;
}
$dispatchMsg =
    "[SFF TAXI] Booking #{$bookingRef} · {$local} · "
  . ($names[$q['pickup_slug']]  ?? $q['pickup_slug']) . " → "
  . ($names[$q['dropoff_slug']] ?? $q['dropoff_slug']) . "\n"
  . "{$q['pax']} pax · {$q['bags']} bag · A\${$q['fare_aud']} fixed · "
  . ($meta['phone'] ?? '');

if ($tgToken && $tgChat) {
    $ch = curl_init("https://api.telegram.org/bot{$tgToken}/sendMessage");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'chat_id' => $tgChat,
            'text'    => $dispatchMsg,
        ]),
        CURLOPT_TIMEOUT        => 8,
    ]);
    $tgResp = curl_exec($ch);
    $tgStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    log_line("webhook: telegram dispatch status={$tgStatus}");
} else {
    log_line("webhook: TELEGRAM stubbed (token/group missing) — would send:\n{$dispatchMsg}");
}

http_response_code(200);
echo 'ok';
