<?php
/**
 * api/route-fare.php — LIVE point-to-point fixed-fare quote (Silver Service model).
 *
 * Re-architecture 2026-06-01: pickup AND dropoff are now any Sydney address
 * (not a suburb→terminal matrix). Real km/min/tolls come from the Google
 * Routes API (server-side); the EXISTING compute_fare() in config.php turns
 * those into one fixed fare. The fare ARITHMETIC is unchanged — only the
 * SOURCE of km/min/tolls moved from the static matrix to live Routes.
 *
 * Request (JSON body):
 *   {
 *     pickup:  { address?, place_id?, lat?, lng? , text? },
 *     dropoff: { address?, place_id?, lat?, lng? , text? },
 *     pickup_at: "YYYY-MM-DDTHH:MM"   (Sydney local; optional → "now" pricing),
 *     pax, large_bags, carry_bags, oversize_items,
 *     vehicle_class: sedan|suv|maxi|wheelchair,
 *     meet_greet, second_pickup        (booleans),
 *     when_mode: "now"|"later",
 *     name?, phone?, email?            (contact — captured for the quote record)
 *   }
 *   Honeypot fields company/website/url must be empty.
 *
 * Response (200, instant fixed fare):
 *   { ref, regional:false, fare_aud, vehicle_class, distance_km, duration_min,
 *     toll_aud, airport:bool, hero_override:bool, pickup_resolved, dropoff_resolved,
 *     surcharge_applied, expires_at, fares:{sedan,suv,maxi,wheelchair} }
 *
 * Response (200, regional — no instant price):
 *   { regional:true, distance_km, reason, message }
 *
 * Errors → 4xx { error }.
 *
 * IMPORTANT: the Routes call uses GOOGLE_MAPS_SERVER_KEY (no referrer). The
 * browser/Places key in locations.json is referrer-locked and is NOT used here.
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/routes_api.php';
require_once __DIR__ . '/lib/slug_resolver.php';
require_once __DIR__ . '/lib/twilio_sms.php';
require_once __DIR__ . '/lib/resend.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['error' => 'method_not_allowed'], 405);
}

const REGIONAL_KM_CUTOFF = 80;   // one-way > 80 km → request-a-quote (CLAUDE.md §21)

$req = read_json_body();

// ---- Honeypot (CLAUDE.md §21) ----
$honeypot = trim((string)($req['company'] ?? ''))
          . trim((string)($req['website'] ?? ''))
          . trim((string)($req['url']     ?? ''));
if ($honeypot !== '') {
    record_attempt('routefare_honeypot', ['ip' => client_ip()]);
    json_response(['error' => 'invalid_request'], 400);
}

// ---- Rate limit: 30 quotes / IP / hour (CLAUDE.md §21) ----
$ip = client_ip();
if (!rate_limit_check('quote_ip:' . $ip, 30, 3600)) {
    record_attempt('routefare_ratelimit_ip', ['ip' => $ip]);
    json_response(['error' => 'rate_limit'], 429);
}

// ---- Parse waypoints ----
function parse_waypoint($v): array {
    if (!is_array($v)) {
        $s = trim((string) $v);
        return $s !== '' ? ['address' => $s, 'text' => $s] : [];
    }
    $wp = [];
    if (!empty($v['place_id'])) $wp['placeId'] = (string) $v['place_id'];
    if (isset($v['lat'], $v['lng']) && is_numeric($v['lat']) && is_numeric($v['lng'])) {
        $wp['lat'] = (float) $v['lat'];
        $wp['lng'] = (float) $v['lng'];
    }
    $addr = trim((string)($v['address'] ?? $v['text'] ?? ''));
    if ($addr !== '') { $wp['address'] = $addr; $wp['text'] = $addr; }
    return $wp;
}

$pickup  = rf_normalize_waypoint(parse_waypoint($req['pickup']  ?? null));
$dropoff = rf_normalize_waypoint(parse_waypoint($req['dropoff'] ?? null));

if (empty($pickup) || empty($dropoff)) {
    json_response(['error' => 'pickup and dropoff are required (address, place_id, or lat/lng)'], 400);
}

$pax      = (int)($req['pax'] ?? 1);
$large    = (int)($req['large_bags'] ?? 0);
$carry    = (int)($req['carry_bags'] ?? 0);
$oversize = (int)($req['oversize_items'] ?? 0);
$vehicle_class = trim((string)($req['vehicle_class'] ?? 'sedan'));
$meet_greet    = !empty($req['meet_greet']);
$second_pickup = !empty($req['second_pickup']);
$when_mode     = trim((string)($req['when_mode'] ?? 'now'));
$pickup_at_raw = trim((string)($req['pickup_at'] ?? ''));

if (!in_array($vehicle_class, ['sedan', 'suv', 'maxi', 'wheelchair'], true)) {
    json_response(['error' => 'invalid vehicle_class'], 400);
}
// 0 pax is valid — a parcel/package delivery with no passenger. Frontend
// (fare-calc.js) gates 0 behind a "is this a parcel delivery?" confirmation
// before ever sending it here (operator 2026-09-23).
if ($pax < 0 || $pax > 11) {
    json_response(['error' => 'pax must be 0–11'], 400);
}

// ---- Pickup time → derive UTC for storage; "now" mode → no surcharge string ----
$tz = new DateTimeZone('Australia/Sydney');
$pickup_at_local = '';   // passed to compute_fare for the day/time surcharge
$pickup_at_iso   = gmdate('Y-m-d\TH:i:s\Z');
if ($when_mode === 'later' && $pickup_at_raw !== '') {
    try {
        $pl = new DateTime($pickup_at_raw, $tz);
    } catch (Exception $e) {
        json_response(['error' => 'pickup_at is not a valid datetime'], 400);
    }
    if ($pl < new DateTime('now', $tz)) {
        json_response(['error' => 'pickup_at is in the past'], 400);
    }
    $pickup_at_local = $pickup_at_raw;
    $pickup_at_iso   = (clone $pl)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
}

// ---- Routes API: live km / min / toll between the two real points ----
// departureTime only when the customer picked a future time; "now" bookings
// use live traffic without a (rejected) past departureTime.
$departure_iso = ($when_mode === 'later' && $pickup_at_raw !== '') ? $pickup_at_iso : '';
$route = routes_compute($pickup, $dropoff, $departure_iso);
if (empty($route['ok'])) {
    $st = $route['status'] ?? 'ROUTE_ERROR';
    // PERMISSION_DENIED / NO_KEY are operator-config problems, not user errors.
    record_attempt('routefare_route_error', ['ip' => $ip, 'status' => $st]);
    if (in_array($st, ['NO_KEY', 'PERMISSION_DENIED'], true)) {
        json_response(['error' => 'pricing_unavailable',
                       'detail' => 'live pricing temporarily unavailable — call 02 5301 0062'], 503);
    }
    json_response(['error' => 'no_route',
                   'detail' => 'we could not find a driveable route between those addresses'], 400);
}

$km       = (float) $route['km'];
$minutes  = (int)   $route['min'];
$toll_aud = (int)   $route['toll_aud'];

// ---- Regional (> 80 km one-way) ----
// As of 2026-06-20 regional is AUTO-QUOTED from the Lux Move 1:1 fixed-fare table
// (sff_regional_fixed_fares) so booking is fully automated — no manual call-back.
// We don't bail here anymore: airport/suburb resolution happens below, then the
// regional block fills $fares. Only an UNKNOWN regional destination (not in the
// table) falls back to the request-a-quote response (handled after the block).
$is_regional = ($km > REGIONAL_KM_CUTOFF);

// ---- Airport detection (for the airport surcharge) ----
// Resolve the dropoff text/place against known Sydney Airport terminals.
$dropoff_text = (string)($dropoff['text'] ?? $dropoff['address'] ?? '');
$is_airport = route_fare_is_airport($dropoff_text);

// Sydney Airport ground-access fee — every taxi/hire car pays the airport to PICK
// UP (≈A$7; operator 2026-06-06). It is NOT a road toll, so Google's tollInfo
// never includes it. Charged on airport PICKUPS only (airport→suburb); a drop-off
// at the airport doesn't incur the rank/pick-up fee. Added as a flat amount after
// the multipliers (like the meet&greet/second-pickup extras), silently in the fare.
$pickup_text        = (string)($pickup['text'] ?? $pickup['address'] ?? '');
$pickup_is_airport  = route_fare_is_airport($pickup_text);
$airport_access_fee = $pickup_is_airport ? 7 : 0;

// ---- Hero-route override resolution ----
// If pickup geocodes to a hero suburb AND dropoff is a Sydney Airport terminal,
// use the curated hero sedan fare instead of the live formula (CLAUDE.md §22.3).
$fare_override = 0;
$hero_used     = false;
$cbd_tiers     = [];   // CBD flat SUV/maxi tiers, set when the CBD zone applies
$pickup_resolved_slug = '';
// Hero routes are all metro (farthest = Campbelltown ~52 km). Gate by distance AND
// match by TEXT ONLY (slug_fuzzy_match — never geocode): a far suburb like "Figtree
// NSW" / "Bulli NSW" whose geocode appends ", Sydney NSW" bounces back to the Sydney
// CBD locality and would otherwise hijack the CBD $79 hero. A real hero route's
// suburb name always matches textually, so geocode is unnecessary here and only
// causes false positives. (bugfix 2026-06-20: Illawarra suburbs quoting $79.)
if (($is_airport || $pickup_is_airport) && $km <= 60.0) {
    $loc = load_locations();
    $hero = $loc['hero_overrides'] ?? [];   // { suburb_slug: sedan_fare_aud }
    if ($hero) {
        $known = array_keys($hero);
        // Symmetric: the hero suburb is whichever end ISN'T the airport, so the
        // curated fare applies BOTH ways (Campbelltown→SYD and SYD→Campbelltown).
        $hero_text = $is_airport ? $pickup_text : $dropoff_text;
        $hero_wp   = $is_airport ? $pickup : $dropoff;
        // (1) CBD ZONE by COORDINATES (Places pick) — any hotel/address inside the box is
        // Sydney CBD whatever its text says (operator 2026-09-27: "whole CBD, any hotel").
        $res = ['slug' => null];
        if (isset($hero_wp['lat'], $hero_wp['lng']) && isset($hero['sydney-cbd']) &&
            sff_in_cbd_zone((float) $hero_wp['lat'], (float) $hero_wp['lng'])) {
            $res = ['slug' => 'sydney-cbd'];
        }
        // (2) Otherwise TEXT match — but never let a phonetic/fuzzy hero hit hijack an address whose
        // suburb EXACTLY matches a different known suburb (bug 2026-09-27: 'Pyrmont' -> Parramatta $128).
        if (empty($res['slug'])) {
            $res = slug_fuzzy_match($hero_text, $known);   // text-only, no geocode
            if (!empty($res['slug']) && !empty($loc['suburbs'])) {
                $all_sub = [];
                foreach ($loc['suburbs'] as $rf_sb) { if (!empty($rf_sb['slug'])) $all_sub[] = $rf_sb['slug']; }
                $rf_exact = $all_sub ? slug_fuzzy_match($hero_text, $all_sub) : ['slug' => null, 'score' => 0.0];
                if (!empty($rf_exact['slug']) && $rf_exact['slug'] !== $res['slug'] &&
                    (float) ($rf_exact['score'] ?? 0) >= 100.0) {
                    // Pyrmont = same fare as the CBD (operator 2026-09-27); any other exact suburb: no hero.
                    $res = ($rf_exact['slug'] === 'pyrmont' && isset($hero['sydney-cbd']))
                        ? ['slug' => 'sydney-cbd'] : ['slug' => null];
                }
            }
        }
        if (!empty($res['slug']) && isset($hero[$res['slug']])) {
            $fare_override = (int) $hero[$res['slug']];
            $hero_used = true;
            $pickup_resolved_slug = (string) $res['slug'];
            if ($pickup_resolved_slug === 'sydney-cbd') $cbd_tiers = sff_cbd_airport_tiers();
        }
    }
}

// ---- Vehicle auto-bump (CLAUDE.md §22.5) — only UP, never down ----
// Oversize → maxi outranks everything; mirrors fare-calc.js::requiredVehicle().
if ($vehicle_class !== 'wheelchair') {
    $need = 'sedan';
    // Strict-luggage destinations — international airport (T1) + cruise terminals
    // (White Bay / OPT): 3+ pax ALWAYS needs a people mover. Mirrors fare-calc.js
    // STRICT_LUGGAGE_DESTS (line ~59) — was MISSING here, which under-priced 3-4
    // pax airport/cruise runs as SUV instead of maxi. Fixed 2026-06-08.
    $strict_dest = rf_is_strict_luggage_dest($dropoff_text);
    // Lockstep with fare-calc.js::requiredVehicle (operator-confirmed 2026-06-07):
    // sedan = LIGHT only (≈1 large + 1 carry); 2 large OR 2 carry → SUV (premium
    // sedan boot won't take more + routes to the operator's RX 350); maxi = 3+/5+.
    // Operator 2026-06-19: tier by PEOPLE + destination, NOT bag counts.
    //  • 1–2 pax to a domestic/local trip → Sedan price (bags don't bump the price)
    //  • 3–4 pax → SUV (only an SUV seats them), OR international T1 / cruise (assume
    //    each pax ≈ 1 large + 1 carry, won't fit a sedan) → SUV even for 1–2 pax
    //  • 5+ pax, or oversize items (surf/golf/pram/boxes) → People Mover
    // LOCKSTEP: mirror in fare-calc.js::requiredVehicle / quote.php / agent-quote.php.
    if ($oversize >= 1 || $pax >= 5) {
        $need = 'maxi';
    } elseif ($pax >= 3 || $strict_dest) {
        $need = 'suv';
    }
    $rank = ['sedan' => 1, 'suv' => 2, 'maxi' => 3, 'wheelchair' => 1];
    if ($rank[$vehicle_class] < $rank[$need]) {
        $vehicle_class = $need;
    }
}

// ---- Fare via the EXISTING compute_fare (unchanged arithmetic) ----
// Live toll passed as $route_toll (compute_fare doubles it for the return leg,
// matching how matrix tolls are handled). No destination access-fee here —
// the live toll IS the real corridor toll; airport surcharge handled by $airport.
function rf_compute(string $vc, float $km, int $minutes, bool $airport,
                    int $toll_aud, string $pickup_at_local, int $fare_override,
                    bool $meet_greet, bool $second_pickup, array $tiers = []): int {
    return compute_fare(
        $km, $minutes, $airport,
        0,                  // $tolls (destination access fee) — none in point-to-point
        $vc,
        $pickup_at_local,
        $toll_aud,          // $route_toll — live one-way toll, doubled inside
        $meet_greet, $second_pickup,
        $fare_override,
        $tiers              // CBD flat tiers when the CBD zone applies, else none
    );
}

$fare = rf_compute($vehicle_class, $km, $minutes, $is_airport, $toll_aud,
                   $pickup_at_local, $fare_override, $meet_greet, $second_pickup, $cbd_tiers);

// All four tiers (for the live tier picker). Extras applied uniformly.
$fares = [];
foreach (['sedan', 'suv', 'maxi', 'wheelchair'] as $vc) {
    $fares[$vc] = rf_compute($vc, $km, $minutes, $is_airport, $toll_aud,
                             $pickup_at_local, $fare_override, $meet_greet, $second_pickup, $cbd_tiers);
}

// Flat airport pick-up access fee, added AFTER multipliers/rounding (a real flat
// cost, not multiplied) — same treatment as the meet&greet / second-pickup extras.
if ($airport_access_fee > 0) {
    $fare += $airport_access_fee;
    foreach ($fares as $k => $v) { $fares[$k] = $v + $airport_access_fee; }
}

// WHOLE-METRO 13cabs-COMPETITIVE PRICING (operator 2026-06-19). ANY metro suburb
// (either end, ≤80 km) that ISN'T a curated hero route gets 13cabs-matched fares:
// an explicit per-suburb fare where set (config.php), else the distance-fitted
// sff_hills_fare() line (≈13cabs + $10, flat). The taxi side is now a near-loss-
// leader acquisition channel — the margin comes from the hire-car upgrade. Hero
// routes (CBD $79 etc.) keep their curated price (skipped via !$hero_used).
if ($km <= REGIONAL_KM_CUTOFF && !$hero_used) {
    $rf_premium = $fares;  // metered-formula fares (computed above) — cheaper-of floor for short hops
    $rf_loc = load_locations();
    $rf_region_by_slug = [];
    foreach ($rf_loc['suburbs'] as $rf_s) { $rf_region_by_slug[$rf_s['slug']] = $rf_s['region'] ?? ''; }
    $rf_known = array_keys($rf_region_by_slug);
    // Far suburbs not in the km matrix (Colyton, Mount Colah…) live only in the
    // explicit fares table — add their slugs so the resolver can match them.
    foreach (array_keys(sff_competitive_fixed_fares()) as $rf_xk) { $rf_known[] = $rf_xk; }
    $rf_known = array_unique($rf_known);
    // The competitive end is the SUBURB end — whichever end ISN'T the airport, so an
    // airport address that fuzzy-resolves to 'mascot' can't hijack the fare. For a
    // suburb→suburb metro trip, try pickup then dropoff.
    if ($is_airport && !$pickup_is_airport)      $rf_candidates = [$pickup_text];
    elseif ($pickup_is_airport && !$is_airport)  $rf_candidates = [$dropoff_text];
    else                                         $rf_candidates = [$pickup_text, $dropoff_text];
    $rf_sub_slug = '';
    foreach ($rf_candidates as $rf_c) {
        $rf_r = resolve_pickup_slug($rf_c, $rf_known);
        if (!empty($rf_r['slug'])) { $rf_sub_slug = $rf_r['slug']; break; }
    }
    // The line/explicit fares apply to EVERY metro trip (≤80km, non-hero) — INCLUDING
    // suburbs not in our matrix (Colyton, Mount Colah…). This replaces the premium
    // formula for metro entirely, so a far suburb can never under-price by falling
    // through to a stale path. (bugfix 2026-06-19: Colyton $70 / Mount Colah $90.)
    $rf_fixed = $rf_sub_slug !== '' ? sff_competitive_fixed_fares($rf_sub_slug) : null;
    if ($rf_fixed) {
        // EXACT per-suburb 13cabs-matched fares (Mosman/Manly/Seven Hills…).
        foreach (['sedan', 'suv', 'maxi', 'wheelchair'] as $rf_vc) {
            $fares[$rf_vc] = (int) $rf_fixed[$rf_vc];
        }
    } else {
        // Distance-fitted 13cabs line. Prefer the resolved suburb's MATRIX km, but
        // ONLY if it's roughly consistent with the LIVE route km — otherwise the
        // address mis-resolved to the wrong suburb (a far address matching a close
        // suburb → tiny km → under-price), so trust the live km. Unresolved suburbs
        // always use live km.
        $rf_comp_km = $km;  // live route km (accurate per trip)
        if ($rf_sub_slug !== '') {
            $rf_sub_fares = $rf_loc['fares'][$rf_sub_slug] ?? [];
            foreach (['sydney-airport-t1','sydney-airport-t2','sydney-airport','white-bay-cruise-terminal','overseas-passenger-terminal'] as $rf_d) {
                if (isset($rf_sub_fares[$rf_d]['km'])) {
                    $rf_mk = (float) $rf_sub_fares[$rf_d]['km'];
                    if ($rf_mk > 0 && abs($rf_mk - $km) <= 0.35 * $km) $rf_comp_km = $rf_mk;
                    break;
                }
            }
        }
        // Cap the line's distance at ~56 km: beyond that it over-extrapolates past
        // the regional benchmark (Wollongong ≈ $240). 13cabs doesn't fixed-price
        // regional, so this is our ceiling for long metro-edge trips (Figtree was $340).
        $rf_comp_km = min($rf_comp_km, 56.0);
        foreach (['sedan', 'suv', 'maxi', 'wheelchair'] as $rf_vc) {
            $rf_line = sff_hills_fare($rf_comp_km, $minutes, '', $rf_vc);
            // Cheaper of the line vs the metered-style formula: the formula wins on
            // very short hops (the line's base over-charges <~12 km — Kyeemagh 4 km
            // was $100); the line wins mid-range. Fixes the short-trip over-read.
            $fares[$rf_vc] = isset($rf_premium[$rf_vc])
                ? min($rf_line, (int) $rf_premium[$rf_vc])
                : $rf_line;
        }
    }
    // Weekend-night peak: flat +$20 on Fri/Sat nights (22:00–05:59), all tiers.
    $rf_wknd = sff_weekend_night_surcharge($pickup_at_local);
    if ($rf_wknd > 0) {
        foreach (['sedan', 'suv', 'maxi', 'wheelchair'] as $rf_vc) { $fares[$rf_vc] += $rf_wknd; }
    }
    if (isset($fares[$vehicle_class])) $fare = $fares[$vehicle_class];
}

// ---- REGIONAL (>80km) FIXED FARE — Lux Move 1:1 auto-quote (operator 2026-06-20) ----
// Replaces the old request-a-quote for KNOWN regional destinations, so regional
// booking is fully automated. The fixed fare IS the price (Lux Move hire-car rate);
// it absorbs distance/tolls/airport — only the weekend-night peak is added on top.
$regional_fixed_used = false;
if ($is_regional) {
    // The regional end is whichever end ISN'T the airport. For suburb→suburb, try
    // pickup then dropoff. (Airport addresses never resolve to a regional slug.)
    if ($is_airport && !$pickup_is_airport)      $rg_texts = [$pickup_text];
    elseif ($pickup_is_airport && !$is_airport)  $rg_texts = [$dropoff_text];
    else                                         $rg_texts = [$pickup_text, $dropoff_text];
    $rg_known = array_keys(sff_regional_fixed_fares());
    $rg_slug  = '';
    foreach ($rg_texts as $rg_t) {
        // A terminal / airport / hospital / station is never the REGIONAL end of a trip: its fuzzy text
        // can sound like a regional town ('White Bay Cruise Terminal, Balmain' -> 'belmont'), which would
        // misprice cruise-terminal <-> regional runs. Skip it and let the other end resolve.
        if (preg_match('/terminal|airport|cruise|hospital|station/i', (string) $rg_t)) continue;
        $rg_r = resolve_pickup_slug($rg_t, $rg_known);
        if (!empty($rg_r['slug'])) { $rg_slug = $rg_r['slug']; break; }
    }
    $rg_fixed = $rg_slug !== '' ? sff_regional_fares_at(sff_regional_fixed_fares($rg_slug), $pickup_at_local) : null;
    if ($rg_fixed) {
        foreach (['sedan', 'suv', 'maxi', 'wheelchair'] as $rg_vc) {
            $fares[$rg_vc] = (int) $rg_fixed[$rg_vc];
        }
        $rg_wknd = !empty($rg_fixed['_tiered']) ? 0 : sff_weekend_night_surcharge($pickup_at_local);
        if ($rg_wknd > 0) {
            foreach (['sedan', 'suv', 'maxi', 'wheelchair'] as $rg_vc) { $fares[$rg_vc] += $rg_wknd; }
        }
        if (isset($fares[$vehicle_class])) $fare = $fares[$vehicle_class];
        $regional_fixed_used   = true;
        $pickup_resolved_slug  = $rg_slug;
    }
}

// Airport minimum fare (operator 2026-09-27): city/inner-suburb <-> airport trips below ~$85-90
// can't cover the job, so no tier may price under the $45 sedan floor (CBD zone is flat $85/$115 via sff_cbd_airport_tiers) (SUV/maxi scale from it).
// Applied after EVERY pricing path (formula, hero, competitive table) so it can't be bypassed.
if ($is_airport) {
    foreach (['sedan' => 45, 'suv' => 55, 'maxi' => 70, 'wheelchair' => 70] as $rf_fvc => $rf_fmin) {
        if (isset($fares[$rf_fvc]) && $fares[$rf_fvc] < $rf_fmin) $fares[$rf_fvc] = $rf_fmin;
    }
    if (isset($fares[$vehicle_class])) $fare = $fares[$vehicle_class];
}

// Wheelchair-accessible bookings are priced at the People Mover (maxi) fare —
// operationally these are van-based vehicles like the maxi tier, so sedan-parity
// pricing under-recovers cost. Applied AFTER every pricing path above (formula,
// hero override, competitive-suburb table, regional-fixed) so it's correct
// regardless of which one produced $fares (operator 2026-09-24).
if (isset($fares['maxi'])) {
    $fares['wheelchair'] = $fares['maxi'];
    if ($vehicle_class === 'wheelchair') $fare = $fares['wheelchair'];
}

// Unknown regional destination (not in the Lux Move 1:1 table) → request-a-quote.
if ($is_regional && !$regional_fixed_used) {
    json_response([
        'regional'    => true,
        'distance_km' => $km,
        'reason'      => 'over_80km_unpriced',
        'message'     => 'This looks like a long regional trip. We quote this one by hand to lock '
                       . 'the best price — request a fixed quote and we\'ll confirm it by text and email.',
    ]);
}

$surcharge = surcharge_multiplier($pickup_at_local);

// ---- Record the quote (so the fare is durable + carried into book/Stripe) ----
// pickup_slug/dropoff_slug repurposed to hold the human address strings (the
// quotes schema is TEXT). Driver-routing address stays captured. fare_aud is
// the SELECTED-tier fare so book.php/Stripe charge the right amount later.
$now_utc    = gmdate('Y-m-d\TH:i:s\Z');
$expires_at = gmdate('Y-m-d\TH:i:s\Z', time() + 24 * 3600);
$ref = gen_ref('Q');

$pickup_label  = (string)($pickup['text']  ?? $pickup['address']  ?? ($pickup_resolved_slug ?: 'pickup'));
$dropoff_label = $dropoff_text !== '' ? $dropoff_text : 'dropoff';
$bags_total = $large + $carry + $oversize;

// Contact captured at QUOTE time (operator 2026-10-13): the phone field on the
// homepage/book-now/route-widget forms is now required before a price shows (name +
// email stay optional until full booking), so a real, chaseable lead exists even if
// the customer never continues. Persisted on the quote row itself, not just the log.
$quotePhoneRaw  = (string)($req['phone'] ?? '');
$quotePhoneNorm = normalize_au_phone($quotePhoneRaw);
$quoteName      = mb_substr(trim((string)($req['name'] ?? '')), 0, 100);
$hasRealPhone   = $quotePhoneNorm !== '' && !is_obviously_fake_au_phone($quotePhoneNorm);

try {
    $db = sff_db();
    $stmt = $db->prepare("
        INSERT INTO quotes (ref, pickup_slug, dropoff_slug, pickup_at, pax, bags,
                            vehicle_class, fare_aud, distance_km, duration_min,
                            created_at, expires_at, phone, name)
        VALUES (:ref, :pickup, :dropoff, :pickup_at, :pax, :bags,
                :vc, :fare, :km, :min, :now, :exp, :phone, :name)
    ");
    $stmt->execute([
        ':ref'       => $ref,
        ':pickup'    => mb_substr($pickup_label, 0, 250),
        ':dropoff'   => mb_substr($dropoff_label, 0, 250),
        ':pickup_at' => $pickup_at_iso,
        ':pax'       => $pax,
        ':bags'      => $bags_total,
        ':vc'        => $vehicle_class,
        ':fare'      => $fare,
        ':km'        => $km,
        ':min'       => $minutes,
        ':now'       => $now_utc,
        ':exp'       => $expires_at,
        ':phone'     => $hasRealPhone ? $quotePhoneNorm : '',
        ':name'      => $quoteName,
    ]);
} catch (Exception $e) {
    log_line('route-fare: quote insert failed: ' . $e->getMessage());
    // Pricing still returns even if persistence hiccups — but flag no ref.
    $ref = '';
}

// Lead alert — SMS to the operator's own phone (reliable; email to this sending
// domain sometimes lands in Hotmail spam, same reason book.php uses both). Fires on
// EVERY quote with a real phone, whether or not the customer ever books, so a lead
// can be chased manually. Best-effort — never blocks the price response.
if ($hasRealPhone && $ref !== '') {
    try {
        $opSms = env('OPERATOR_SMS') ?: '+61480782608';
        $leadRoute = "{$pickup_label} → {$dropoff_label}";
        $leadMsg = "[SFF LEAD] {$ref}: {$leadRoute} - A\${$fare} {$vehicle_class} - {$quotePhoneNorm}"
                 . ($quoteName !== '' ? " ({$quoteName})" : '')
                 . ". Priced only, not booked yet — call/text to chase.";
        sff_send_sms($opSms, $leadMsg);
        $leadHtml = "<h3 style=\"margin:0 0 8px\">🔵 New priced lead (not booked yet)</h3>"
            . "<p>{$leadRoute} — A\${$fare} {$vehicle_class}. Ref {$ref}.</p>"
            . "<p>Phone: <strong>{$quotePhoneNorm}</strong>" . ($quoteName !== '' ? " · {$quoteName}" : '') . "</p>";
        sff_notify_operator("Lead {$ref} — {$leadRoute} A\${$fare}", $leadHtml);
    } catch (Throwable $e) {
        log_line('route-fare: lead notify failed: ' . $e->getMessage());
    }
}

record_attempt('routefare_quote', [
    'ip' => $ip, 'ref' => $ref, 'km' => $km, 'fare' => $fare,
    'vc' => $vehicle_class, 'hero' => $hero_used, 'airport' => $is_airport,
    'phone' => normalize_au_phone((string)($req['phone'] ?? '')),
]);

json_response([
    'ref'               => $ref,
    'regional'          => false,
    'fare_aud'          => $fare,
    'fares'             => $fares,
    'vehicle_class'     => $vehicle_class,
    'distance_km'       => $km,
    'duration_min'      => $minutes,
    'toll_aud'          => $toll_aud,
    'airport'           => $is_airport,
    'hero_override'     => $hero_used,
    'pickup_resolved'   => $pickup_resolved_slug,
    'dropoff_resolved'  => $is_airport ? 'sydney-airport' : '',
    'surcharge_applied' => $surcharge,
    'expires_at'        => $expires_at,
]);


// ---- Helpers --------------------------------------------------------------

/**
 * Is the dropoff a Sydney Airport terminal? Mirrors the keyword logic in
 * fare-calc.js::resolveDropoffSlug. Used only to flip the airport surcharge.
 */
