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
$payStatus = $session['payment_status'] ?? '';

if (!$sessionId || !is_array($meta) || empty($meta['quote_ref'])) {
    log_line('webhook: missing session id or metadata.quote_ref');
    http_response_code(200);   // ack — Stripe shouldn't retry malformed
    echo 'ok';
    exit;
}

// State guard (LMC pattern, ported 2026-05-19): only create a booking when
// money has actually cleared. `checkout.session.completed` ALSO fires for
// async payment methods (BPAY, bank transfer) with payment_status='unpaid'
// — we'll get `checkout.session.async_payment_succeeded` later. For our
// card-only full-fare prepayment flow this is defensive, not load-bearing.
if ($payStatus !== 'paid') {
    log_line("webhook: ignoring session {$sessionId} — payment_status={$payStatus} (will reprocess on async_payment_succeeded)");
    http_response_code(200);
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

// Expired-quote guard. The quote can in theory go stale between Stripe
// checkout creation and webhook delivery (max ~24h per quotes.expires_at).
// Still confirm the booking — the customer paid — but log it so the operator
// can spot abnormal cases.
if (strtotime((string)$q['expires_at']) < time()) {
    log_line("webhook: WARN quote {$q['ref']} was expired at confirmation (expires_at={$q['expires_at']}); proceeding anyway since customer paid");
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
        ':name'      => (!empty($meta['name']) ? $meta['name']
                        : (!empty($session['customer_details']['name'])
                            ? $session['customer_details']['name'] : '(unknown)')),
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
$emailName = !empty($meta['name']) ? $meta['name'] : (string)($session['customer_details']['name'] ?? '');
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
            ['idempotency_key' => 'bk:' . $bookingRef, 'bcc' => [ env('BOOKING_BCC') ?: 'shakeel_bd@hotmail.com' ]]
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

// ---- Upgrade SMS follow-up (CLAUDE.md §15 — fares ≥ A$80 only) ----
// Sends a single SMS to the customer with a link to /upgrade.html. The page
// calls /api/upgrade-handoff.php on yes/no — which, if LUXMOVE_HANDOFF_KEY is
// set, fires the real Lux Move handoff; otherwise it writes upgrade_attempts
// rows the operator handles manually. Graceful stub when Twilio FROM number
// not yet configured: logs the message, doesn't send.
$UPGRADE_FARE_FLOOR = 80;
if ((int)$q['fare_aud'] >= $UPGRADE_FARE_FLOOR) {
    $upgradePhone = (string)($meta['phone'] ?? '');
    $upgradeRouteShort = ($names[$q['pickup_slug']]  ?? $q['pickup_slug']) . ' → '
                       . ($names[$q['dropoff_slug']] ?? $q['dropoff_slug']);
    $upgradeUrl  = "https://sydneyfixedfaretaxi.com/upgrade.html?ref={$bookingRef}";
    $upgradeBody =
        "Sydney Fixed Fare Taxi: your A\${$q['fare_aud']} {$upgradeRouteShort} booking is confirmed (#{$bookingRef}). "
      . "Premium hire car may be free for your time slot — Lexus SUV, Audi or similar. Same locked fare, no extra cost. "
      . "Tap to claim: {$upgradeUrl}";

    $twSid   = env('TWILIO_ACCOUNT_SID');
    $twTok   = env('TWILIO_AUTH_TOKEN');
    $twFrom  = (string)env('TWILIO_FROM_NUMBER');
    // Treat bare "+61" (just the country prefix) as unset — that's the placeholder.
    $twReady = $twSid && $twTok && $twFrom && $twFrom !== '+61' && strlen($twFrom) >= 8;

    if (!$upgradePhone) {
        log_line("upgrade_sms_skipped ref={$bookingRef} reason=no_phone_in_metadata");
    } elseif (!$twReady) {
        log_line("upgrade_sms_stubbed ref={$bookingRef} phone={$upgradePhone} fare={$q['fare_aud']} (TWILIO_FROM_NUMBER not configured — would have sent:)\n{$upgradeBody}");
    } else {
        $ch = curl_init("https://api.twilio.com/2010-04-01/Accounts/{$twSid}/Messages.json");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_USERPWD        => $twSid . ':' . $twTok,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query([
                'From' => $twFrom,
                'To'   => $upgradePhone,
                'Body' => $upgradeBody,
            ]),
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
        ]);
        $smsResp = curl_exec($ch);
        $smsStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($smsStatus >= 200 && $smsStatus < 300) {
            log_line("upgrade_sms_sent ref={$bookingRef} phone={$upgradePhone}");
        } else {
            log_line("upgrade_sms_failed ref={$bookingRef} status={$smsStatus} resp=" . substr((string)$smsResp, 0, 200));
        }
    }
} else {
    log_line("upgrade_sms_skipped ref={$bookingRef} fare={$q['fare_aud']} below_floor={$UPGRADE_FARE_FLOOR}");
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
// Deposit-to-lock model (2026-06-21): metro customers pay a deposit online and the
// driver COLLECTS the balance on the day; regional pays in full (distance-gated, same
// helper + distance as book.php) so the driver collects nothing. balance 0 = paid full.
$wh_fare    = (int)$q['fare_aud'];
$wh_deposit = sff_deposit_aud($wh_fare, (float)($q['distance_km'] ?? 0));
$wh_balance = max(0, $wh_fare - $wh_deposit);
$wh_collect = $wh_balance > 0
    ? "COLLECT A\${$wh_balance} from passenger (A\${$wh_deposit} deposit paid)"
    : "PAID IN FULL — collect nothing";
$dispatchMsg =
    "[SFF TAXI] Booking #{$bookingRef} · {$local} · "
  . ($names[$q['pickup_slug']]  ?? $q['pickup_slug']) . " → "
  . ($names[$q['dropoff_slug']] ?? $q['dropoff_slug']) . "\n"
  . "{$q['pax']} pax · {$q['bags']} bag · A\${$wh_fare} fixed · "
  . $wh_collect . " · "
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

// ---- Operator notification: PAID & confirmed (email the bookings inbox) ----
try {
    require_once __DIR__ . '/lib/resend.php';
    $opRoute = ($names[$q['pickup_slug']] ?? $q['pickup_slug']) . ' → '
             . ($names[$q['dropoff_slug']] ?? $q['dropoff_slug']);
    $rT = htmlspecialchars((string)$opRoute, ENT_QUOTES, 'UTF-8');
    $wL = htmlspecialchars((string)$local, ENT_QUOTES, 'UTF-8');
    $nm = htmlspecialchars((string)($emailName ?: ($meta['name'] ?? '')), ENT_QUOTES, 'UTF-8');
    $ph = htmlspecialchars((string)($meta['phone'] ?? ''), ENT_QUOTES, 'UTF-8');
    $em = htmlspecialchars((string)($emailTo ?? ''), ENT_QUOTES, 'UTF-8');
    $pax = (int)$q['pax']; $bags = (int)$q['bags']; $fare = (int)$q['fare_aud'];
    $opHtml = "<h2 style=\"margin:0 0 4px\">🟢 PAID &amp; confirmed — allocate the car</h2>"
        . "<table cellpadding=\"6\" style=\"border-collapse:collapse;font-size:15px\">"
        . "<tr><td><strong>Booking</strong></td><td>#{$bookingRef}</td></tr>"
        . "<tr><td><strong>Route</strong></td><td>{$rT}</td></tr>"
        . "<tr><td><strong>When</strong></td><td>{$wL}</td></tr>"
        . "<tr><td><strong>Fare</strong></td><td>A\${$fare} fixed — " . ($wh_balance > 0 ? "A\${$wh_deposit} deposit PAID, driver collects A\${$wh_balance}" : "PAID IN FULL, driver collects nothing") . "</td></tr>"
        . "<tr><td><strong>Passengers</strong></td><td>{$pax} pax &middot; {$bags} bag(s)</td></tr>"
        . "<tr><td><strong>Name</strong></td><td>{$nm}</td></tr>"
        . "<tr><td><strong>Phone</strong></td><td>{$ph}</td></tr>"
        . "<tr><td><strong>Email</strong></td><td>{$em}</td></tr>"
        . "</table>"
        . "<p style=\"margin-top:10px;color:#157347\"><strong>Payment received</strong> — also dispatched to the driver group.</p>";
    sff_notify_operator("PAID #{$bookingRef} - {$opRoute} - A\${$fare}", $opHtml);
} catch (Throwable $e) {
    log_line("webhook: operator_notify_failed ref={$bookingRef}: " . $e->getMessage());
}

http_response_code(200);
echo 'ok';
