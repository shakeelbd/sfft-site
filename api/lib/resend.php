<?php
/**
 * api/lib/resend.php
 *
 * Minimal Resend client for Sydney Fixed Fare Taxi.
 * Reads RESEND_API_KEY / FROM_EMAIL / FROM_NAME from the project .env.
 *
 * Public API:
 *   sff_send_email(string $to, string $subject, string $html, ?string $text = null, array $opts = []): array
 *
 * Returns ['ok' => bool, 'id' => ?string, 'error' => ?string, 'status' => int].
 * NEVER throws — email failure must not break the booking flow.
 *
 * Usage:
 *   require_once __DIR__ . '/lib/resend.php';
 *   $result = sff_send_email(
 *       'customer@example.com',
 *       'Your Sydney Fixed Fare Taxi booking is confirmed',
 *       '<p>HTML body here</p>',
 *       "Plain-text fallback"
 *   );
 *   if (!$result['ok']) { error_log('Resend failed: ' . $result['error']); }
 */

declare(strict_types=1);

const SFF_RESEND_ENDPOINT  = 'https://api.resend.com/emails';
const SFF_RESEND_TIMEOUT_S = 8;

/**
 * Send a transactional email via Resend.
 *
 * @param string  $to       Recipient email.
 * @param string  $subject  Subject line.
 * @param string  $html     HTML body.
 * @param ?string $text     Optional plain-text body. Auto-generated from $html if null.
 * @param array   $opts     Extra options: reply_to, cc, bcc, tags, idempotency_key.
 * @return array{ok:bool,id:?string,error:?string,status:int}
 */
function sff_send_email(
    string $to,
    string $subject,
    string $html,
    ?string $text = null,
    array $opts = []
): array {
    $env = sff_resend_load_env();

    $apiKey   = $env['RESEND_API_KEY']  ?? '';
    $fromAddr = $env['FROM_EMAIL']      ?? '';
    $fromName = $env['FROM_NAME']       ?? 'Sydney Fixed Fare Taxi';

    if ($apiKey === '' || $fromAddr === '') {
        return ['ok' => false, 'id' => null, 'error' => 'missing_env', 'status' => 0];
    }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'id' => null, 'error' => 'invalid_recipient', 'status' => 0];
    }

    // Strip the stray trailing quote bug that's currently in .env without
    // editing the file — defensive trim. Future-proof.
    $fromName = trim($fromName, " \"'");

    $payload = [
        'from'    => "{$fromName} <{$fromAddr}>",
        'to'      => [$to],
        'subject' => $subject,
        'html'    => $html,
        'text'    => $text ?? sff_resend_html_to_text($html),
    ];

    foreach (['reply_to', 'cc', 'bcc', 'tags'] as $passthrough) {
        if (isset($opts[$passthrough])) $payload[$passthrough] = $opts[$passthrough];
    }

    $headers = [
        'Authorization: Bearer ' . $apiKey,
        'Content-Type: application/json',
        'Accept: application/json',
    ];
    if (!empty($opts['idempotency_key'])) {
        $headers[] = 'Idempotency-Key: ' . $opts['idempotency_key'];
    }

    $ch = curl_init(SFF_RESEND_ENDPOINT);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => SFF_RESEND_TIMEOUT_S,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_SLASHES),
    ]);
    $resp = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $curlErr = $resp === false ? curl_error($ch) : '';
    curl_close($ch);

    if ($resp === false) {
        return ['ok' => false, 'id' => null, 'error' => 'network: ' . $curlErr, 'status' => 0];
    }

    $body = json_decode((string)$resp, true);
    if ($status >= 200 && $status < 300 && is_array($body) && !empty($body['id'])) {
        return ['ok' => true, 'id' => (string)$body['id'], 'error' => null, 'status' => $status];
    }

    $err = is_array($body) && !empty($body['message']) ? $body['message'] : ('http_' . $status);
    return ['ok' => false, 'id' => null, 'error' => $err, 'status' => $status];
}

/**
 * Render an email template file and send it.
 *
 * Template files live in api/email-templates/<name>.php and receive $vars
 * as in-scope variables. The template must echo HTML. The plain-text body
 * is auto-derived from the HTML.
 */