function route_fare_is_airport(string $text): bool {
    $t = strtolower($text);
    if ($t === '') return false;
    if (strpos($t, 'sydney airport') !== false) return true;
    if (strpos($t, 'kingsford smith') !== false) return true;
    // "Mascot" + a terminal/airport cue (Mascot is also a suburb).
    if (strpos($t, 'mascot') !== false &&
        (strpos($t, 'airport') !== false || strpos($t, 'terminal') !== false ||
         preg_match('/\bt[123]\b/', $t))) {
        return true;
    }
    if (preg_match('/\bairport\b/', $t) && strpos($t, 'syd') !== false) return true;
    return false;
}

/**
 * Is the dropoff a STRICT-luggage destination — international airport (T1) or a
 * cruise terminal (White Bay / OPT) — where checked luggage is universal, so
 * 3+ pax always needs a people mover? Mirrors fare-calc.js STRICT_LUGGAGE_DESTS
 * via the same text→slug rules as resolveDropoffSlug(). Domestic (T2/T3) is NOT
 * strict (many domestic flyers are carry-on only) — checked FIRST so it wins
 * over the generic "airport" cue.
 */
function rf_is_strict_luggage_dest(string $text): bool {
    $t = strtolower(trim($text));
    if ($t === '') return false;
    // Match "T2"/"T3" AND "Terminal 2/3" AND "domestic" → NOT strict. (Bugfix
    // 2026-06-19: "SYD Terminal 2, … Mascot" was hitting the generic 'mascot' rule
    // below and being treated as international → wrongly bumped domestic runs to SUV.)
    if (preg_match('/\bt[23]\b|terminal\s*[23]|domestic/', $t)) return false; // T2/T3 (not strict)
    if (preg_match('/\bt1\b|terminal\s*1|international/', $t))  return true;  // T1 international
    if (preg_match('/airport|kingsford|mascot/', $t))  return true;  // generic airport → defaults to T1
    if (preg_match('/white\s*bay/', $t))               return true;  // White Bay cruise
    if (preg_match('/overseas|opt|circular\s*quay/', $t)) return true; // OPT cruise
    return false;
}

