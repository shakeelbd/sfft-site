<?php
/**
 * api/agent-status.php — booking-status lookup for the Retell voice agent (Niki).
 *
 * Bearer-auth (AGENT_API_KEY), same as agent-quote.php / agent-book.php.
 * Input (Retell custom function): { ref?: "Q…", phone?: "04…" }.
 * Read-only. Returns a plain-language status + an agent_instruction so Niki knows
 * what to tell the caller. Never edits anything.
 *
 * States returned:
 *   - confirmed/dispatched/etc. → a PAID booking row exists (status from bookings).
 *   - awaiting_payment          → a quote/pay-link exists but no booking yet (not paid).
 *   - not_found                 → nothing matched.
 *   - need_ref_or_phone         → caller gave neither.
 */
declare(strict_types=1);
require_once __DIR__ . '/config.php';

// ---- auth (mirror agent-quote.php) ----
$expected = (string) env('AGENT_API_KEY', '');
if ($expected === '') json_response(['error' => 'agent_not_configured'], 500);
$hdr = '';
if (!empty($_SERVER['HTTP_AUTHORIZATION']) && preg_match('/Bearer\s+(.+)/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
    $hdr = trim($m[1]);
}
if ($hdr === '' && !empty($_SERVER['HTTP_X_AGENT_KEY'])) $hdr = trim($_SERVER['HTTP_X_AGENT_KEY']);
if ($hdr === '' || !hash_equals($expected, $hdr)) {
    json_response(['error' => 'unauthorized'], 401);
}

$req = read_json_body();
// Retell tool format posts {"call":{...},"name":"check_booking_status","args":{...}}
// — the top-level "name" is the FUNCTION name; unwrap whenever a wrapper is present.
foreach (['args', 'arguments', 'parameters', 'params', 'input', 'data'] as $w) {
    if (isset($req[$w]) && is_array($req[$w]))  { $req = $req[$w]; break; }
    if (isset($req[$w]) && is_string($req[$w])) { $d = json_decode($req[$w], true); if (is_array($d)) { $req = $d; break; } }
}

$ref        = trim((string)($req['ref'] ?? ''));
$phone      = trim((string)($req['phone'] ?? ''));
$phone_norm = $phone !== '' ? normalize_au_phone($phone) : '';

if ($ref === '' && $phone_norm === '') {
    json_response([
        'found'  => false,
        'status' => 'need_ref_or_phone',
        'agent_instruction' => 'Ask the caller for their booking reference (it starts with Q) or the mobile number they booked with, then check again.',
    ]);
}

$db = sff_db();

// 1) A real (paid) booking? bookings rows are created by the Stripe webhook after payment.
$booking = null;
try {
    if ($ref !== '') {
        $st = $db->prepare("SELECT ref, status, fare_aud, name FROM bookings WHERE ref = :r OR quote_ref = :r ORDER BY id DESC LIMIT 1");
        $st->execute([':r' => $ref]);
        $booking = $st->fetch();
    }
    if (!$booking && $phone_norm !== '') {
        $st = $db->prepare("SELECT ref, status, fare_aud, name FROM bookings WHERE phone = :p ORDER BY id DESC LIMIT 1");
        $st->execute([':p' => $phone_norm]);
        $booking = $st->fetch();
    }
} catch (Throwable $e) {
    log_line('agent-status bookings lookup failed: ' . $e->getMessage());
}

if ($booking) {
    $status = (string)($booking['status'] ?? 'confirmed');
    $paid   = in_array($status, ['confirmed', 'upgrade_offered', 'upgraded', 'dispatched', 'completed'], true);
    json_response([
        'found'    => true,
        'status'   => $status,
        'ref'      => (string)($booking['ref'] ?? $ref),
        'name'     => (string)($booking['name'] ?? ''),
        'fare_aud' => (int)($booking['fare_aud'] ?? 0),
        'paid'     => $paid,
        'agent_instruction' => $paid
            ? "Booking is PAID and confirmed (status: {$status}). Reassure the caller warmly it's all locked in. If 'dispatched', a driver's assigned. Never read out internal driver details."
            : "Booking exists but status is {$status}. Tell the caller it's in our system and reassure them; if anything's unusual, offer to have the team leader call back on 02 5301 0062.",
    ]);
}

// 2) A pending pay-link / quote exists but no booking yet → fixed fare locked, NOT
//    paid. pay_links carries the phone (book.php + agent-book.php store it), so we
//    can find a pending booking by PHONE too — the quotes table only has the ref.
$pendingRef = '';
try {
    if ($ref !== '') {
        $st = $db->prepare("SELECT ref FROM pay_links WHERE ref = :r LIMIT 1");
        $st->execute([':r' => $ref]);
        $row = $st->fetch();
        if ($row) $pendingRef = (string)$row['ref'];
        if ($pendingRef === '') {  // quote row exists even if no pay_link yet
            $st = $db->prepare("SELECT ref FROM quotes WHERE ref = :r LIMIT 1");
            $st->execute([':r' => $ref]);
            $row = $st->fetch();
            if ($row) $pendingRef = (string)$row['ref'];
        }
    }
    if ($pendingRef === '' && $phone_norm !== '') {
        $st = $db->prepare("SELECT ref FROM pay_links WHERE phone = :p ORDER BY rowid DESC LIMIT 1");
        $st->execute([':p' => $phone_norm]);
        $row = $st->fetch();
        if ($row) $pendingRef = (string)$row['ref'];
    }
} catch (Throwable $e) {
    log_line('agent-status pending lookup failed: ' . $e->getMessage());
}

if ($pendingRef !== '') {
    $fare = 0;
    try {
        $st = $db->prepare("SELECT fare_aud FROM quotes WHERE ref = :r LIMIT 1");
        $st->execute([':r' => $pendingRef]);
        $qq = $st->fetch();
        if ($qq) $fare = (int)($qq['fare_aud'] ?? 0);
    } catch (Throwable $e) {}
    json_response([
        'found'    => true,
        'status'   => 'awaiting_payment',
        'ref'      => $pendingRef,
        'fare_aud' => $fare,
        'paid'     => false,
        'agent_instruction' => "We've LOCKED the fixed fare but it is NOT paid yet, so the booking isn't confirmed. Warmly tell the caller their fixed fare is locked and to tap the secure Stripe link we texted to pay and lock it in. Offer to re-text the link if they can't find it.",
    ]);
}

json_response([
    'found'  => false,
    'status' => 'not_found',
    'agent_instruction' => 'Nothing matched that reference or mobile. Double-check the reference (starts with Q) or the number, or offer to take a fresh booking now.',
]);
