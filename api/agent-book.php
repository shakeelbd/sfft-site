<?php
/**
 * api/agent-book.php — booking endpoint for the Retell AI voice agent.
 *
 * Mirrors /api/book.php BUT:
 *   - Auth via AGENT_API_KEY (Bearer OR X-Agent-Key)
 *   - SMS verified-token gate REMOVED (Retell agent verifies the caller's
 *     phone/identity by speaking to them — OTP is redundant and impractical
 *     over a voice call)
 *   - Fake-AU-mobile prefilter STAYS (cheap defence against typo / bot calls)
 *   - Honeypot REMOVED (agent doesn't see hidden form fields)
 *   - No IP rate-limit (trusted caller); daily per-key ceiling applies
 *   - Stripe Checkout metadata gets `source=retell_agent` so we can tell
 *     web bookings from voice bookings in reporting
 *
 * Request (JSON):
 *   { ref, name, phone, email, notes? }
 *
 * Response (200):
 *   {
 *     checkout_url,    // URL to SMS to the caller — they pay on their phone
 *     session_id,
 *     deposit_aud,
 *     sms_text         // pre-baked text the agent can send via Retell/Twilio
 *   }
 *
 * Errors:
 *   401 unauthorized
 *   400 invalid_au_mobile / invalid_email / missing fields
 *   404 quote_not_found
 *   410 quote_expired
 *   429 agent_daily_limit
 *   500 server_misconfigured  (Stripe key missing)
 *   502 stripe_unreachable / stripe_error
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

const AGENT_DAILY_BOOK_CAP = 200;

// Retell sometimes sends `name` as a structured object (e.g. {first_name,
// last_name}) instead of a plain string, depending on the function-call
// schema. A bare (string) cast on an array silently produces the literal
// string "Array" (PHP's "Array to string conversion") — this was reaching
// the manual-dispatch notes/booking record verbatim (operator 2026-09-24
// incident: booking Q5WCFYHS had name="Array"). Unpack it properly instead.
function agentbook_name_from(mixed $raw): string {
    if (is_string($raw)) return trim($raw);
    if (is_array($raw)) {
        if (isset($raw['first_name']) || isset($raw['last_name'])) {
            return trim((string)($raw['first_name'] ?? '') . ' ' . (string)($raw['last_name'] ?? ''));
        }
        if (isset($raw['full_name']) && is_string($raw['full_name'])) return trim($raw['full_name']);
        if (isset($raw['name']) && is_string($raw['name'])) return trim($raw['name']);
        return trim(implode(' ', array_filter($raw, 'is_scalar')));
    }
    return '';
}

function agent_auth_or_die(): void {
    $expected = (string) (env('AGENT_API_KEY') ?? '');
    if ($expected === '') {
        log_line('agent-book: AGENT_API_KEY missing in .env');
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
if (!rate_limit_check('agent_book_daily', AGENT_DAILY_BOOK_CAP, 86400)) {
    record_attempt('agent_book_daily_cap', ['ip' => $ip]);
    json_response(['error' => 'agent_daily_limit'], 429);
}

// Diagnostic logging — same as agent-quote.php, helps debug Retell payload shape
$raw_body_for_log = file_get_contents('php://input') ?: '';
record_attempt('agent_book_raw', [
    'ip' => $ip,
    'body_len' => strlen($raw_body_for_log),
    'body' => substr($raw_body_for_log, 0, 500),
]);

$req = read_json_body();
// Retell's tool-call format posts {"call":{...},"name":"create_booking","args":{...}}
// — the top-level "name" is the FUNCTION name, NOT the customer name. So we must
// NOT gate the unwrap on isset($req['name']) (that collision sent EVERY booking down
// the manual-dispatch path → "manual_dispatch_requires_name_phone_email"; fixed
// 2026-06-09). Always unwrap when a recognised argument wrapper is present; if the
// payload is already flat, none match and $req is left as-is.
foreach (['args', 'arguments', 'parameters', 'params', 'function_arguments', 'input', 'data'] as $wrapper) {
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

$ref   = trim((string)($req['ref']   ?? ''));
$name  = agentbook_name_from($req['name'] ?? '');
$phone = trim((string)($req['phone'] ?? ''));
$email = trim((string)($req['email'] ?? ''));
$notes = trim((string)($req['notes'] ?? ''));

// MANUAL DISPATCH path — when Niki couldn't get a fare quote (e.g. unknown
// suburb, immediate pickup, system error), we let her create the booking
// WITHOUT a ref. Notes capture all the trip details. Operator's team leader
// rings the customer back to quote + lock in manually.
$is_manual_dispatch = ($ref === '' || stripos($ref, 'manual') !== false);

if (!$is_manual_dispatch && ($ref === '' || $name === '' || $phone === '' || $email === '')) {
    json_response(['error' => 'ref, name, phone, email are required'], 400);
}
if ($is_manual_dispatch && ($name === '' || $phone === '' || $email === '')) {
    json_response(['error' => 'manual_dispatch_requires_name_phone_email'], 400);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response(['error' => 'invalid email'], 400);
}

$phone_norm = normalize_au_phone($phone);
if (is_obviously_fake_au_phone($phone_norm)) {
    record_attempt('agent_book_fakephone', ['ip' => $ip, 'phone' => $phone]);
    json_response(['error' => 'invalid_au_mobile'], 400);
}

$db = sff_db();

if ($is_manual_dispatch) {
    // No quote → create a placeholder quote row so the booking has something
    // to reference. The team leader fills in real pickup/dropoff/fare on callback.
    $placeholder_ref = gen_ref('Q');
    $now_utc = gmdate('Y-m-d\TH:i:s\Z');
    $expires_at = gmdate('Y-m-d\TH:i:s\Z', time() + 7 * 86400);  // 7 days for manual flow
    $db->prepare("INSERT INTO quotes (ref, pickup_slug, dropoff_slug, pickup_at, pax, bags,
                                       vehicle_class, fare_aud, distance_km, duration_min,
                                       created_at, expires_at)
                  VALUES (:ref, 'manual', 'manual', :now, 1, 0, 'sedan', 0, 0, 0, :now, :exp)")
       ->execute([':ref' => $placeholder_ref, ':now' => $now_utc, ':exp' => $expires_at]);
    $q = [
        'ref' => $placeholder_ref,
        'pickup_slug' => 'manual', 'dropoff_slug' => 'manual',
        'pickup_at' => $now_utc, 'pax' => 1, 'bags' => 0,
        'vehicle_class' => 'sedan', 'fare_aud' => 0,
        'expires_at' => $expires_at,
    ];
    // Make sure notes start with the MANUAL_DISPATCH flag so dispatch can spot it
    if (stripos($notes, 'MANUAL_DISPATCH') === false && stripos($notes, 'MANUAL DISPATCH') === false) {
        $notes = 'MANUAL_DISPATCH_REQUIRED — voice agent could not auto-quote. ' . $notes;
    }
    log_line("agent-book MANUAL_DISPATCH ref={$placeholder_ref} phone={$phone_norm} name={$name}");
    // Manual dispatch has NO fare → do NOT create a Stripe session or a $0 pay
    // link (that "manual -> manual is A$0, pay in full" SMS was nonsense). Capture
    // the booking intent for the team leader and return a no-payment response, so
    // the agent tells the caller "team leader will ring back" (operator 2026-06-09).
    //
    // CRITICAL FIX (operator 2026-09-24 incident): this branch used to
    // json_response()+exit with NO operator alert at all — Niki told the
    // caller "a team leader will ring back" but nobody was ever notified, so
    // nobody actually called back. Telegram + operator SMS now fire here,
    // mirroring the auto-quoted path below. Best-effort — must never block
    // the response back to the voice agent.
    try {
        $mdBody = "[SFF TAXI] 🔴 MANUAL DISPATCH NEEDED {$placeholder_ref} (phone/Niki) — "
            . "could not auto-quote. Name: {$name} · Phone: {$phone_norm} · Email: {$email}\n"
            . "Details: " . substr($notes, 0, 500) . "\nCall the customer back ASAP — Niki told them a team leader would ring.";
        sff_telegram_notify($mdBody);
        // Email the operator directly too (operator 2026-09-24: a Niki booking
        // request arrived with no email/text). Goes to shakeel_bd@hotmail.com.
        require_once __DIR__ . '/lib/resend.php';
        $mdHtml = "<h2 style=\"margin:0 0 8px\">🔴 Niki booking request — call the customer back</h2>"
            . "<p>Niki could not give a price, so nothing was quoted or paid. Ring the customer to confirm the fare.</p>"
            . "<table cellpadding=\"6\" style=\"border-collapse:collapse;font-size:15px\">"
            . "<tr><td><strong>Name</strong></td><td>" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "</td></tr>"
            . "<tr><td><strong>Phone</strong></td><td>" . htmlspecialchars($phone_norm, ENT_QUOTES, 'UTF-8') . "</td></tr>"
            . "<tr><td><strong>Email</strong></td><td>" . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') . "</td></tr>"
            . "<tr><td><strong>Details</strong></td><td>" . nl2br(htmlspecialchars(substr($notes, 0, 800), ENT_QUOTES, 'UTF-8')) . "</td></tr>"
            . "<tr><td><strong>Ref</strong></td><td>" . htmlspecialchars($placeholder_ref, ENT_QUOTES, 'UTF-8') . "</td></tr>"
            . "</table>";
        $mdMail = sff_notify_operator("Niki booking request {$placeholder_ref} - call back {$name} {$phone_norm}", $mdHtml);
        if (empty($mdMail['ok'])) {
            log_line("agent-book manual_dispatch_operator_email_failed ref={$placeholder_ref}: " . json_encode($mdMail));
        }
        $opSms = env('OPERATOR_SMS') ?: '+61480782608';
        $mdSmsRes = sff_send_sms($opSms, $mdBody);
        if (empty($mdSmsRes['ok'])) {
            log_line("agent-book manual_dispatch_operator_sms_failed ref={$placeholder_ref}: " . ($mdSmsRes['error'] ?? '?'));
        }
    } catch (Throwable $e) {
        log_line("agent-book manual_dispatch_notify_failed ref={$placeholder_ref}: " . $e->getMessage());
    }
    record_attempt('agent_book_manual_dispatch', [
        'ip' => $ip, 'ref' => $placeholder_ref, 'phone' => $phone_norm,
        'name' => $name, 'email' => $email, 'notes' => substr($notes, 0, 300),
    ]);
    json_response([
        'manual_dispatch' => true,
        'ref'             => $placeholder_ref,
        'checkout_url'    => null,
        'amount_aud'      => 0,
        'sms_text'        => '',
        'message'         => 'Manual dispatch captured — no fare yet, no payment link sent. Tell the caller a supervisor will ring them back shortly to confirm the fare and lock the booking, and that in the meantime they can also book online at sydneyfixedfaretaxi.com.',
    ]);
} else {
    $stmt = $db->prepare("SELECT * FROM quotes WHERE ref = :ref LIMIT 1");
    $stmt->execute([':ref' => $ref]);
    $q = $stmt->fetch();
    if (!$q)                                          json_response(['error' => 'quote_not_found'], 404);
    if (strtotime((string)$q['expires_at']) < time()) json_response(['error' => 'quote_expired'], 410);
}

$stripeSk = env('STRIPE_SECRET_KEY');
if (!$stripeSk) json_response(['error' => 'stripe_not_configured'], 500);

// FULL-PAYMENT model (operator 2026-06-24): the caller pays the FULL fixed fare via
// the Stripe link to confirm. sff_deposit_aud() now always returns the full fare, so
// balance == 0 and $isDeposit is false. Lockstep with book.php.
$fareAud     = max(0, (int)$q['fare_aud']);
$depositAud  = sff_deposit_aud($fareAud, (float)($q['distance_km'] ?? 0));
$balanceAud  = max(0, $fareAud - $depositAud);
$isDeposit   = $balanceAud > 0;   // always false under full-payment; kept for back-compat.
// NO-PREPAY model (operator 2026-06-29): metro jobs are CONFIRMED on booking and
// dispatched immediately — the customer pays the driver on the day, the Stripe link
// is optional. REGIONAL (>80 km) KEEPS full prepay: a no-show strands a driver hours
// out, so we still require payment before dispatch. Mirrors book.php intent.
$isRegional  = ((float)($q['distance_km'] ?? 0)) > 80.0;
$siteOrigin  = 'https://sydneyfixedfaretaxi.com';
$successUrl  = $siteOrigin . '/confirm.html?session={CHECKOUT_SESSION_ID}';
$cancelUrl   = $siteOrigin . '/book.html?ref=' . urlencode($ref) . '&cancelled=1';

$loc = load_locations();
$names = [];
foreach ($loc['suburbs']      as $s) $names[$s['slug']] = $s['name'];
foreach ($loc['destinations'] as $d) $names[$d['slug']] = $d['short'];
$routeText = ($names[$q['pickup_slug']]  ?? $q['pickup_slug']) . ' -> '
           . ($names[$q['dropoff_slug']] ?? $q['dropoff_slug']);

$cap = function($v, int $n = 500): string { return substr((string)$v, 0, $n); };

$lineItemName = $cap("Sydney Fixed Fare Taxi — fixed fare · {$routeText}", 250);
$lineItemDesc = $cap("Your A\${$fareAud} fixed fare, paid in full to confirm your booking. No meter, no surge, nothing more to pay on the day.", 1000);

$params = [
    'mode'        => 'payment',
    'success_url' => $successUrl,
    'cancel_url'  => $cancelUrl,

    'customer_email' => $cap($email, 254),
    'payment_intent_data[statement_descriptor_suffix]' => 'SFF TAXI',

    'line_items[0][price_data][currency]'                  => 'aud',
    'line_items[0][price_data][product_data][name]'        => $lineItemName,
    'line_items[0][price_data][product_data][description]' => $lineItemDesc,
    'line_items[0][price_data][unit_amount]'               => (string)($fareAud * 100),
    'line_items[0][quantity]'                              => '1',

    'metadata[brand]'         => 'sff_taxi',
    'metadata[source]'        => 'retell_agent',
    'metadata[quote_ref]'     => $cap($q['ref'], 500),
    'metadata[fare_aud]'      => (string)$q['fare_aud'],
    'metadata[deposit_aud]'   => (string)$depositAud,
    'metadata[balance_aud]'   => (string)$balanceAud,
    'metadata[pickup_slug]'   => $cap($q['pickup_slug'], 500),
    'metadata[dropoff_slug]'  => $cap($q['dropoff_slug'], 500),
    'metadata[pickup_at]'     => $cap($q['pickup_at'], 500),
    'metadata[pax]'           => (string)$q['pax'],
    'metadata[bags]'          => (string)$q['bags'],
    'metadata[vehicle_class]' => $cap($q['vehicle_class'], 500),
    'metadata[name]'          => $cap($name, 500),
    'metadata[phone]'         => $cap($phone_norm, 32),
    'metadata[email]'         => $cap($email, 254),
    'metadata[notes]'         => $cap($notes, 500),
];

$ch = curl_init('https://api.stripe.com/v1/checkout/sessions');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_USERPWD        => $stripeSk . ':',
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query($params, '', '&'),
    CURLOPT_TIMEOUT        => 15,
    CURLOPT_HTTPHEADER     => ['Stripe-Version: 2024-06-20'],
]);
$body = curl_exec($ch);
$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
curl_close($ch);

if ($body === false || $err) {
    log_line("agent-book stripe_curl_error: $err");
    json_response(['error' => 'stripe_unreachable'], 502);
}
$data = json_decode($body, true);
if (!is_array($data)) {
    log_line("agent-book stripe_invalid_json: " . substr($body, 0, 200));
    json_response(['error' => 'stripe_invalid_response'], 502);
}
if ($status >= 400 || isset($data['error'])) {
    $msg = $data['error']['message'] ?? 'unknown';
    log_line("agent-book stripe_error [$status]: $msg");
    json_response(['error' => 'stripe_error', 'detail' => $msg], 502);
}

$checkoutUrl = $data['url'];

// Branded SHORT pay-link (operator 2026-06-11): text sydneyfixedfaretaxi.com/
// pay.php?ref=… (302-redirects to Stripe) — short + trustworthy, NOT a giant raw
// cs_live URL that reads as a scam and scares cautious customers off. Mirrors
// book.php. Store the Stripe URL keyed by ref so pay.php can look it up + redirect.
$payLink = $checkoutUrl;
try {
    $db->exec("CREATE TABLE IF NOT EXISTS pay_links (ref TEXT PRIMARY KEY, url TEXT NOT NULL, name TEXT, phone TEXT, email TEXT, created_at TEXT NOT NULL)");
    $db->prepare("INSERT OR REPLACE INTO pay_links (ref, url, name, phone, email, created_at) VALUES (:r, :u, :n, :p, :e, :c)")
       ->execute([':r' => $ref, ':u' => $checkoutUrl, ':n' => $name, ':p' => $phone_norm, ':e' => $email, ':c' => gmdate('Y-m-d\TH:i:s\Z')]);
    $payLink = $siteOrigin . '/pay.php?ref=' . urlencode($ref);
} catch (Throwable $e) {
    log_line("agent-book pay_links store failed ref={$ref}: " . $e->getMessage());
}

$smsText = $isRegional
    ? "Sydney Fixed Fare Taxi — your fixed fare for {$routeText} is A\${$fareAud}. As this is a long-distance trip we confirm it with full payment via our secure Stripe link: {$payLink} — booking ref {$ref}. Need to change anything? Call 02 5301 0062."
    : "Sydney Fixed Fare Taxi: your booking {$ref} is CONFIRMED — {$routeText}, A\${$fareAud} fixed. Pay for your ride securely to lock it in — quick and easy: {$payLink}. Questions? Call 02 5301 0062.";

// SEND the SMS ourselves via Twilio. Retell does NOT auto-send a function's
// returned text, so phone bookings were silently never texting the customer the
// fare + pay link (fixed 2026-06-11; mirrors book.php). This is the "fixed fare
// sent to the phone" step — it must fire here, not rely on the agent.
require_once __DIR__ . '/lib/twilio_sms.php';
$smsRes = sff_send_sms($phone_norm, $smsText);
if (empty($smsRes['ok'])) {
    log_line("agent-book confirm_sms_failed ref={$ref} status={$smsRes['status']} err={$smsRes['error']}");
}

// ALSO email the confirmation + secure Stripe pay link (mirrors book.php — phone
// bookings were texting but never emailing; fixed 2026-06-11).
require_once __DIR__ . '/lib/resend.php';
$nameSafe  = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
$urlSafe   = htmlspecialchars($payLink, ENT_QUOTES, 'UTF-8');
$routeSafe = htmlspecialchars($routeText, ENT_QUOTES, 'UTF-8');
$payRowHtml = $isRegional
    ? "<p>As this is a long-distance trip, we confirm your booking with <strong>full payment of A\${$fareAud}</strong> via the secure Stripe link below — nothing to settle on the day.</p>"
    : "<p>✅ <strong>Your booking is confirmed.</strong> Pay for your ride securely below to lock in your fixed fare — it only takes a few seconds, with nothing more to pay on the day.</p>";
$payBtnLabel = $isRegional ? "Pay now via secure Stripe link" : "Pay for my ride — A\${$fareAud}";
$emailSubject = $isRegional ? "Pay to confirm your Sydney Fixed Fare Taxi booking" : "Your Sydney Fixed Fare Taxi booking is confirmed";
$emailHtml = "<p>Hi {$nameSafe},</p>"
    . "<p>Your fixed fare for <strong>{$routeSafe}</strong> is <strong>A\${$fareAud}</strong> — no meter, no surge.</p>"
    . $payRowHtml
    . "<p>Booking reference: <strong>{$ref}</strong> (quote this if you call us).</p>"
    . "<p style=\"margin:24px 0;\"><a href=\"{$urlSafe}\" style=\"background:#0e1116;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600;\">{$payBtnLabel}</a></p>"
    . "<p>The price you're quoted is the price you pay. Free cancellation more than 60 minutes before pickup.</p>"
    . "<p>Need to change or cancel this booking? Call <strong>02 5301 0062</strong>.</p>"
    . "<p>— Sydney Fixed Fare Taxi</p>";
@include_once __DIR__ . '/lib/email_layout.php';
if (function_exists('sff_email_wrap')) { $emailHtml = sff_email_wrap($emailHtml); }  // branded header/footer
$mailRes = sff_send_email($email, $emailSubject, $emailHtml, null, ['bcc' => [ env('BOOKING_BCC') ?: 'shakeel_bd@hotmail.com' ]]);
if (empty($mailRes['ok'])) {
    log_line("agent-book confirm_email_failed ref={$ref} detail=" . substr(json_encode($mailRes), 0, 200));
}

// ---- Operator notification (email the bookings inbox) — phone/Niki bookings
// also ping the operator so every lead is visible. Best-effort. ----
try {
    $whenLocal = (string)($q['pickup_at'] ?? '');
    if ($whenLocal !== '') {
        try {
            $whenLocal = (new DateTime($whenLocal, new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('Australia/Sydney'))->format('D j M Y, g:i A');
        } catch (Throwable $e) { /* keep raw */ }
    }
    $rT = htmlspecialchars((string)$routeText, ENT_QUOTES, 'UTF-8');
    $wL = htmlspecialchars((string)$whenLocal, ENT_QUOTES, 'UTF-8');
    $nm = htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8');
    $ph = htmlspecialchars((string)$phone_norm, ENT_QUOTES, 'UTF-8');
    $em = htmlspecialchars((string)$email, ENT_QUOTES, 'UTF-8');
    $pl = htmlspecialchars((string)$payLink, ENT_QUOTES, 'UTF-8');
    $pax = (int)($q['pax'] ?? 0); $bags = (int)($q['bags'] ?? 0);
    // 0 pax = parcel/package delivery, no passenger (operator 2026-09-23).
    $paxTag = $pax > 0 ? ($pax . 'pax') : 'PARCEL (no passenger)';
    $paxRow = $pax > 0 ? "{$pax} pax &middot; {$bags} bag(s)" : "Parcel/package delivery &middot; {$bags} item(s), no passenger";
    $opHead = $isRegional
        ? "<h2 style=\"margin:0 0 4px\">🟡 New regional booking (phone) — pay link sent</h2><p style=\"color:#555;margin:0 0 14px\">Long-distance via phone/Niki. Awaiting full payment before dispatch.</p>"
        : "<h2 style=\"margin:0 0 4px\">🟢 CONFIRMED BOOKING (phone) — DISPATCH NOW</h2><p style=\"color:#555;margin:0 0 14px\">Booked via phone/Niki. Pay-for-ride link sent to the customer to pay online. Allocate a car now.</p>";
    $opFareNote = $isRegional ? "full prepay" : "pay driver / optional prepay";
    $opHtml = $opHead
        . "<table cellpadding=\"6\" style=\"border-collapse:collapse;font-size:15px\">"
        . "<tr><td><strong>Route</strong></td><td>{$rT}</td></tr>"
        . "<tr><td><strong>When</strong></td><td>{$wL}</td></tr>"
        . "<tr><td><strong>Fare</strong></td><td>A\${$fareAud} fixed ({$opFareNote})</td></tr>"
        . "<tr><td><strong>Passengers</strong></td><td>{$paxRow}</td></tr>"
        . "<tr><td><strong>Name</strong></td><td>{$nm}</td></tr>"
        . "<tr><td><strong>Phone</strong></td><td>{$ph}</td></tr>"
        . "<tr><td><strong>Email</strong></td><td>{$em}</td></tr>"
        . "<tr><td><strong>Ref</strong></td><td>{$ref}</td></tr>"
        . "</table>"
        . "<p style=\"margin-top:14px\"><a href=\"{$pl}\" style=\"font-weight:700;color:#0e1116;\">→ Open payment link</a></p>";
    sff_notify_operator("Booking request {$ref} (phone) - {$routeText} - A\${$fareAud}", $opHtml);

    // Operator SMS alert IN ADDITION to the email (operator directive
    // 2026-06-16): email to a young domain is unreliable at Hotmail, so text the
    // operator line too so a phone/Niki booking is never missed. Best-effort.
    $opSms = env('OPERATOR_SMS') ?: '+61480782608';
    // NO-PREPAY model (operator 2026-06-29): metro = confirmed on booking, dispatch
    // now, customer pays driver (optional prepay link). REGIONAL (>80km) keeps full
    // prepay before dispatch so a no-show never strands a driver hours out.
    $opSmsBody = $isRegional
        ? "[SFF TAXI] REGIONAL BOOKING {$ref} (phone): {$routeText} - A\${$fareAud} fixed - {$paxTag}/{$bags}bag(s) - pickup {$whenLocal} - customer {$phone_norm}. FULL PREPAY - pay-link sent, do NOT dispatch until paid. Pay link: {$payLink}"
        : "[SFF TAXI] ✅ CONFIRMED {$ref} (phone) — DISPATCH NOW: {$routeText} - A\${$fareAud} - {$paxTag}/{$bags}bag(s) - pickup {$whenLocal} - customer {$phone_norm}. Pay-for-ride link sent to customer to pay online. Pay link: {$payLink}";
    $opSmsRes = sff_send_sms($opSms, $opSmsBody);
    if (empty($opSmsRes['ok'])) {
        log_line("agent-book operator_sms_failed ref={$ref}: " . ($opSmsRes['error'] ?? '?'));
    }
    // Telegram ping (reliable, free, independent of Twilio) — same alert text.
    sff_telegram_notify($opSmsBody . "\nPay link: " . $pl);
} catch (Throwable $e) {
    log_line("agent-book operator_notify_failed ref={$ref}: " . $e->getMessage());
}

record_attempt('agent_book_ok', [
    'ip' => $ip, 'ref' => $ref, 'session' => $data['id'],
    'fare' => $q['fare_aud'], 'route' => "{$q['pickup_slug']}->{$q['dropoff_slug']}",
    'sms_ok' => (bool)($smsRes['ok'] ?? false),
    'email_ok' => !empty($mailRes['ok']),
]);

json_response([
    'checkout_url' => $checkoutUrl,
    'session_id'   => $data['id'],
    'amount_aud'   => $fareAud,      // full fixed fare charged online (no deposit)
    'deposit_aud'  => $fareAud,      // back-compat: equals the full fare under full-payment
    'balance_aud'  => 0,             // nothing collected on the day — paid in full
    'fare_aud'     => $fareAud,      // full fixed fare
    'sms_ok'       => (bool)($smsRes['ok'] ?? false),
    'email_ok'     => !empty($mailRes['ok']),
    'email_err'    => $mailRes['error'] ?? null,
    'sms_text'     => $smsText,
]);
