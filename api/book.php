<?php
/**
 * api/book.php — POST: tie contact details to a quote, create a Stripe Checkout
 * session, and return the checkout URL for the browser to redirect to.
 *
 * Request (JSON body):
 *   { ref, name, phone, email, notes? }
 *
 * Response (200):
 *   { checkout_url, session_id, deposit_aud }
 *
 * Stripe Checkout is created in `payment` mode with a one-time price
 * (price_data inline — no pre-created Product/Price required). Metadata on the
 * session lets the webhook reconstruct the booking later.
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'method_not_allowed'], 405);
}

$req = read_json_body();
$ref            = trim((string)($req['ref']            ?? ''));
$name           = trim((string)($req['name']           ?? ''));
$phone          = trim((string)($req['phone']          ?? ''));
$email          = trim((string)($req['email']          ?? ''));
$notes          = trim((string)($req['notes']          ?? ''));
$verifiedToken  = trim((string)($req['verified_token'] ?? ''));
$honeypot       = trim((string)($req['company']  ?? ''))
                . trim((string)($req['website']  ?? ''))
                . trim((string)($req['url']      ?? ''));
$ip             = client_ip();

// Honeypot (CLAUDE.md §21): three fields trigger silent reject (LMC pattern).
if ($honeypot !== '') {
    record_attempt('book_honeypot', ['ip' => $ip]);
    json_response(['error' => 'invalid_request'], 400);
}

// Rate limit: 5 booking attempts per IP per hour
if (!rate_limit_check('book_ip:' . $ip, 5, 3600)) {
    record_attempt('book_ratelimit_ip', ['ip' => $ip]);
    json_response(['error' => 'rate_limit'], 429);
}

// `name` is optional: the homepage contact-gated form collects phone + email
// only. Stripe Checkout collects the cardholder name and the webhook falls back
// to it (customer_details.name) when metadata.name is empty.
if ($ref === '' || $phone === '' || $email === '') {
    json_response(['error' => 'ref, phone, email are required'], 400);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response(['error' => 'invalid email'], 400);
}

// Verified-phone gate (CLAUDE.md §21): the customer's phone must have been
// confirmed via Twilio Verify (api/sms-verify.php → api/sms-verify-check.php)
// before book.php will create a Stripe Checkout session. Re-enabled 2026-05-19
// after Twilio creds were borrowed from the shared Lux Move Twilio account
// (Verify Services are account-scoped, not domain-scoped).
$phone_norm = normalize_au_phone($phone);
if (is_obviously_fake_au_phone($phone_norm)) {
    record_attempt('book_fakephone', ['ip' => $ip, 'phone' => $phone]);
    json_response(['error' => 'invalid_au_mobile'], 400);
}

// ====================================================================
// TEMPORARY (2026-06-01, operator-approved): SMS phone verification is
// RELAXED so end-to-end booking can be tested before Twilio is connected.
// The basic fake-number check above STILL runs. Re-enable the full Twilio
// Verify gate the moment Twilio is live — set SMS_VERIFY_REQUIRED=1 in .env
// (no code change needed), or flip the default below back to true.
// See memory: session_state_2026_06_01 / sms_verify_temporarily_relaxed.
// ====================================================================
$SMS_VERIFY_REQUIRED = (env('SMS_VERIFY_REQUIRED') === '1');  // default OFF until Twilio
if ($SMS_VERIFY_REQUIRED && !verified_phone_token_check($verifiedToken, $phone_norm)) {
    record_attempt('book_unverified_phone', ['ip' => $ip, 'phone' => $phone_norm]);
    json_response(['error' => 'phone_not_verified'], 403);
}

$db = sff_db();
$stmt = $db->prepare("SELECT * FROM quotes WHERE ref = :ref LIMIT 1");
$stmt->execute([':ref' => $ref]);
$q = $stmt->fetch();
if (!$q) json_response(['error' => 'quote_not_found'], 404);
if (strtotime($q['expires_at']) < time()) {
    json_response(['error' => 'quote_expired'], 410);
}

// ---- Build Stripe Checkout session ----
$stripeSk = env('STRIPE_SECRET_KEY');
if (!$stripeSk) json_response(['error' => 'stripe_not_configured'], 500);

// FULL-PAYMENT model (operator 2026-06-24): the deposit-to-lock test is reverted —
// the customer pays the FULL fixed fare online via the Stripe link to confirm.
// sff_deposit_aud() now always returns the full fare, so balance == 0 and $isDeposit
// is false (kept for back-compat; the ternaries below collapse to the full-pay path).
$fareAud     = max(0, (int)$q['fare_aud']);
$depositAud  = sff_deposit_aud($fareAud, (float)($q['distance_km'] ?? 0));
$balanceAud  = max(0, $fareAud - $depositAud);
$isDeposit   = $balanceAud > 0;   // always false under full-payment.
// NO-PREPAY model (operator 2026-06-29): metro jobs are CONFIRMED on booking and
// dispatched immediately — the customer pays the driver on the day, the Stripe link
// is optional. REGIONAL (>80 km) KEEPS full prepay before dispatch: a no-show strands
// a driver hours out. Mirrors agent-book.php.
$isRegional  = ((float)($q['distance_km'] ?? 0)) > 80.0;
$siteOrigin  = 'https://sydneyfixedfaretaxi.com';
$successUrl  = $siteOrigin . '/confirm.html?session={CHECKOUT_SESSION_ID}';
$cancelUrl   = $siteOrigin . '/book.html?ref=' . urlencode($ref) . '&cancelled=1';

// Compose route summary for the line item description
$loc = load_locations();
$names = [];
foreach ($loc['suburbs'] as $s)      $names[$s['slug']] = $s['name'];
foreach ($loc['destinations'] as $d) $names[$d['slug']] = $d['short'];
$routeText = ($names[$q['pickup_slug']] ?? $q['pickup_slug']) . ' → '
           . ($names[$q['dropoff_slug']] ?? $q['dropoff_slug']);

// Stripe metadata caps: 500 chars per value, 50 keys max (LMC pattern ported
// 2026-05-19). Wrap every value with substr to avoid "Metadata too long" 422s.
$cap = function($v, int $n = 500): string { return substr((string)$v, 0, $n); };

// Stripe product_data fields have their own limits (name ≤250, description ≤1000).
$lineItemName = $cap("Sydney Fixed Fare Taxi — fixed fare · {$routeText}", 250);
$lineItemDesc = $cap("Your A\${$fareAud} fixed fare, paid in full. No meter, no surge, nothing more to pay on the day.", 1000);

// Stripe API expects form-encoded body; build it carefully.
$params = [
    'mode'        => 'payment',
    'success_url' => $successUrl,
    'cancel_url'  => $cancelUrl,

    'customer_email' => $cap($email, 254),
    'payment_intent_data[statement_descriptor_suffix]' => 'SFF TAXI',

    'line_items[0][price_data][currency]'                  => 'aud',
    'line_items[0][price_data][product_data][name]'        => $lineItemName,
    'line_items[0][price_data][product_data][description]' => $lineItemDesc,
    'line_items[0][price_data][unit_amount]'               => (string)($depositAud * 100),
    'line_items[0][quantity]'                              => '1',

    'metadata[brand]'         => 'sff_taxi',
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
    'metadata[phone]'         => $cap($phone, 32),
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
    log_line("book.php stripe_curl_error: $err");
    json_response(['error' => 'stripe_unreachable'], 502);
}
$data = json_decode($body, true);
if (!is_array($data)) {
    log_line("book.php stripe_invalid_json: " . substr($body, 0, 200));
    json_response(['error' => 'stripe_invalid_response'], 502);
}
if ($status >= 400 || isset($data['error'])) {
    $msg = $data['error']['message'] ?? 'unknown';
    log_line("book.php stripe_error [$status]: $msg");
    json_response(['error' => 'stripe_error', 'detail' => $msg], 502);
}

$checkoutUrl = (string)($data['url'] ?? '');

// ---- Branded short pay-link (operator 2026-06-07) ----
// The texted/emailed link points at OUR domain (sydneyfixedfaretaxi.com/pay.php
// ?ref=…) which 302-redirects to Stripe — short + trustworthy, not a long raw
// cs_live URL that reads as a scam. The on-page "Pay now" button still uses the
// direct checkout URL. Store the Stripe URL keyed by quote ref so pay.php can
// redirect to it.
$payLink = $checkoutUrl;
if ($checkoutUrl !== '') {
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS pay_links (ref TEXT PRIMARY KEY, url TEXT NOT NULL, name TEXT, phone TEXT, email TEXT, created_at TEXT NOT NULL)");
        $db->prepare("INSERT OR REPLACE INTO pay_links (ref, url, name, phone, email, created_at) VALUES (:r, :u, :n, :p, :e, :c)")
           ->execute([':r' => $ref, ':u' => $checkoutUrl, ':n' => $name, ':p' => $phone_norm, ':e' => $email, ':c' => gmdate('Y-m-d\TH:i:s\Z')]);
        $payLink = $siteOrigin . '/pay.php?ref=' . urlencode($ref);
    } catch (Throwable $e) {
        log_line("book.php pay_links store failed ref={$ref}: " . $e->getMessage());
        // keep $payLink = raw $checkoutUrl as a safe fallback
    }
}

// ---- Confirmation text + email with the pay link (operator 2026-06-06) ----
// Full-payment model: the customer pays the FULL fixed fare via this link. Texted
// from the branded "SydneyFFT" sender + emailed via Resend. Best-effort — a send
// failure must NOT block the booking (book.html also redirects to Stripe).
if ($checkoutUrl !== '') {
    require_once __DIR__ . '/lib/twilio_sms.php';
    require_once __DIR__ . '/lib/resend.php';

    $smsBody = $isRegional
        ? "Sydney Fixed Fare Taxi — your fixed fare for {$routeText} is A\${$fareAud}. As this is a long-distance trip we confirm it with full payment via our secure link: {$payLink} — booking ref {$ref}. Questions? Call 02 5301 0062."
        : "Sydney Fixed Fare Taxi: your booking {$ref} is CONFIRMED — {$routeText}, A\${$fareAud} fixed. "
          . "Pay for your ride securely to lock it in — quick and easy: {$payLink}. "
          . "Questions? Call 02 5301 0062.";
    $smsRes = sff_send_sms($phone_norm, $smsBody);
    if (!$smsRes['ok']) {
        log_line("book.php confirm_sms_failed ref={$ref} status={$smsRes['status']} err={$smsRes['error']}");
    }

    $nameSafe = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $urlSafe  = htmlspecialchars($payLink, ENT_QUOTES, 'UTF-8');
    $routeSafe = htmlspecialchars($routeText, ENT_QUOTES, 'UTF-8');
    $payRowHtml = $isRegional
        ? "<p>As this is a long-distance trip, we confirm your booking with <strong>full payment of A\${$fareAud}</strong> via the secure link below — nothing to settle on the day.</p>"
        : "<p>✅ <strong>Your booking is confirmed.</strong> Pay for your ride securely below to lock in your fixed fare — it only takes a few seconds, with nothing more to pay on the day.</p>";
    $payBtnLabel = $isRegional ? "Pay A\${$fareAud} now to confirm" : "Pay for my ride — A\${$fareAud}";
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
        log_line("book.php confirm_email_failed ref={$ref} detail=" . substr(json_encode($mailRes), 0, 200));
    }

    // ---- Operator notification (email the bookings inbox) — so the operator
    // sees every booking request the moment it's created and can chase unpaid
    // leads. Best-effort; never blocks the booking. Telegram is future. ----
    try {
        $whenLocal = (string)$q['pickup_at'];
        try {
            $whenLocal = (new DateTime((string)$q['pickup_at'], new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('Australia/Sydney'))->format('D j M Y, g:i A');
        } catch (Throwable $e) { /* keep raw */ }
        $rT = htmlspecialchars((string)$routeText, ENT_QUOTES, 'UTF-8');
        $wL = htmlspecialchars((string)$whenLocal, ENT_QUOTES, 'UTF-8');
        $nm = htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8');
        $ph = htmlspecialchars((string)$phone_norm, ENT_QUOTES, 'UTF-8');
        $em = htmlspecialchars((string)$email, ENT_QUOTES, 'UTF-8');
        $pl = htmlspecialchars((string)$payLink, ENT_QUOTES, 'UTF-8');
        $pax = (int)($q['pax'] ?? 0); $bags = (int)($q['bags'] ?? 0);
        // 0 pax = parcel/package delivery, no passenger (operator 2026-09-23).
        // Label it plainly everywhere a driver/operator sees pax count so a
        // "0pax" job never reads as a data error.
        $paxTag = $pax > 0 ? ($pax . 'pax') : 'PARCEL (no passenger)';
        $paxRow = $pax > 0 ? "{$pax} pax &middot; {$bags} bag(s)" : "Parcel/package delivery &middot; {$bags} item(s), no passenger";
        $opHead = $isRegional
            ? "<h2 style=\"margin:0 0 4px\">🟡 New regional booking (web) — pay link sent</h2><p style=\"color:#555;margin:0 0 14px\">Long-distance trip. Awaiting full payment before dispatch.</p>"
            : "<h2 style=\"margin:0 0 4px\">🟡 New booking request — pay link sent</h2><p style=\"color:#555;margin:0 0 14px\">Awaiting full payment. Do NOT dispatch until paid.</p>";
        $opFareNote = $isRegional ? "full prepay" : "full prepay - pay link sent";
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
        sff_notify_operator("Booking request {$ref} - {$routeText} - A\${$fareAud}", $opHtml);

        // Telegram ping (reliable, free — Hotmail email to a young domain is flaky).
        // FULL-PAYMENT model (operator 2026-06-24): every job is full-prepay before
        // dispatch — pay-link sent, do NOT dispatch until the payment webhook fires.
        // Mirrors agent-book.php.
        $tgBody = $isRegional
            ? "[SFF TAXI] REGIONAL BOOKING {$ref} (web): {$routeText} - A\${$fareAud} fixed - {$paxTag}/{$bags}bag(s) - pickup {$whenLocal} - customer {$phone_norm}. FULL PREPAY - pay-link sent, do NOT dispatch until paid."
            : "[SFF TAXI] BOOKING REQUEST {$ref} (web): {$routeText} - A\${$fareAud} fixed - {$paxTag}/{$bags}bag(s) - pickup {$whenLocal} - customer {$phone_norm}. FULL PREPAY - pay link sent, do NOT dispatch until paid.";
        sff_telegram_notify($tgBody . "\nPay link: " . $payLink);

        // Operator SMS alert IN ADDITION to the email (operator directive
        // 2026-06-16): Hotmail junks/drops mail from this young sending domain,
        // so text the operator line too so a booking is never missed. Twilio is
        // already wired (customer OTP + pay-link SMS). Best-effort; never blocks.
        $opSms = env('OPERATOR_SMS') ?: '+61480782608';
        $opSmsBody = $isRegional
            ? "[SFF TAXI] REGIONAL {$ref}: {$routeText} - A\${$fareAud} - {$paxTag}/{$bags}bag(s) - pickup {$whenLocal} - customer {$phone_norm}. FULL PREPAY - do NOT dispatch until paid. Pay link: {$payLink}"
            : "[SFF TAXI] BOOKING REQUEST {$ref}: {$routeText} - A\${$fareAud} - {$paxTag}/{$bags}bag(s) - pickup {$whenLocal} - customer {$phone_norm}. FULL PREPAY - pay link sent, do NOT dispatch until paid. Pay link: {$payLink}";
        $opSmsRes = sff_send_sms($opSms, $opSmsBody);
        if (empty($opSmsRes['ok'])) {
            log_line("book.php operator_sms_failed ref={$ref}: " . ($opSmsRes['error'] ?? '?'));
        }
        // Telegram ping (reliable, free, independent of Twilio) — same alert text.
        sff_telegram_notify($opSmsBody . "\nPay link: " . $pl);
    } catch (Throwable $e) {
        log_line("book.php operator_notify_failed ref={$ref}: " . $e->getMessage());
    }
}

record_attempt('book_ok', [
    'ip'       => $ip,
    'ref'      => $ref,
    'session'  => $data['id'] ?? '',
    'fare'     => $fareAud,
    'sms_ok'   => isset($smsRes)  ? (bool)($smsRes['ok'] ?? false)   : null,
    'email_ok' => isset($mailRes) ? !empty($mailRes['ok'])           : null,
]);

json_response([
    'checkout_url' => $data['url'],
    'session_id'   => $data['id'],
    'amount_aud'   => $fareAud,   // full fixed fare charged (no deposit)
    'deposit_aud'  => $fareAud,   // back-compat: legacy callers read deposit_aud; now equals the full fare
]);
