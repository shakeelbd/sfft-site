<?php
/**
 * api/pay.php — branded short pay-link redirector.
 *
 * The booking confirmation SMS/email send customers to
 *   https://sydneyfixedfaretaxi.com/pay.php?ref=<quote_ref>
 * (short + on our own domain, so it reads as trustworthy, not a long raw
 * cs_live Stripe URL). book.php stored the real Stripe checkout URL keyed by
 * the quote ref in `pay_links`; we look it up and 302-redirect to Stripe.
 *
 * Stripe checkout sessions (and our quotes) expire after ~24h, which is the
 * booking window — within it the stored URL works. Missing/expired → a friendly
 * page pointing the customer back to the site / phone.
 */
declare(strict_types=1);
require_once __DIR__ . '/config.php';

function pay_fail(string $msg): void {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo "<!doctype html><html lang=en><head><meta charset=utf-8>"
       . "<meta name=viewport content='width=device-width,initial-scale=1'>"
       . "<title>Payment link · Sydney Fixed Fare Taxi</title></head><body style='margin:0'>"
       . "<div style='font:16px/1.6 -apple-system,system-ui,sans-serif;max-width:560px;margin:12vh auto;padding:0 22px;text-align:center;color:#0F1E3D'>"
       . "<h1 style=\"font-family:Georgia,'Times New Roman',serif;font-weight:600\">Sydney Fixed Fare Taxi</h1>"
       . "<p>" . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . "</p>"
       . "<p style='margin-top:24px'><a href='https://sydneyfixedfaretaxi.com/' style='color:#9E8240;font-weight:600'>Make a new booking</a>"
       . " &nbsp;·&nbsp; or call <a href='tel:0480782608' style='color:#9E8240;font-weight:600'>0480&nbsp;782&nbsp;608</a></p>"
       . "</div></body></html>";
    exit;
}

$ref = trim((string)($_GET['ref'] ?? ''));
if ($ref === '' || !preg_match('/^[A-Za-z0-9]{4,40}$/', $ref)) {
    pay_fail('This payment link is invalid.');
}

$url = '';
try {
    $db = sff_db();
    $stmt = $db->prepare("SELECT url FROM pay_links WHERE ref = :r LIMIT 1");
    $stmt->execute([':r' => $ref]);
    $row = $stmt->fetch();
    if ($row && !empty($row['url'])) {
        $url = (string) $row['url'];
    }
} catch (Throwable $e) {
    log_line("pay.php lookup failed ref={$ref}: " . $e->getMessage());
}

// Only ever redirect to Stripe's checkout host (defence-in-depth).
if ($url !== '' && strpos($url, 'https://checkout.stripe.com/') === 0) {
    header('Location: ' . $url, true, 302);
    exit;
}

pay_fail('This payment link has expired or is no longer valid. Please make a new booking — it only takes a minute.');
