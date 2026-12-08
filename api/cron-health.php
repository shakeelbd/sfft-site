<?php
/**
 * api/cron-health.php — ALWAYS-ON server-side morning health check.
 *
 * Runs on the GoDaddy server (24/7, has .env, can email via Resend and probe
 * the live site from inside the network — not firewalled against itself). This
 * is the safety net for when the operator's Mac is off/asleep: the daily email
 * fires regardless of any local machine.
 *
 * Trigger (cPanel → Cron Jobs), once a day, e.g. 7:07am:
 *   wget -q -O /dev/null "https://sydneyfixedfaretaxi.com/api/cron-health.php?key=YOURKEY"
 *   (or PHP CLI: /usr/local/bin/php /home/USER/public_html/api/cron-health.php)
 *
 * Web access is gated by ?key= == CRON_HEALTH_KEY in .env (stops random abuse).
 * CLI runs are always allowed (no public exposure). Read-only — never books,
 * charges, or sends OTPs.
 */
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/resend.php';

$IS_CLI = (php_sapi_name() === 'cli');
if (!$IS_CLI) {
    $want = (string) env('CRON_HEALTH_KEY', '');
    $got  = (string) ($_GET['key'] ?? '');
    if ($want === '' || !hash_equals($want, $got)) {
        http_response_code(403);
        header('Content-Type: text/plain');
        echo "forbidden";
        exit;
    }
    header('Content-Type: text/plain; charset=utf-8');
}

$SITE = 'https://sydneyfixedfaretaxi.com';
$red = 0; $yellow = 0; $lines = [];

function ln(string $emoji, string $msg): void { global $lines; $lines[] = "$emoji $msg"; }
function bad(string $sev, string $msg): void {
    global $red, $yellow; if ($sev === 'red') { $red++; ln('🔴', $msg); } else { $yellow++; ln('🟡', $msg); }
}

/** POST/GET a live endpoint; returns [http_code, body]. */
function probe(string $url, ?string $json = null): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($json !== null) {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $json);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$code, (string) $body];
}

// --- 1. Live pricing: hero route (Bankstown → Domestic) must be A$109 ---
[$c, $b] = probe("$SITE/api/route-fare.php",
    '{"pickup":{"text":"Bankstown NSW"},"dropoff":{"text":"Domestic Airport"},"pax":1,"vehicle_class":"sedan","when_mode":"now"}');
if ($c === 200 && strpos($b, '"fare_aud":109') !== false) ln('✅', 'Live pricing OK (hero A$109)');
else bad('red', "Live pricing FAILED (http $c) — " . substr($b, 0, 100));

// --- 1b. Hornsby premium flat fare (added 2026-09-27) — must be $190 sedan at ANY
// hour, no day/night surcharge. Regression guard for api/config.php::sff_competitive_fixed_fares().
[$c, $b] = probe("$SITE/api/route-fare.php",
    '{"pickup":{"text":"Hornsby"},"dropoff":{"text":"Sydney Airport T1"},"pax":1,"vehicle_class":"sedan","when_mode":"now"}');
if ($c === 200 && strpos($b, '"sedan":190') !== false) ln('✅', 'Hornsby premium flat fare OK ($190 sedan)');
else bad('red', "Hornsby premium fare REGRESSED (http $c) — " . substr($b, 0, 100));

// --- 1c. North Shore/Hills/Northern Beaches route pages live (added 2026-09-27) ---
// Spot-check one suburb promoted from EXTRA_SUBURBS to SUBURBS tonight — catches a
// silent deploy failure (an earlier FTP attempt tonight dropped mid-transfer and
// left these 404 despite the script reporting success).
$rp = @file_get_contents("$SITE/routes/turramurra-to-sydney-airport/");
if ($rp !== false && stripos($rp, 'Turramurra') !== false) ln('✅', 'Turramurra route page live');
else bad('red', 'Turramurra route page missing/404 — a deploy for the North Shore batch may have failed silently');

