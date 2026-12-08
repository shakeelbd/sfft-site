<?php
/**
 * api/sms-verify.php — POST: send a 6-digit OTP to a customer phone via
 * Twilio Verify. Rate-limited per-phone (3/hr) and per-IP (10/hr).
 *
 * Request (JSON body): { phone, company? }   -- `company` is the honeypot.
 * Response (200):      { ok: true }
 * Errors:              400 invalid_au_mobile · 429 rate_limit_phone / rate_limit_ip
 *                      · 502 sms_unreachable / sms_send_failed
 *                      · 503 sms_not_configured (Twilio env missing)
 *
 * Twilio Verify is intentionally used (not Programmable Messaging) so we don't
 * have to own a sender number to issue OTPs.
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'method_not_allowed'], 405);
}

$req = read_json_body();
$phone_raw = trim((string)($req['phone']   ?? ''));
$honeypot  = trim((string)($req['company'] ?? ''))
           . trim((string)($req['website'] ?? ''))
           . trim((string)($req['url']     ?? ''));
$ip        = client_ip();

// Honeypot: silently fake success so bots see the same response as a real send.
if ($honeypot !== '') {
    record_attempt('sms_verify_honeypot', ['ip' => $ip, 'phone' => $phone_raw]);
    json_response(['ok' => true]);
}

if ($phone_raw === '') {
    json_response(['error' => 'phone_required'], 400);
}

$phone = normalize_au_phone($phone_raw);
if (is_obviously_fake_au_phone($phone)) {
    record_attempt('sms_verify_fakephone', ['ip' => $ip, 'phone' => $phone_raw]);
    json_response(['error' => 'invalid_au_mobile'], 400);
}

// Rate limits: 5 OTP req per phone/hr, 15 per IP/hr (raised from 3/10 on
// 2026-06-07 — 3/hr locked out legit customers who mistype + resend; 5/15 is
// still strong anti-fraud).
if (!rate_limit_check('otp_phone:' . $phone, 5, 3600)) {
    record_attempt('sms_verify_ratelimit_phone', ['ip' => $ip, 'phone' => $phone]);
    json_response(['error' => 'rate_limit_phone'], 429);
}
if (!rate_limit_check('otp_ip:' . $ip, 15, 3600)) {
    record_attempt('sms_verify_ratelimit_ip', ['ip' => $ip, 'phone' => $phone]);
    json_response(['error' => 'rate_limit_ip'], 429);
}

$sid     = env('TWILIO_ACCOUNT_SID');
$token   = env('TWILIO_AUTH_TOKEN');
$service = env('TWILIO_VERIFY_SERVICE_SID');
if (!$sid || !$token || !$service) {
    // Graceful fallback (LMC pattern, ported 2026-05-19): respond 200 with
    // sent=false so the frontend can skip the OTP step instead of erroring.
    // Once Twilio creds land in .env, this branch is bypassed automatically.
    log_line('sms-verify.php sms_disabled (twilio creds absent)');
    json_response(['ok' => true, 'sent' => false, 'reason' => 'sms_disabled']);
}

$endpoint = "https://verify.twilio.com/v2/Services/{$service}/Verifications";
$ch = curl_init($endpoint);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_USERPWD        => $sid . ':' . $token,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query(['To' => $phone, 'Channel' => 'sms']),
    CURLOPT_TIMEOUT        => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
]);
$body   = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err    = curl_error($ch);
curl_close($ch);

if ($body === false) {
    log_line("sms-verify.php twilio_curl_error: $err");
    json_response(['error' => 'sms_unreachable'], 502);
}
$data = json_decode($body, true);
if (!is_array($data) || $status >= 400) {
    $msg = is_array($data) && !empty($data['message']) ? $data['message'] : "http_$status";
    log_line("sms-verify.php twilio_error [$status]: $msg");
    record_attempt('sms_verify_twilio_err', ['ip' => $ip, 'phone' => $phone, 'status' => $status, 'msg' => $msg]);
    json_response(['error' => 'sms_send_failed'], 502);
}

record_attempt('sms_verify_sent', ['ip' => $ip, 'phone' => $phone]);
json_response(['ok' => true]);
