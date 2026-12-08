<?php
/**
 * api/sms-verify-check.php — POST: validate the 6-digit OTP via Twilio Verify
 * and, on approval, issue a 60-minute verified-phone token that book.php will
 * consume before letting the customer reach Stripe Checkout.
 *
 * Request (JSON body): { phone, code }
 * Response (200):      { ok: true, token, phone, expires_at }
 * Errors:              400 phone_and_code_required / invalid_code_format
 *                      · 401 wrong_code
 *                      · 429 rate_limit
 *                      · 502 sms_unreachable / verify_failed
 *                      · 503 sms_not_configured
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'method_not_allowed'], 405);
}

$req       = read_json_body();
$phone_raw = trim((string)($req['phone'] ?? ''));
$code      = trim((string)($req['code']  ?? ''));
$ip        = client_ip();

if ($phone_raw === '' || $code === '') {
    json_response(['error' => 'phone_and_code_required'], 400);
}
if (!preg_match('/^\d{4,8}$/', $code)) {
    json_response(['error' => 'invalid_code_format'], 400);
}

$phone = normalize_au_phone($phone_raw);

// Cap brute-force grinding per phone (Twilio Verify also enforces its own cap).
if (!rate_limit_check('otpchk_phone:' . $phone, 8, 600)) {
    record_attempt('sms_verify_check_ratelimit', ['ip' => $ip, 'phone' => $phone]);
    json_response(['error' => 'rate_limit'], 429);
}

$sid     = env('TWILIO_ACCOUNT_SID');
$tokenK  = env('TWILIO_AUTH_TOKEN');
$service = env('TWILIO_VERIFY_SERVICE_SID');
if (!$sid || !$tokenK || !$service) {
    json_response(['error' => 'sms_not_configured'], 503);
}

$endpoint = "https://verify.twilio.com/v2/Services/{$service}/VerificationCheck";
$ch = curl_init($endpoint);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_USERPWD        => $sid . ':' . $tokenK,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query(['To' => $phone, 'Code' => $code]),
    CURLOPT_TIMEOUT        => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
]);
$body   = curl_exec($ch);
$status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err    = curl_error($ch);
curl_close($ch);

if ($body === false) {
    log_line("sms-verify-check.php twilio_curl_error: $err");
    json_response(['error' => 'sms_unreachable'], 502);
}
$data = json_decode($body, true);
if (!is_array($data) || $status >= 500) {
    $msg = is_array($data) && !empty($data['message']) ? $data['message'] : "http_$status";
    log_line("sms-verify-check.php twilio_error [$status]: $msg");
    json_response(['error' => 'verify_failed', 'detail' => $msg], 502);
}

// Twilio returns 200 with status:"approved" / "pending" / etc, or 404 if the
// verification has expired / been deleted.
$twStatus = is_array($data) ? ($data['status'] ?? '') : '';
if ($status === 404 || $twStatus !== 'approved') {
    record_attempt('sms_verify_check_denied', ['ip' => $ip, 'phone' => $phone, 'tw_status' => $twStatus]);
    json_response(['error' => 'wrong_code'], 401);
}

$verifiedToken = verified_phone_token_create($phone, $ip, 3600);
record_attempt('sms_verify_check_ok', ['ip' => $ip, 'phone' => $phone]);

json_response([
    'ok'         => true,
    'token'      => $verifiedToken,
    'phone'      => $phone,
    'expires_at' => gmdate('c', time() + 3600),
]);