// --- 2. Vehicle-bump margin guards (CLAUDE.md §22.5, operator rule 2026-06-19) ---
// Two guards on the highest-margin (international-airport) route:
//   (a) strict-dest bump — 2 pax → T1 must be SUV, not sedan (each pax ≈ 1 large
//       + 1 carry, a sedan-priced airport run is the margin leak).
//   (b) maxi trigger — 5 pax → T1 must be People Mover.
// NOTE 2026-07-24: 3–4 pax → SUV (NOT maxi) since the operator's 2026-06-19
// people+dest rule (route-fare.php:209-218). The old "3 pax → maxi" assertion
// here was a STALE FALSE-RED (matched the superseded 2026-06-08 rule) — corrected.
[$c, $b] = probe("$SITE/api/route-fare.php",
    '{"pickup":{"text":"Parramatta NSW"},"dropoff":{"text":"Sydney International Airport T1"},"pax":2,"vehicle_class":"sedan","when_mode":"now"}');
if (strpos($b, '"vehicle_class":"suv"') !== false) ln('✅', '2-pax→T1 bumps sedan→SUV (strict-dest margin rule intact)');
else bad('red', "Strict-dest SUV bump REGRESSED — 2pax→T1 not SUV: " . substr($b, 0, 100));
[$c, $b] = probe("$SITE/api/route-fare.php",
    '{"pickup":{"text":"Parramatta NSW"},"dropoff":{"text":"Sydney International Airport T1"},"pax":5,"vehicle_class":"sedan","when_mode":"now"}');
if (strpos($b, '"vehicle_class":"maxi"') !== false) ln('✅', '5-pax→T1 bumps to People Mover (maxi trigger intact)');
else bad('red', "Maxi trigger REGRESSED — 5pax→T1 not maxi: " . substr($b, 0, 100));

// --- 3. Booking endpoint alive ---
// With the OTP gate enforced (SMS_VERIFY_REQUIRED=1, the desired state) book.php
// rejects an unverified probe with phone_not_verified BEFORE it ever looks up the
// quote — so a 403 phone_not_verified is a HEALTHY response: it proves both that
// book.php is alive AND that the anti-fake-booking gate is working. The legacy
// quote_not_found path (gate off) still counts as alive too.
[$c, $b] = probe("$SITE/api/book.php", '{"ref":"QCRONHEALTH","phone":"0480782608","email":"health@check.local"}');
if (strpos($b, 'phone_not_verified') !== false) ln('✅', 'book.php alive (OTP gate enforced)');
elseif (strpos($b, 'quote_not_found') !== false) ln('✅', 'book.php alive');
else bad('red', "book.php FAILED (http $c) — " . substr($b, 0, 100));

// --- 4. Branded pay-link resolves ---
[$c, $b] = probe("$SITE/pay.php?ref=QCRONHEALTH");
if (stripos($b, 'Sydney Fixed Fare Taxi') !== false) ln('✅', '/pay.php shortlink resolves');
else bad('red', "/pay.php shortlink broken (http $c)");

// --- 5. Critical secrets present on server ---
$missing = [];
foreach (['GOOGLE_MAPS_SERVER_KEY','STRIPE_SECRET_KEY','STRIPE_WEBHOOK_SECRET','RESEND_API_KEY','TWILIO_ACCOUNT_SID'] as $k) {
    if ((string) env($k, '') === '') $missing[] = $k;
}
if (!$missing) ln('✅', 'All critical .env keys present');
else bad('red', 'MISSING .env keys: ' . implode(', ', $missing));