/**
 * Map a bare destination LABEL emitted by the booking form's picker
 * (e.g. "Domestic Airport", "International Airport", "White Bay Cruise
 * Terminal") to a precise, geocodable Sydney address so the Google Routes
 * call resolves reliably. Street addresses and anything unrecognised pass
 * through unchanged.
 *
 * Root cause of the 2026-06-07 "live pricing temporarily unavailable" failures:
 * the form sent "Domestic Airport", which Google can't geocode → NO_ROUTE/NO_KEY.
 */
function rf_canonical_place(string $text): string {
    $t = strtolower(trim($text));
    if ($t === '') return $text;
    $hasAirport = (strpos($t, 'airport') !== false);
    if ($hasAirport && (strpos($t, 'domestic') !== false || preg_match('/\bt[23]\b/', $t))) {
        return 'Sydney Airport T2 Domestic Terminal, Mascot NSW 2020';
    }
    if ($hasAirport && (strpos($t, 'international') !== false || preg_match('/\bt1\b/', $t))) {
        return 'Sydney Airport T1 International Terminal, Mascot NSW 2020';
    }
    if (strpos($t, 'sydney airport') !== false || strpos($t, 'kingsford smith') !== false) {
        return 'Sydney Airport, Mascot NSW 2020';
    }
    if (strpos($t, 'white bay') !== false) {
        return 'White Bay Cruise Terminal, James Craig Rd, Rozelle NSW 2039';
    }
    if (strpos($t, 'overseas passenger') !== false || $t === 'opt'
        || (strpos($t, 'circular quay') !== false && strpos($t, 'cruise') !== false)) {
        return 'Overseas Passenger Terminal, Circular Quay West, The Rocks NSW 2000';
    }
    return $text;
}

