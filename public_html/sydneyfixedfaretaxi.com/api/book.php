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
$ref   = trim((string)($req['ref']   ?? ''));
$name  = trim((string)($req['name']  ?? ''));
$phone = trim((string)($req['phone'] ?? ''));
$email = trim((string)($req['email'] ?? ''));
$notes = trim((string)($req['notes'] ?? ''));

if ($ref === '' || $name === '' || $phone === '' || $email === '') {
    json_response(['error' => 'ref, name, phone, email are required'], 400);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    json_response(['error' => 'invalid email'], 400);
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

$depositAud  = 10;                              // A$10 booking deposit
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

$lineItemName = "Sydney Fixed Fare Taxi booking deposit · {$routeText}";
$lineItemDesc = "A\${$q['fare_aud']} fixed fare locked in. A\${$depositAud} deposit; balance settled at the end of the trip.";

// Stripe API expects form-encoded body; build it carefully.
$params = [
    'mode'        => 'payment',
    'success_url' => $successUrl,
    'cancel_url'  => $cancelUrl,

    'customer_email' => $email,
    'payment_intent_data[statement_descriptor_suffix]' => 'SFF TAXI',

    'line_items[0][price_data][currency]'                  => 'aud',
    'line_items[0][price_data][product_data][name]'        => $lineItemName,
    'line_items[0][price_data][product_data][description]' => $lineItemDesc,
    'line_items[0][price_data][unit_amount]'               => (string)($depositAud * 100),
    'line_items[0][quantity]'                              => '1',

    'metadata[brand]'         => 'sff_taxi',
    'metadata[quote_ref]'     => $q['ref'],
    'metadata[fare_aud]'      => (string)$q['fare_aud'],
    'metadata[pickup_slug]'   => $q['pickup_slug'],
    'metadata[dropoff_slug]'  => $q['dropoff_slug'],
    'metadata[pickup_at]'     => $q['pickup_at'],
    'metadata[pax]'           => (string)$q['pax'],
    'metadata[bags]'          => (string)$q['bags'],
    'metadata[vehicle_class]' => $q['vehicle_class'],
    'metadata[name]'          => $name,
    'metadata[phone]'         => $phone,
    'metadata[email]'         => $email,
    'metadata[notes]'         => substr($notes, 0, 480),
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

json_response([
    'checkout_url' => $data['url'],
    'session_id'   => $data['id'],
    'deposit_aud'  => $depositAud,
]);