// --- 5b. Twilio account ACTUALLY active (billing/suspension guard) ---
// The shared "Lux Move Chauffeurs" Twilio account has silently suspended for
// billing TWICE (2026-06-29, 2026-07-22), each time killing every booking at the
// OTP gate for ~3 weeks before anyone noticed. Checking the env key is present
// (check 5) does NOT catch this — the key is fine, the ACCOUNT is suspended.
// This probes Twilio's live account status so a suspension alerts same-day.
$twSid = (string) env('TWILIO_ACCOUNT_SID', '');
$twTok = (string) env('TWILIO_AUTH_TOKEN', '');
if ($twSid !== '' && $twTok !== '') {
    $ch = curl_init("https://api.twilio.com/2010-04-01/Accounts/$twSid.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
        CURLOPT_USERPWD => "$twSid:$twTok",
    ]);
    $twBody = (string) curl_exec($ch);
    $twCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $twStatus = '';
    if ($twCode === 200) {
        $twJson = json_decode($twBody, true);
        $twStatus = is_array($twJson) ? (string) ($twJson['status'] ?? '') : '';
    }
    if ($twCode === 200 && $twStatus === 'active') {
        ln('✅', 'Twilio account active (OTP sends will succeed)');
    } elseif ($twCode === 401) {
        bad('red', 'Twilio REJECTED (HTTP 401) — account suspended for billing or bad token. THIS silently kills every booking at the OTP gate. Clear Twilio billing NOW + enable auto-recharge.');
    } elseif ($twCode === 200) {
        bad('red', "Twilio account status is '$twStatus' (not active) — OTP sends will fail, bookings blocked at phone-verify. Clear the account status in the Twilio console.");
    } else {
        bad('red', "Twilio account probe failed (HTTP $twCode) — verify OTP sends are working.");
    }
} else {
    bad('yellow', 'Twilio SID/token not both set — cannot probe account status');
}

// --- 6. Recent booking activity (storage logs) ---
$balog = __DIR__ . '/../storage/booking_attempts.log';
if (is_readable($balog)) {
    $tail = array_slice(@file($balog, FILE_IGNORE_NEW_LINES) ?: [], -400);
    $lastQuote = ''; $lastBook = '';
    foreach ($tail as $row) {
        if (strpos($row, 'routefare_quote') !== false) $lastQuote = substr($row, 0, 20);
        if (strpos($row, 'book_ok') !== false)         $lastBook  = substr($row, 0, 20);
    }
    ln('ℹ️', 'Last quote: ' . ($lastQuote ?: 'none in window') . ' · last book_ok: ' . ($lastBook ?: 'none in window'));
} else {
    bad('yellow', 'booking_attempts.log not readable');
}

// --- 7. SMS-verify gate state ---
$gate = (string) env('SMS_VERIFY_REQUIRED', '');
if ($gate === '1') ln('✅', 'SMS verify gate ON');
else bad('yellow', 'SMS verify gate OFF (SMS_VERIFY_REQUIRED not = 1)');

// --- Assemble + send ---
$overall = $red > 0 ? '🔴 RED' : ($yellow > 0 ? '🟡 YELLOW' : '🟢 GREEN');
$emoji   = $red > 0 ? '🔴' : ($yellow > 0 ? '🟡' : '🟢');
$date    = (new DateTime('now', new DateTimeZone('Australia/Sydney')))->format('Y-m-d');
$html  = "<h2>SFFT Server Health — $date</h2><p><b>Overall: $overall</b> &nbsp; (server-side cron, always-on)</p><ul>";
foreach ($lines as $l) $html .= '<li>' . htmlspecialchars($l) . '</li>';
$html .= "</ul><p style='color:#888;font-size:12px'>Runs on the GoDaddy server via cPanel cron — fires whether or not your Mac is on.</p>";

$to = (string) env('ALERT_EMAIL', '');
$emailResult = ['ok' => false, 'error' => 'no ALERT_EMAIL'];
if ($to !== '') {
    $emailResult = sff_send_email($to, "SFFT Server Health — $date · $emoji", $html);
}

$summary = "overall=$overall red=$red yellow=$yellow email=" . ($emailResult['ok'] ? 'sent' : ('FAILED:' . ($emailResult['error'] ?? '?')));
if ($IS_CLI) {
    echo $summary . "\n" . implode("\n", $lines) . "\n";
} else {
    echo $summary . "\n";
}