/**
 * Apply rf_canonical_place() to a parsed waypoint's text — but ONLY when the
 * customer didn't pick a precise Places result (a place_id or lat/lng is exact
 * and must win). Keeps free-text street addresses untouched.
 */
function rf_normalize_waypoint(array $wp): array {
    if (empty($wp)) return $wp;
    if (!empty($wp['placeId']) || isset($wp['lat'])) return $wp; // precise pick — leave it
    $raw   = (string)($wp['text'] ?? $wp['address'] ?? '');
    $canon = rf_canonical_place($raw);
    if ($canon !== $raw) {            // recognised airport/cruise terminal label
        $wp['address'] = $canon; $wp['text'] = $canon;
        return $wp;
    }
    // Free text the customer typed WITHOUT picking a suggestion (no place_id).
    // Bias geocoding to Sydney so ambiguous names ("Shangrila Hotel") resolve
    // instead of failing 'no_route'. Skip if they already gave a region/postcode.
    $t = strtolower($raw);
    $hasRegion = strpos($t, 'nsw') !== false || strpos($t, 'sydney') !== false
              || strpos($t, 'australia') !== false || preg_match('/\b2\d{3}\b/', $t);
    if ($raw !== '' && !$hasRegion) {
        $wp['address'] = $raw . ', Sydney NSW, Australia';
        $wp['text']    = $wp['address'];
    }
    return $wp;
}