function sff_send_template_email(
    string $to,
    string $subject,
    string $template,
    array $vars = [],
    array $opts = []
): array {
    $path = __DIR__ . '/../email-templates/' . basename($template) . '.php';
    if (!is_readable($path)) {
        return ['ok' => false, 'id' => null, 'error' => 'template_missing: ' . $template, 'status' => 0];
    }
    extract($vars, EXTR_SKIP);
    ob_start();
    /** @psalm-suppress UnresolvableInclude */
    include $path;
    $html = (string) ob_get_clean();
    return sff_send_email($to, $subject, $html, null, $opts);
}

/**
 * Email the operator a booking notification (lead or paid). Recipient is
 * OPERATOR_NOTIFY_EMAIL if set, otherwise the FROM_EMAIL bookings inbox
 * (Bookings@sydneyfixedfaretaxi.com). Best-effort — returns the send result,
 * never throws, so it can never block a booking.
 */
function sff_notify_operator(string $subject, string $html): array {
    $env = sff_resend_load_env();
    // Recipients: comma-separated OPERATOR_NOTIFY_EMAIL if set, otherwise the
    // bookings inbox (FROM_EMAIL) AND the operator's personal email.
    $raw = '';
    if (function_exists('env')) {
        $raw = (string) (env('OPERATOR_NOTIFY_EMAIL') ?: '');
    }
    if ($raw === '') $raw = (string) ($env['OPERATOR_NOTIFY_EMAIL'] ?? '');
    if ($raw === '') {
        $from = (string) ($env['FROM_EMAIL'] ?? '');
        $raw = ($from !== '' ? $from . ',' : '') . 'shakeel_bd@hotmail.com';
    }
    $recipients = [];
    foreach (explode(',', $raw) as $r) {
        $r = trim($r);
        if ($r !== '' && !in_array($r, $recipients, true)) $recipients[] = $r;
    }
    if (!$recipients) return ['ok' => false, 'id' => null, 'error' => 'no_operator_email', 'status' => 0];
    $anyOk = false; $errors = [];
    foreach ($recipients as $to) {
        $res = sff_send_email($to, $subject, $html);
        if (!empty($res['ok'])) $anyOk = true;
        else $errors[$to] = $res['error'] ?? 'err';
    }
    return ['ok' => $anyOk, 'id' => null, 'recipients' => $recipients, 'errors' => $errors];
}


// ---------------------------------------------------------------------------
// Internals
// ---------------------------------------------------------------------------

/**
 * Load .env once per request. Caches in a static. Searches up from this file
 * until it finds a .env (so the helper works whether called from /api/ or
 * from a CLI script at project root).
 */
function sff_resend_load_env(): array {
    static $cache = null;
    if ($cache !== null) return $cache;

    $cache = [];

    // First: anything already in real env (e.g. shared hosting cPanel env).
    foreach (['RESEND_API_KEY', 'FROM_EMAIL', 'FROM_NAME'] as $k) {
        $v = getenv($k);
        if ($v !== false && $v !== '') $cache[$k] = $v;
    }

    // Fallback: parse .env walking up from this file.
    $dir = __DIR__;
    for ($i = 0; $i < 6; $i++) {
        $envFile = $dir . '/.env';
        if (is_readable($envFile)) {
            foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || strpos($line, '=') === false) continue;
                [$k, $v] = explode('=', $line, 2);
                $k = trim($k); $v = trim($v);
                if ($v !== '' && ($v[0] === '"' || $v[0] === "'")) {
                    $v = trim($v, "\"'");
                }
                if (!isset($cache[$k])) $cache[$k] = $v;
            }
            break;
        }
        $dir = dirname($dir);
        if ($dir === '/' || $dir === '.') break;
    }

    return $cache;
}

/**
 * Cheap HTML → plain-text degrader for the text/plain MIME part.
 * Not a full parser — good enough for transactional templates.
 */
function sff_resend_html_to_text(string $html): string {
    $s = preg_replace('/<br\s*\/?>/i', "\n", $html);
    $s = preg_replace('/<\/(p|div|h[1-6]|li|tr)>/i', "\n", $s);
    $s = preg_replace('/<li[^>]*>/i', "  - ", $s);
    $s = strip_tags($s);
    $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $s = preg_replace("/[ \t]+/", ' ', $s);
    $s = preg_replace("/\n{3,}/", "\n\n", $s);
    return trim($s);
}
