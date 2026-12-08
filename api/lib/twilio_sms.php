<?php
/**
 * api/lib/twilio_sms.php — send a one-way SMS via Twilio Programmable Messaging.
 *
 * Used for booking-confirmation texts (the Stripe pay link) from the branded
 * alphanumeric sender "SydneyFFT" (operator 2026-06-06). This is SEPARATE from
 * Twilio Verify (OTP) — Verify generates/checks codes; this sends arbitrary
 * messages. Alphanumeric sender IDs are ONE-WAY (no replies) and supported in
 * Australia without registration.
 *
 * Best-effort: returns ['ok'=>bool, 'status'=>int, 'error'=>?string]. Callers
 * MUST log a failure but must NOT fail the booking on a send error — payment
 * still proceeds via the on-page Stripe redirect.
 *
 * Requires config.php loaded (uses env()).
 *
 * @param string  $to    Recipient mobile, E.164 (e.g. +61412345678).
 * @param string  $body  Message text.
 * @param ?string $from  Sender. Defaults to env TWILIO_SENDER_ID or "SydneyFFT".
 */
declare(strict_types=1);

function sff_send_sms(string $to, string $body, ?string $from = null): array {
    $sid = (string) env('TWILIO_ACCOUNT_SID');
    $tok = (string) env('TWILIO_AUTH_TOKEN');
    if ($from === null || $from === '') {
        $from = (string) env('TWILIO_SENDER_ID');
        if ($from === '') $from = 'SydneyFFT';
    }
    if ($sid === '' || $tok === '') {
        return ['ok' => false, 'status' => 0, 'error' => 'twilio_not_configured'];
    }
    $to = trim($to);
    if ($to === '') {
        return ['ok' => false, 'status' => 0, 'error' => 'no_recipient'];
    }

    $ch = curl_init("https://api.twilio.com/2010-04-01/Accounts/{$sid}/Messages.json");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => $sid . ':' . $tok,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'From' => $from,
            'To'   => $to,
            'Body' => $body,
        ], '', '&'),
        CURLOPT_TIMEOUT        => 12,
    ]);
    $resp   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err    = curl_error($ch);
    curl_close($ch);

    if ($resp === false || $err !== '') {
        return ['ok' => false, 'status' => $status, 'error' => 'curl:' . $err];
    }
    if ($status < 200 || $status >= 300) {
        $data = json_decode((string) $resp, true);
        $msg  = is_array($data) ? ($data['message'] ?? ('http_' . $status)) : ('http_' . $status);
        return ['ok' => false, 'status' => $status, 'error' => (string) $msg];
    }
    return ['ok' => true, 'status' => $status, 'error' => null];
}
