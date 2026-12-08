<?php
/**
 * api/config.php — shared bootstrap for every PHP endpoint in this directory.
 *
 * Targets PHP 7.4+. Avoids 8.0+ syntax (match, never return) so GoDaddy
 * shared-hosting PHP versions don't trip the parser.
 *
 * Provides:
 *   env(string $key, ?string $default = null): ?string
 *   sff_db(): PDO    -- creates schema on first call (idempotent)
 *   log_line(string $line): void
 *   load_locations(): array
 *   compute_fare(float $km, int $minutes, bool $airport, int $tolls,
 *                string $vehicle_class = 'sedan', string $pickup_at_local = '',
 *                int $route_toll = 0, bool $meet_greet = false,
 *                bool $second_pickup = false, int $fare_override = 0,
 *                array $fare_aud = []): int
 *   surcharge_multiplier(string $pickup_at_local): float  (1.00|1.10|1.15|1.25)
 *   json_response(array $payload, int $status = 200): void   (calls exit)
 *   gen_ref(string $prefix): string
 *   read_json_body(): array
 */

declare(strict_types=1);

// ---- .env loader (cached) ----
function env(string $key, $default = null) {
    static $loaded = null;
    if ($loaded === null) {
        $loaded = [];
        $envPath = __DIR__ . '/../.env';
        if (is_readable($envPath)) {
            foreach (file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#') continue;
                if (strpos($line, '=') === false) continue;
                $parts = explode('=', $line, 2);
                $k = trim($parts[0]);
                $v = trim($parts[1]);
                if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && $v[0] === $v[strlen($v) - 1]) {
                    $v = substr($v, 1, -1);
                }
                $loaded[$k] = $v;
            }
        }
    }
    if (array_key_exists($key, $loaded) && $loaded[$key] !== '') {
        return $loaded[$key];
    }
    return $default;
}


// ---- SQLite via PDO (self-bootstrapping schema) ----
function sff_db(): PDO {
    static $db = null;
    if ($db !== null) return $db;
    $rel = env('BOOKINGS_DB', '../storage/booking.sqlite');
    $path = (strpos($rel, '/') === 0) ? $rel : __DIR__ . '/' . $rel;
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    $db = new PDO('sqlite:' . $path, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA foreign_keys = ON');
    $db->exec('PRAGMA journal_mode = WAL');
    sff_db_ensure_schema($db);
    return $db;
}

function sff_db_ensure_schema(PDO $db): void {
    $db->exec("
        CREATE TABLE IF NOT EXISTS quotes (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            ref           TEXT UNIQUE NOT NULL,
            pickup_slug   TEXT NOT NULL,
            dropoff_slug  TEXT NOT NULL,
            pickup_at     TEXT NOT NULL,
            pax           INTEGER NOT NULL,
            bags          INTEGER NOT NULL,
            vehicle_class TEXT NOT NULL,
            fare_aud      INTEGER NOT NULL,
            distance_km   REAL NOT NULL,
            duration_min  INTEGER NOT NULL,
            created_at    TEXT NOT NULL,
            expires_at    TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_quotes_ref ON quotes(ref);
    ");
    // Migration (operator 2026-10-13): phone is now captured at quote time, before full
    // booking, so a real lead exists even if the customer never continues — CREATE TABLE
    // IF NOT EXISTS above won't add columns to an already-existing older quotes table.
    // ALTER TABLE has no IF NOT EXISTS in SQLite, so guard with a column check instead.
    $quoteCols = array_column($db->query('PRAGMA table_info(quotes)')->fetchAll(), 'name');
    if (!in_array('phone', $quoteCols, true)) {
        $db->exec("ALTER TABLE quotes ADD COLUMN phone TEXT NOT NULL DEFAULT ''");
    }
    if (!in_array('name', $quoteCols, true)) {
        $db->exec("ALTER TABLE quotes ADD COLUMN name TEXT NOT NULL DEFAULT ''");
    }
    $db->exec("

        CREATE TABLE IF NOT EXISTS bookings (
            id                        INTEGER PRIMARY KEY AUTOINCREMENT,
            ref                       TEXT UNIQUE NOT NULL,
            quote_ref                 TEXT NOT NULL,
            name                      TEXT NOT NULL,
            phone                     TEXT NOT NULL,
            email                     TEXT NOT NULL,
            notes                     TEXT,
            pickup_slug               TEXT NOT NULL,
            dropoff_slug              TEXT NOT NULL,
            pickup_at                 TEXT NOT NULL,
            pax                       INTEGER NOT NULL,
            bags                      INTEGER NOT NULL,
            vehicle_class             TEXT NOT NULL,
            fare_aud                  INTEGER NOT NULL,
            stripe_session_id         TEXT UNIQUE NOT NULL,
            status                    TEXT NOT NULL,
            upgrade_offered_at        TEXT,
            upgrade_choice            TEXT,
            luxmove_handoff_ref       TEXT,
            luxmove_assigned_vehicle  TEXT,
            dispatched_to             TEXT,
            created_at                TEXT NOT NULL,
            confirmed_at              TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_bookings_ref ON bookings(ref);
        CREATE INDEX IF NOT EXISTS idx_bookings_stripe ON bookings(stripe_session_id);

        CREATE TABLE IF NOT EXISTS upgrade_attempts (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            booking_ref   TEXT NOT NULL,
            attempted_at  TEXT NOT NULL,
            result        TEXT NOT NULL,
            error_message TEXT
        );
        CREATE INDEX IF NOT EXISTS idx_upgrade_booking ON upgrade_attempts(booking_ref);

        CREATE TABLE IF NOT EXISTS phone_verifications (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            phone       TEXT NOT NULL,
            token       TEXT UNIQUE NOT NULL,
            ip          TEXT,
            verified_at TEXT NOT NULL,
            expires_at  TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_phoneverif_token ON phone_verifications(token);
        CREATE INDEX IF NOT EXISTS idx_phoneverif_phone ON phone_verifications(phone);

        CREATE TABLE IF NOT EXISTS rate_limit_events (
            id     INTEGER PRIMARY KEY AUTOINCREMENT,
            bucket TEXT NOT NULL,
            ts     TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_rl_bucket_ts ON rate_limit_events(bucket, ts);
    ");
}


// ---- Client IP (honour CF, fall back to REMOTE_ADDR) ----
function client_ip(): string {
    $ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return (string)$ip;
}


// ---- Rate limiting (CLAUDE.md §21) ----
// Returns true if the action is allowed (and records the event). Returns false
// if the bucket is over $max events within $window_sec.
function rate_limit_check(string $bucket, int $max, int $window_sec): bool {
    $db = sff_db();
    $now = time();
    $threshold = gmdate('Y-m-d H:i:s', $now - $window_sec);
    // Prune stale events for this bucket
    $del = $db->prepare("DELETE FROM rate_limit_events WHERE bucket = :b AND ts < :t");
    $del->execute([':b' => $bucket, ':t' => $threshold]);
    // Count surviving events
    $cnt = $db->prepare("SELECT COUNT(*) AS n FROM rate_limit_events WHERE bucket = :b");
    $cnt->execute([':b' => $bucket]);
    $n = (int) $cnt->fetch()['n'];
    if ($n >= $max) return false;
    $ins = $db->prepare("INSERT INTO rate_limit_events (bucket, ts) VALUES (:b, :t)");
    $ins->execute([':b' => $bucket, ':t' => gmdate('Y-m-d H:i:s', $now)]);
    return true;
}


// ---- AU phone normalisation + fake-number prefilter (CLAUDE.md §21) ----
function normalize_au_phone(string $phone): string {
    $p = preg_replace('/[^\d+]/', '', $phone);
    if (strlen($p) === 10 && $p[0] === '0') {
        $p = '+61' . substr($p, 1);
    } elseif (strlen($p) === 11 && substr($p, 0, 2) === '61') {
        $p = '+' . $p;
    } elseif (strlen($p) === 9 && $p[0] === '4') {
        $p = '+61' . $p;
    }
    return $p;
}

function is_obviously_fake_au_phone(string $phone): bool {
    $p = normalize_au_phone($phone);
    // AU numbers: strict mobile check (+614XXXXXXXX).
    if (strpos($p, '+61') === 0) {
        if (!preg_match('/^\+614\d{8}$/', $p)) return true;
        $digits = substr($p, 3); // e.g. 412345678
        if (preg_match('/^(\d)\1{8}$/', $digits)) return true; // all-same-digit
        if (substr($digits, 0, 4) === '4000') return true;     // 04000XXXXX placeholder
        return false;
    }
    // International E.164 (overseas customers booking a Sydney transfer):
    // +<country><subscriber>, 8–15 digits total. Twilio Verify + Stripe both
    // handle these; we only screen out obvious junk. Customers MUST include the
    // country code (e.g. +447911123456) — a bare national number won't normalise.
    if (preg_match('/^\+[1-9]\d{7,14}$/', $p)) {
        if (preg_match('/^(\d)\1+$/', substr($p, 1))) return true; // all-same-digit
        return false;
    }
    // No +, too short, or national-format-without-country-code → unusable.
    return true;
}


// ---- Verified-phone token (issued by sms-verify-check, consumed by book.php) ----
function verified_phone_token_create(string $phone, string $ip, int $ttl_sec = 3600): string {
    $token = bin2hex(random_bytes(24));
    $now = time();
    $db = sff_db();
    $db->prepare("INSERT INTO phone_verifications (phone, token, ip, verified_at, expires_at) VALUES (:p, :t, :i, :v, :e)")
       ->execute([
           ':p' => $phone,
           ':t' => $token,
           ':i' => $ip,
           ':v' => gmdate('Y-m-d H:i:s', $now),
           ':e' => gmdate('Y-m-d H:i:s', $now + $ttl_sec),
       ]);
    return $token;
}

function verified_phone_token_check(string $token, string $phone): bool {
    if ($token === '' || $phone === '') return false;
    $db = sff_db();
    $stmt = $db->prepare("SELECT expires_at FROM phone_verifications WHERE token = :t AND phone = :p LIMIT 1");
    $stmt->execute([':t' => $token, ':p' => $phone]);
    $row = $stmt->fetch();
    if (!$row) return false;
    return strtotime($row['expires_at']) >= time();
}


// ---- Attempt log (CLAUDE.md §21 anti-fraud baseline) ----
function record_attempt(string $kind, array $context = []): void {
    $rel = env('ATTEMPTS_LOG', '../storage/booking_attempts.log');
    $path = (strpos($rel, '/') === 0) ? $rel : __DIR__ . '/' . $rel;
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $ts = gmdate('Y-m-d H:i:s') . 'Z';
    $line = $ts . "\t" . $kind . "\t" . json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    @file_put_contents($path, $line . "\n", FILE_APPEND | LOCK_EX);
}


// ---- Webhook log ----
function log_line(string $line): void {
    $rel = env('WEBHOOK_LOG', '../storage/webhook.log');
    $path = (strpos($rel, '/') === 0) ? $rel : __DIR__ . '/' . $rel;
    $dir = dirname($path);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $ts = gmdate('Y-m-d H:i:s') . 'Z';
    @file_put_contents($path, "[$ts] $line\n", FILE_APPEND | LOCK_EX);
}


function sff_telegram_notify(string $text): bool {
    // Instant booking alert to the operator's Telegram (chat in TELEGRAM_DRIVER_GROUP_ID).
    // Reliable + free, independent of Twilio SMS. Best-effort; never blocks a booking.
    $tok  = (string) env('TELEGRAM_BOT_TOKEN');
    $chat = (string) env('TELEGRAM_DRIVER_GROUP_ID');
    if ($tok === '' || $chat === '') return false;
    $ch = curl_init("https://api.telegram.org/bot{$tok}/sendMessage");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'chat_id' => $chat,
            'text'    => $text,
            'disable_web_page_preview' => 'true',
        ]),
        CURLOPT_TIMEOUT        => 8,
    ]);
    $resp   = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $resp !== false && $status >= 200 && $status < 300;
}


// ---- locations.json loader (reads from api/locations.json — deployed) ----
function load_locations(): array {
    static $loc = null;
    if ($loc !== null) return $loc;
    $path = __DIR__ . '/locations.json';
    if (!is_readable($path)) {
        throw new RuntimeException('locations.json missing in api/ — run scripts/build_locations_json.py and redeploy');
    }
    $loc = json_decode(file_get_contents($path), true);
    if (!is_array($loc)) {
        throw new RuntimeException('locations.json is not valid JSON');
    }
    return $loc;
}


// ---- Fare formula (lockstep with scripts/generate_routes.py) ----
// $tolls       = destination access/rank fee (T1/T2 rank $5, White Bay $3, OPT $2)
// $route_toll  = per-route corridor toll, ONE-WAY (M5/M8/WestConnex/etc).
//                Doubled inside this function for return-trip charging
//                (driver returns, Sydney toll roads charge both directions).
//                Access fee not doubled — paid only on drop-off.
// -- Day/time-aware surcharge (lockstep) ----------------------------
// Replaces the old flat late-night ×1.20. Sydney local time:
//   Mon–Thu, before 22:00 ............................ ×1.00 (base)
//   Mon–Thu, 22:00–05:59 ............................. ×1.10  (weeknight)
//   Fri/Sat/Sun OR NSW public holiday, 06:00–21:59 ... ×1.15  (peak day)
//   Fri/Sat/Sun OR NSW public holiday, 22:00–05:59 ... ×1.25  (peak night)
// Night REPLACES the daytime rate — the two never stack.
// NSW public-holiday dates sourced from the Lux Move GCP fare-data.json
// publicHolidays list (the operator's maintained NSW PH calendar — shared
// infra, CLAUDE.md §2). Keep identical across all three lockstep files
// (fare-calc.js / generate_routes.py / config.php).
const NSW_PUBLIC_HOLIDAYS = [
    // 2026
    '2026-01-01', '2026-01-26', '2026-04-03', '2026-04-04', '2026-04-05',
    '2026-04-06', '2026-04-25', '2026-06-08', '2026-08-03', '2026-10-05',
    '2026-12-25', '2026-12-26', '2026-12-28',
    // 2027
    '2027-01-01', '2027-01-26', '2027-03-26', '2027-03-27', '2027-03-28',
    '2027-03-29', '2027-04-25', '2027-06-14', '2027-10-04', '2027-12-25',
    '2027-12-27', '2027-12-28',
];

// Returns 1.00 | 1.10 | 1.15 | 1.25 for a Sydney-local "YYYY-MM-DDTHH:MM"
// string. Empty/unparseable input → 1.00 (no surcharge).
function surcharge_multiplier(string $pickup_at_local): float {
    if ($pickup_at_local === '') return 1.00;
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):/', $pickup_at_local, $m)) {
        return 1.00;
    }
    $y = (int) $m[1]; $mo = (int) $m[2]; $d = (int) $m[3]; $hour = (int) $m[4];
    $date_str = sprintf('%s-%s-%s', $m[1], $m[2], $m[3]);
    // 0=Sun … 6=Sat (PHP date('w') on a UTC-constructed date — day-of-week only).
    $dow = (int) date('w', mktime(12, 0, 0, $mo, $d, $y));
    $is_night = ($hour >= 22 || $hour < 6);
    // "Peak" = Fri(5) / Sat(6) / Sun(0) OR a NSW public holiday.
    $is_peak_day = in_array($dow, [5, 6, 0], true) ||
                   in_array($date_str, NSW_PUBLIC_HOLIDAYS, true);
    if ($is_peak_day) return $is_night ? 1.25 : 1.15;
    return $is_night ? 1.10 : 1.00;  // Mon–Thu
}

function compute_fare(
    float $km, int $minutes, bool $airport, int $tolls,
    string $vehicle_class = 'sedan', string $pickup_at_local = '',
    int $route_toll = 0,
    bool $meet_greet = false, bool $second_pickup = false,
    int $fare_override = 0,
    array $fare_aud = []
): int {
    $flagfall = 4.20;
    $per_km   = 2.50;
    $per_min  = 0.80;
    $airport_surcharge = 4.50;
    $operator_margin = 0.25;   // lockstep with scripts/generate_routes.py OPERATOR_MARGIN
    $airport_min_sedan = 45;   // operator 2026-09-27: airport trips under ~$85-90 can't cover the job (lockstep: generate_routes.py / fare-calc.js AIRPORT_MIN_SEDAN)

    // Wave 2 explicit per-tier fares — `$fare_aud` is a {sedan,suv,maxi}
    // array emitted into locations.json for routes whose operator-signed-off
    // SUV/maxi prices don't follow the 1.15× / 1.50× multiplier exactly
    // (e.g. Wollongong SUV = $270, not the formulaic $275). When present
    // for the picked tier, it wins over both override+multiplier AND
    // formula. Late-night and extras still apply on top.
    if (!empty($fare_aud) && isset($fare_aud[$vehicle_class]) &&
        (int) $fare_aud[$vehicle_class] > 0) {
        $fare = (int) $fare_aud[$vehicle_class];
    } else {
        if ($fare_override > 0) {
            // Hand-curated hero-route sedan fare (Wave 0 ROUTE_FARE_OVERRIDES).
            // Replaces the formula-derived sedan base. Multipliers + extras still apply.
            $sedan_fare = $fare_override;
        } else {
            $base = $flagfall + ($per_km * $km) + ($per_min * $minutes) + $tolls + ($route_toll * 2);  // RETURN toll — charged both ways (operator 2026-06-06: covers driver's return drive + the harbour bridge/tunnel one-way tolling)
            if ($airport) $base += $airport_surcharge;
            $base = $base * (1.0 + $operator_margin);
            // Round UP to nearest A$5 (operator absorbs the margin)
            $sedan_fare = (int) (ceil($base / 5.0) * 5);
        }
        if ($airport && $sedan_fare < $airport_min_sedan) $sedan_fare = $airport_min_sedan;

        $mult = 1.00;
        switch ($vehicle_class) {
            case 'suv':        $mult = 1.15; break;
            case 'maxi':       $mult = 1.50; break;
            case 'wheelchair': $mult = 1.50; break; // van-based, priced at maxi parity (operator 2026-09-24)
            default:           $mult = 1.00; break;
        }
        // Sedan tier IS the sedan_fare (override OR formula already $5-rounded).
        // Don't re-round through ceil() — it silently inflates curated overrides
        // like $128 to $130. Only round when a non-1.0 multiplier is applied.
        if ($mult === 1.00) {
            $fare = (int) $sedan_fare;
        } else {
            $fare = (int) (ceil(($sedan_fare * $mult) / 5.0) * 5);
        }
    }

    // Day/time surcharge applied AFTER the vehicle multiplier, re-rounded UP
    // to A$5 (CLAUDE.md §22.2 step 3). ×1.00 is a no-op.
    $surcharge = surcharge_multiplier($pickup_at_local);
    if ($surcharge !== 1.00) {
        $fare = (int) (ceil(($fare * $surcharge) / 5.0) * 5);
    }
    // Extras: added AFTER the A$5 rounding so the price increment shown to
    // the customer is exact.
    if ($meet_greet)    $fare += 25;
    if ($second_pickup) $fare += 15;
    return $fare;
}

/**
 * 13cabs-competitive HILLS DISTRICT maxi fare (operator 2026-06-11).
 *
 * Hills District → airport is a long maxi run where our standard 1.50× stack came
 * out ~$180 over 13cabs (Kellyville→T1 $415 vs 13cabs day $235 / night $263), so
 * families/groups price-checking 13cabs walk. For HILLS pickups only (region
 * 'hills') we instead approximate 13cabs' FIXED maxi fare with a metered-style
 * formula and add a flat $30 margin. Day ≈ 13cabs day + $30; ×1.13 at night
 * (22:00–05:59) ≈ 13cabs night + $30. CBD and every other region keep normal
 * pricing. Single source of truth — agent-quote.php / route-fare.php / quote.php
 * all call this. TUNE the 4 constants against more 13cabs spot-checks.
 */
function sff_competitive_fixed_fares(?string $slug = null): ?array {
    // EXACT 13cabs-matched FLAT fares for suburbs where the distance-fitted
    // sff_hills_fare() line over-reads (close-to-airport North Shore). The line was
    // calibrated on far 27–42 km Hills suburbs; Mosman (18 km) came out $120 when
    // 13cabs sells it ~$92 and the operator's cap is $110. 13cabs does NOT night-
    // surge these head-to-head routes, so they're flat. Single source of truth used
    // by route-fare.php / quote.php / agent-quote.php. Returns the per-tier array,
    // or null → caller falls back to sff_hills_fare(). Add suburbs as 13cabs quotes
    // are confirmed. (operator 2026-06-17)
    static $FIXED = [
        // Upper North Shore / Hills / Northern Beaches — PREMIUM positioning (operator
        // 2026-09-27), NOT competitive-cheap like the rest of this table. This demographic
        // pays for a professional driver and certainty, not the lowest number — so instead
        // of matching 13cabs we price ABOVE their NIGHT tariff and hold that price flat at
        // all hours ("same price day or night" — literally true only for suburbs in this
        // table). Method: 13cabs night + ~7% (same premium the regional Bargo method uses
        // over a night benchmark), rounded up to $5; SUV = sedan x1.15 (standard multiplier,
        // 13cabs has no SUV tier to benchmark against); maxi = 13cabs night maxi + ~7%;
        // wheelchair = maxi parity. Add more suburbs only from a real 13cabs night quote —
        // do not interpolate/guess the rest of the cluster from this one data point.
        // Hornsby: 13cabs app, sedan $177.28, maxi $246, 10pm quote (operator 2026-09-27).
        'hornsby'     => ['sedan' => 190, 'suv' => 220, 'maxi' => 265, 'wheelchair' => 265],
        // North Shore — close to airport, distance line over-reads (operator 2026-06-17)
        'mosman'      => ['sedan' => 110, 'suv' => 118, 'maxi' => 155, 'wheelchair' => 110],
        // Western — region 'western' is NOT in the Hills/North distance-line gate, so
        // these are matched explicitly. 13cabs Seven Hills→T1: sedan $140.74, maxi
        // $197.65 (flat, any hour). +~$15 sedan / modest maxi margin. (operator 2026-06-17)
        'seven-hills' => ['sedan' => 155, 'suv' => 170, 'maxi' => 210, 'wheelchair' => 155],
        // Northern Beaches — 13cabs Manly→T2 (incl. 5am) = $126. Operator cap: a 2-pax
        // fare ≤ $128. SUV only a small premium (bags shouldn't inflate the fare). (2026-06-19)
        'manly'       => ['sedan' => 128, 'suv' => 138, 'maxi' => 185, 'wheelchair' => 128],
        // Far suburbs NOT in the km matrix — explicit so they resolve from free text
        // AND price at 13cabs+$10 (far-suburb corridors differ, can't fit one line).
        // 13cabs: Colyton→airport $179, Mount Colah→airport $239. (operator 2026-06-19)
        'colyton'     => ['sedan' => 189, 'suv' => 199, 'maxi' => 245, 'wheelchair' => 189],
        'mount-colah' => ['sedan' => 249, 'suv' => 259, 'maxi' => 305, 'wheelchair' => 249],
        // Illawarra — 13cabs is CALL-ONLY for regional, so our fixed fare is the edge.
        // Market: Wollongong→airport metered ~$180–200; operator benchmark ~$240.
        // These are the ≤80km AIRPORT-direction fares (auto-quote). The →Sydney-CBD
        // direction (~85–90km, >80km) goes to request-a-quote (~$270). (operator 2026-06-20)
        'wollongong'      => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'figtree'         => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'north-wollongong'=> ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'thirroul'        => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'corrimal'        => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'fairy-meadow'    => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'bulli'           => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'woonona'         => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'port-kembla'     => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'helensburgh'     => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'austinmer'       => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'wombarra'        => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'towradgi'        => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'warrawong'       => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        // Springwood (lower Blue Mountains) resolves at ~73km ≤80, so it hits THIS table
        // (the regional >80km block never fires for it). Pinned to the Blue Mountains
        // $320 anchor so it doesn't fall to the cheaper metro line. (operator 2026-06-20)
        'springwood'      => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        // Dapto (85km), Kiama (120km), Shellharbour (95km), Gerringong (115km), Oak Flats (90km),
        // Albion Park (92km), Berry (118km) are >80km → request-a-quote (data fare = reference).
    ];
    if ($slug === null) return $FIXED;     // full table (route-fare adds these slugs to the resolver list)
    return $FIXED[$slug] ?? null;
}


function sff_regional_fixed_fares(?string $slug = null): ?array {
    // REGIONAL (>80km) FIXED FARES — anchored 1:1 to the operator's own Lux Move
    // hire-car `longDistance` rate table (~/Desktop/luxmove/data/fare-data.json).
    // Decision 2026-06-20: to AUTOMATE regional booking (no manual call-back), every
    // regional destination returns a fixed auto-quotable price. Anchoring to the
    // operator's validated hire-car rates means SFFT can never undercut its own cost.
    // Tiers: sedan / suv / maxi(=Lux Move "mover") / wheelchair(=sedan). Single source
    // of truth used by route-fare.php / quote.php / agent-quote.php for the >80km path.
    // Unknown regional destinations (not here) still fall back to request-a-quote.
    static $REG = [
        // — Illawarra / Wollongong LGA — $240 benchmark band. These ALSO live in the
        // ≤80km competitive table, but the live Maps distance for some (Wollongong 81km,
        // North Wollongong 82km, Corrimal/Port Kembla ~84km) reads just OVER the 80km
        // cutoff, so the competitive block doesn't fire and they'd fall to request-a-quote.
        // Listing them here guarantees an auto-quote on the >80km path regardless of which
        // side of the cutoff the matrix lands. Same $280 anchor as the competitive table.
        // (operator 2026-06-24 — closes the Wollongong→airport "no price" gap.)
        'wollongong'      => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'north-wollongong'=> ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'figtree'         => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'corrimal'        => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'thirroul'        => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'fairy-meadow'    => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'bulli'           => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'woonona'         => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'towradgi'        => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'port-kembla'     => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'warrawong'       => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        // — Illawarra south / Shellharbour LGA (Lux Move: shellharbour 320/350/390) —
        'shellharbour'    => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'oak-flats'       => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'albion-park'     => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'dapto'           => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280], // Wollongong LGA (85km)
        // — Kiama LGA (Lux Move: kiama 320/350/390) —
        'kiama'           => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'gerringong'      => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        // Berry (118km) sits inland at the foot of the Highlands escarpment — an off-
        // highway detour, so it's priced on the Southern Highlands $340 band, a notch
        // above the coastal Kiama/Gerringong $320. (operator 2026-06-29)
        'berry'           => ['sedan' => 340, 'suv' => 370, 'maxi' => 420, 'wheelchair' => 340],
        // — Southern Highlands (Lux Move: bowral/southern-highlands 340/380/430; mittagong 330/370/420) —
        'bowral'          => ['sedan' => 340, 'suv' => 380, 'maxi' => 430, 'wheelchair' => 340],
        'robertson'       => ['sedan' => 340, 'suv' => 380, 'maxi' => 430, 'wheelchair' => 340],
        'moss-vale'       => ['sedan' => 340, 'suv' => 380, 'maxi' => 430, 'wheelchair' => 340],
        'berrima'         => ['sedan' => 340, 'suv' => 380, 'maxi' => 430, 'wheelchair' => 340],
        'bundanoon'       => ['sedan' => 340, 'suv' => 380, 'maxi' => 430, 'wheelchair' => 340],
        'mittagong'       => ['sedan' => 330, 'suv' => 370, 'maxi' => 420, 'wheelchair' => 330],
        // Wollondilly / Southern Highlands approach, priced as a gradient just under the Mittagong
        // $330 anchor (operator 2026-09-26: Bargo 300 · Yanderra 320 · Colo Vale 325, hire-car parity
        // preserved — do NOT drop to a 'middle' taxi/hire-car price without operator sign-off).
        // BARGO is time-tiered off the operator's 13cabs benchmark (Domestic T2 -> Bargo Sports
        // Ground: 13cabs day sedan $260, Mon night $298 / Sat 10pm $300; maxi $429 / $435).
        // Operator take (2026-09-26): Mon-Fri day $295 · night 22:00-05:59 (every night) $320 ·
        // weekend/public-holiday DAY $290. SUV = x1.15, People Mover = x1.45 (13cabs' own ratio),
        // wheelchair = maxi. Tiered slugs SKIP the generic Fri/Sat-night +$20 (night tier already
        // prices it — 13cabs adds ~nothing for Sat vs Mon night).
        // University campuses + suburbs the regional pages point at (operator 2026-09-27 GBP services):
        // priced on their parent region's anchor so a UOW / UoN address auto-quotes instead of falling to request-a-quote.
        'keiraville'      => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'gwynneville'     => ['sedan' => 280, 'suv' => 310, 'maxi' => 350, 'wheelchair' => 280],
        'callaghan'       => ['sedan' => 545, 'suv' => 600, 'maxi' => 670, 'wheelchair' => 545],
        'bargo'           => ['sedan' => 295, 'suv' => 340, 'maxi' => 430, 'wheelchair' => 430,
            'night'       => ['sedan' => 320, 'suv' => 370, 'maxi' => 465, 'wheelchair' => 465],
            'weekend_day' => ['sedan' => 290, 'suv' => 335, 'maxi' => 425, 'wheelchair' => 425]],
        // YANDERRA / COLO VALE: same method as Bargo (see CLAUDE.md §14b) — day fare interpolated by
        // distance between Bargo ($295 @ ~82km, 13cabs-anchored) and Mittagong ($330 @ ~105km, hire-car
        // cap); night = day +$25; weekend/PH day = day -$5; SUV x1.15, maxi x1.45 (ceil to $5).
        // NO direct 13cabs quote yet — replace with 13cabs+premium once operator supplies one.
        'yanderra'        => ['sedan' => 320, 'suv' => 370, 'maxi' => 465, 'wheelchair' => 465,
            'night'       => ['sedan' => 345, 'suv' => 400, 'maxi' => 505, 'wheelchair' => 505],
            'weekend_day' => ['sedan' => 315, 'suv' => 365, 'maxi' => 460, 'wheelchair' => 460]],
        'colo-vale'       => ['sedan' => 325, 'suv' => 375, 'maxi' => 475, 'wheelchair' => 475,
            'night'       => ['sedan' => 350, 'suv' => 405, 'maxi' => 510, 'wheelchair' => 510],
            'weekend_day' => ['sedan' => 320, 'suv' => 370, 'maxi' => 465, 'wheelchair' => 465]],
        // — Shoalhaven / Jervis Bay (Lux Move: nowra/south-coast 390/440/500) —
        'nowra'           => ['sedan' => 390, 'suv' => 440, 'maxi' => 500, 'wheelchair' => 390],
        'bomaderry'       => ['sedan' => 390, 'suv' => 440, 'maxi' => 500, 'wheelchair' => 390],
        'huskisson'       => ['sedan' => 390, 'suv' => 440, 'maxi' => 500, 'wheelchair' => 390],
        'vincentia'       => ['sedan' => 390, 'suv' => 440, 'maxi' => 500, 'wheelchair' => 390],
        'culburra-beach'  => ['sedan' => 390, 'suv' => 440, 'maxi' => 500, 'wheelchair' => 390],
        // Ulladulla/Mollymook are ~200km — past the Lux Move table. Operator-set
        // (2026-06-20, "good for now"): scaled above Nowra. Revisit when confirmed.
        'ulladulla'       => ['sedan' => 560, 'suv' => 600, 'maxi' => 670, 'wheelchair' => 560],
        'mollymook'       => ['sedan' => 560, 'suv' => 600, 'maxi' => 670, 'wheelchair' => 560],
        // Far south coast (Eurobodalla) — all past the Lux Move table, operator distance
        // estimates erring high to protect margin on 280–345km runs (2026-06-20).
        'batemans-bay'    => ['sedan' => 700, 'suv' => 790, 'maxi' => 890, 'wheelchair' => 700],
        'mogo'            => ['sedan' => 700, 'suv' => 790, 'maxi' => 890, 'wheelchair' => 700],
        'moruya'          => ['sedan' => 760, 'suv' => 860, 'maxi' => 970, 'wheelchair' => 760],
        'tuross-head'     => ['sedan' => 780, 'suv' => 880, 'maxi' => 990, 'wheelchair' => 780],
        'narooma'         => ['sedan' => 840, 'suv' => 950, 'maxi' => 1070, 'wheelchair' => 840],
        // Sapphire Coast / Bega Valley — far south, 390–480km, operator estimates (err high).
        // Bermagui + Pambula in the engine as satellites (no dedicated page). (2026-06-20)
        'bermagui'        => ['sedan' => 950, 'suv' => 1070, 'maxi' => 1200, 'wheelchair' => 950],
        'bega'            => ['sedan' => 1050, 'suv' => 1180, 'maxi' => 1330, 'wheelchair' => 1050],
        'tathra'          => ['sedan' => 1080, 'suv' => 1210, 'maxi' => 1360, 'wheelchair' => 1080],
        'merimbula'       => ['sedan' => 1120, 'suv' => 1260, 'maxi' => 1420, 'wheelchair' => 1120],
        'pambula'         => ['sedan' => 1130, 'suv' => 1270, 'maxi' => 1430, 'wheelchair' => 1130],
        'eden'            => ['sedan' => 1170, 'suv' => 1320, 'maxi' => 1480, 'wheelchair' => 1170],
        // Mid north coast — past the Lux Move table, operator distance estimates (err high)
        // on 310–390km runs (2026-06-20). Wauchope shares Port Macquarie's fare.
        'forster'         => ['sedan' => 770, 'suv' => 870, 'maxi' => 980, 'wheelchair' => 770],
        'taree'           => ['sedan' => 800, 'suv' => 900, 'maxi' => 1010, 'wheelchair' => 800],
        'old-bar'         => ['sedan' => 820, 'suv' => 920, 'maxi' => 1040, 'wheelchair' => 820],
        'laurieton'       => ['sedan' => 870, 'suv' => 980, 'maxi' => 1100, 'wheelchair' => 870],
        'port-macquarie'  => ['sedan' => 900, 'suv' => 1010, 'maxi' => 1140, 'wheelchair' => 900],
        'wauchope'        => ['sedan' => 900, 'suv' => 1010, 'maxi' => 1140, 'wheelchair' => 900],
        // Coffs coast — 420–565km, operator estimates (err high). Kempsey + Woolgoolga
        // in the engine as satellites (no dedicated page). (2026-06-20)
        'kempsey'         => ['sedan' => 1000, 'suv' => 1130, 'maxi' => 1270, 'wheelchair' => 1000],
        'south-west-rocks'=> ['sedan' => 1050, 'suv' => 1180, 'maxi' => 1330, 'wheelchair' => 1050],
        'nambucca-heads'  => ['sedan' => 1170, 'suv' => 1320, 'maxi' => 1480, 'wheelchair' => 1170],
        'coffs-harbour'   => ['sedan' => 1280, 'suv' => 1440, 'maxi' => 1620, 'wheelchair' => 1280],
        'sawtell'         => ['sedan' => 1290, 'suv' => 1450, 'maxi' => 1630, 'wheelchair' => 1290],
        'woolgoolga'      => ['sedan' => 1330, 'suv' => 1500, 'maxi' => 1690, 'wheelchair' => 1330],
        // Northern Rivers — 600–770km, the longest NSW road runs. Operator estimates (err
        // high). Tweed Heads in the engine as a satellite (no page). (2026-06-20)
        'grafton'         => ['sedan' => 1400, 'suv' => 1570, 'maxi' => 1770, 'wheelchair' => 1400],
        'yamba'           => ['sedan' => 1470, 'suv' => 1650, 'maxi' => 1860, 'wheelchair' => 1470],
        'lismore'         => ['sedan' => 1530, 'suv' => 1720, 'maxi' => 1930, 'wheelchair' => 1530],
        'ballina'         => ['sedan' => 1580, 'suv' => 1770, 'maxi' => 1990, 'wheelchair' => 1580],
        'byron-bay'       => ['sedan' => 1620, 'suv' => 1820, 'maxi' => 2050, 'wheelchair' => 1620],
        'tweed-heads'     => ['sedan' => 1780, 'suv' => 2000, 'maxi' => 2250, 'wheelchair' => 1780],
        // — Broader Lux Move longDistance areas (existing/earlier-wave pages) —
        'blue-mountains'  => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'katoomba'        => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'leura'           => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'springwood'      => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'blackheath'      => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'wentworth-falls' => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'hazelbrook'      => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'mount-victoria'  => ['sedan' => 320, 'suv' => 350, 'maxi' => 390, 'wheelchair' => 320],
        'central-coast'   => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'gosford'         => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'point-clare'     => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'west-gosford'    => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'east-gosford'    => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'terrigal'        => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'tuggerah'        => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'wyong'           => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        // Central Coast towns mapped to the nearest Lux Move anchor (Gosford 220 /
        // Terrigal 260 / Wyong 270). Woy Woy peninsula ≈ Gosford. (operator 2026-06-20)
        'the-entrance'    => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'avoca-beach'     => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'ettalong-beach'  => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'umina-beach'     => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'woy-woy'         => ['sedan' => 390, 'suv' => 430, 'maxi' => 480, 'wheelchair' => 390],
        'newcastle'       => ['sedan' => 545, 'suv' => 600, 'maxi' => 670, 'wheelchair' => 545],
        'lake-macquarie'  => ['sedan' => 380, 'suv' => 420, 'maxi' => 470, 'wheelchair' => 380],
        // Newcastle suburbs → Lux Move newcastle anchor 360/400/450.
        'merewether'      => ['sedan' => 360, 'suv' => 400, 'maxi' => 450, 'wheelchair' => 360],
        'hamilton'        => ['sedan' => 360, 'suv' => 400, 'maxi' => 450, 'wheelchair' => 360],
        'mayfield'        => ['sedan' => 360, 'suv' => 400, 'maxi' => 450, 'wheelchair' => 360],
        // Lake Macquarie towns → Lux Move lake-macquarie anchor 380/420/470.
        'charlestown'     => ['sedan' => 560, 'suv' => 615, 'maxi' => 690, 'wheelchair' => 560],
        'belmont'         => ['sedan' => 560, 'suv' => 615, 'maxi' => 690, 'wheelchair' => 560],
        'warners-bay'     => ['sedan' => 380, 'suv' => 420, 'maxi' => 470, 'wheelchair' => 380],
        'toronto'         => ['sedan' => 380, 'suv' => 420, 'maxi' => 470, 'wheelchair' => 380],
        'swansea'         => ['sedan' => 560, 'suv' => 615, 'maxi' => 690, 'wheelchair' => 560],
        // Maitland repriced to operator benchmark 2026-09-20 ($545 sedan; SUV/mover
        // derived at the table's usual +10%/+23% → 545/600/670). Old 390/430/480 was
        // ~40% under. The rest of the Hunter band (newcastle, hunter-valley, cessnock,
        // port-stephens…) is the same-distance leak — pending operator sign-off.
        'maitland'        => ['sedan' => 545, 'suv' => 600, 'maxi' => 670, 'wheelchair' => 545],
        'hunter-valley'   => ['sedan' => 560, 'suv' => 615, 'maxi' => 690, 'wheelchair' => 560],
        // Hunter wine villages → Lux Move hunter-valley anchor 400/450/510.
        'pokolbin'        => ['sedan' => 560, 'suv' => 615, 'maxi' => 690, 'wheelchair' => 560],
        'lovedale'        => ['sedan' => 560, 'suv' => 615, 'maxi' => 690, 'wheelchair' => 560],
        'rothbury'        => ['sedan' => 560, 'suv' => 615, 'maxi' => 690, 'wheelchair' => 560],
        // Lower-Hunter towns → Lux Move maitland anchor 390/430/480.
        'cessnock'        => ['sedan' => 545, 'suv' => 600, 'maxi' => 670, 'wheelchair' => 545],
        'kurri-kurri'     => ['sedan' => 545, 'suv' => 600, 'maxi' => 670, 'wheelchair' => 545],
        // Singleton (200km, upper Hunter) is past the Lux Move table — operator estimate.
        'singleton'       => ['sedan' => 580, 'suv' => 640, 'maxi' => 715, 'wheelchair' => 580],
        'port-stephens'   => ['sedan' => 620, 'suv' => 680, 'maxi' => 765, 'wheelchair' => 620],
        // Port Stephens peninsula towns → the Lux Move port-stephens anchor 440/490/560.
        'nelson-bay'      => ['sedan' => 620, 'suv' => 680, 'maxi' => 765, 'wheelchair' => 620],
        'shoal-bay'       => ['sedan' => 620, 'suv' => 680, 'maxi' => 765, 'wheelchair' => 620],
        'anna-bay'        => ['sedan' => 620, 'suv' => 680, 'maxi' => 765, 'wheelchair' => 620],
        'fingal-bay'      => ['sedan' => 620, 'suv' => 680, 'maxi' => 765, 'wheelchair' => 620],
        'soldiers-point'  => ['sedan' => 620, 'suv' => 680, 'maxi' => 765, 'wheelchair' => 620],
        'salamander-bay'  => ['sedan' => 620, 'suv' => 680, 'maxi' => 765, 'wheelchair' => 620],
        'tea-gardens'     => ['sedan' => 440, 'suv' => 490, 'maxi' => 560, 'wheelchair' => 440],
        'goulburn'        => ['sedan' => 440, 'suv' => 490, 'maxi' => 560, 'wheelchair' => 440],
        'bathurst'        => ['sedan' => 460, 'suv' => 520, 'maxi' => 590, 'wheelchair' => 460],
        'orange'          => ['sedan' => 560, 'suv' => 640, 'maxi' => 720, 'wheelchair' => 560],
        // Central West / Tablelands — Lithgow anchored (~150km gateway); Mudgee/Oberon/Yass
        // are beyond the Lux Move table → operator estimates scaled by distance (2026-06-20).
        'lithgow'         => ['sedan' => 400, 'suv' => 450, 'maxi' => 510, 'wheelchair' => 400],
        'oberon'          => ['sedan' => 460, 'suv' => 520, 'maxi' => 590, 'wheelchair' => 460],
        'mudgee'          => ['sedan' => 620, 'suv' => 700, 'maxi' => 790, 'wheelchair' => 620],
        'yass'            => ['sedan' => 600, 'suv' => 680, 'maxi' => 770, 'wheelchair' => 600],
        'canberra'        => ['sedan' => 1000, 'suv' => 1100, 'maxi' => 1250, 'wheelchair' => 1000],
    ];
    if ($slug === null) return $REG;
    return $REG[$slug] ?? null;
}


/**
 * Resolve a regional fixed-fare row to the tier that applies at $pickup_at_local (Sydney local,
 * empty = now). Rows without 'night'/'weekend_day' keys are returned flat (callers then keep the
 * generic sff_weekend_night_surcharge). Tiered rows return the chosen tier's four fares plus
 * '_tiered' => true so callers skip that generic surcharge. Night (22:00-05:59, any day) wins
 * over weekend/public-holiday day. Returns null for a null row.
 */
function sff_regional_fares_at(?array $rg, string $pickup_at_local = ''): ?array {
    if ($rg === null) return null;
    if (!isset($rg['night']) && !isset($rg['weekend_day'])) return $rg;
    try {
        $tz = new DateTimeZone('Australia/Sydney');
        $dt = $pickup_at_local !== '' ? new DateTime($pickup_at_local, $tz) : new DateTime('now', $tz);
    } catch (Exception $e) { $dt = null; }
    $tier = $rg;
    if ($dt !== null) {
        $h   = (int) $dt->format('G');
        $dow = (int) $dt->format('N');  // 6=Sat 7=Sun
        $is_night = ($h >= 22 || $h < 6);
        $is_wkend = ($dow >= 6) || in_array($dt->format('Y-m-d'), NSW_PUBLIC_HOLIDAYS, true);
        if ($is_night && isset($rg['night']))              $tier = $rg['night'];
        elseif ($is_wkend && isset($rg['weekend_day']))    $tier = $rg['weekend_day'];
    }
    $out = [];
    foreach (['sedan', 'suv', 'maxi', 'wheelchair'] as $vc) { $out[$vc] = (int) $tier[$vc]; }
    $out['_tiered'] = true;
    return $out;
}

/**
 * Sydney CBD flat airport fares (operator 2026-09-27): "whole CBD, any hotel" = sedan $85, SUV and
 * People Mover $115 (wheelchair = People Mover). Day/night surcharges + extras still apply on top
 * (compute_fare's explicit-tier path). Used for any airport trip whose CBD end is inside the zone.
 */
function sff_cbd_airport_tiers(): array {
    return ['sedan' => 85, 'suv' => 115, 'maxi' => 115, 'wheelchair' => 115];
}

/**
 * True when a lat/lng falls inside the Sydney CBD zone: Circular Quay / The Rocks / Barangaroo /
 * Darling Harbour / Haymarket / Central / Hyde Park / Domain, PLUS Pyrmont (same fare as the city,
 * operator 2026-09-27). Ultimo, Surry Hills and Kings Cross are deliberately OUTSIDE. Coordinates come from a Places pick, so ANY hotel or
 * address inside the box qualifies regardless of how its text reads.
 */
function sff_in_cbd_zone(float $lat, float $lng): bool {
    if ($lat >= -33.8835 && $lat <= -33.8550 && $lng >= 151.1975 && $lng <= 151.2190) return true;
    // Pyrmont priced as CBD (operator 2026-09-27): peninsula west of Darling Harbour, north of Ultimo.
    return $lat >= -33.8770 && $lat <= -33.8620 && $lng >= 151.1880 && $lng < 151.1975;
}

function sff_weekend_night_surcharge(string $pickup_at_local = ''): int {
    // Flat +$20 on FRIDAY & SATURDAY nights (22:00–05:59 Sydney) — the genuine weekend
    // peak when 13cabs/Uber also surge and nobody price-checks. Flat the rest of the
    // week (kept deliberately narrow so we don't over-price off-peak). Empty input =
    // "now" → use current Sydney time. (operator 2026-06-19)
    try {
        $tz = new DateTimeZone('Australia/Sydney');
        $dt = $pickup_at_local !== '' ? new DateTime($pickup_at_local, $tz) : new DateTime('now', $tz);
    } catch (Exception $e) { return 0; }
    $dow = (int) $dt->format('N');  // 1=Mon … 7=Sun
    $h   = (int) $dt->format('G');  // 0–23
    if ($h >= 22 && ($dow === 5 || $dow === 6)) return 20;  // Fri/Sat 10pm–midnight
    if ($h < 6  && ($dow === 6 || $dow === 7)) return 20;   // Sat/Sun 00:00–05:59 (= Fri/Sat night)
    return 0;
}


function sff_deposit_aud(int $fare_aud, float $distance_km = 0.0): int {
    // FULL-PAYMENT model (operator 2026-06-24). The metro deposit-to-lock test is
    // REVERTED — partial/deposit payment is removed entirely. Every booking, metro or
    // regional, pays the FULL fixed fare online up front via the Stripe link. This
    // function is the single source of truth used by book.php + agent-book.php: it now
    // always returns the full fare, so balance == 0 and $isDeposit is false everywhere
    // (line items, copy and buttons all fall back to "pay in full"). Keep the signature
    // and the deposit_aud metadata for back-compat — the value simply equals the fare.
    if ($fare_aud <= 0) return 0;
    return $fare_aud;   // full prepayment for all trips (no deposit option)
}


function sff_hills_fare(float $km, int $minutes, string $pickup_at_local = '', string $vehicle_class = 'sedan'): int {
    // HILLS DISTRICT 13cabs-competitive fares — ALL tiers (operator 2026-06-11/14).
    // Hills locals travel to the airport frequently and KNOW the 13cabs fixed fares,
    // so our premium formula (e.g. Kellyville→T2 sedan was $255 vs 13cabs $168) lost
    // every booking. We price to ≈13cabs + a flat $30 margin. Calibrated to 13cabs
    // Kellyville→T2: SEDAN ~$168 day / ~$188 night; MAXI $235 day / $263 night.
    // SEDAN is flat-ish per-km on purpose — all Hills suburbs sit ~33-47 km from the
    // airport AND Niki(matrix-km) vs website(live-km) disagree on distance, so a flat
    // fare keeps both channels consistent + competitive. TUNE vs more 13cabs quotes.
    if ($vehicle_class === 'maxi') {
        $est    = 45.0 + 4.43 * $km;   // 13cabs maxi (Castle Hill 33km $191, Rouse Hill 40km $222 — matrix km)
        $night  = 1.10;
        $MARGIN = 30;
    } else {                           // sedan / suv / wheelchair
        // 13cabs Hills SEDAN — fitted to 4 real quotes (matrix km): North Rocks 27km
        // $134, Baulkham Hills 30km $145, Kellyville 36km $168, The Ponds 42km $186.
        // Line = $41 + $3.44/km, ~$3 max error. DAY fares match 13cabs+$15; SFFT
        // ALWAYS adds a night loading (operator 2026-06-14) even though 13cabs is flat.
        $est    = 41.0 + 3.44 * $km;
        $MARGIN = 10;                  // operator 2026-06-19: 13cabs + $10 (max), flat
    }
    // FLAT — no auto night loading. 13cabs sells these flat, so the auto ×1.10 night
    // pushed us above 13cabs (operator 2026-06-19: stay flat-competitive). A weekend/
    // Sat-night peak tariff will be added back as a SEPARATE, explicit premium once
    // the operator confirms the exact amount (their existing surcharge over-prices).
    $fare = (int) (ceil($est / 5.0) * 5) + $MARGIN;
    if ($vehicle_class === 'suv') $fare += 10;   // modest step up for the bigger car
    return $fare;
}


// ---- JSON response helper ----
function json_response(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}


// ---- Short ref generator (e.g. "Q1A2B3C4") ----
function gen_ref(string $prefix): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // skip 0/O/1/I for legibility
    $out = $prefix;
    for ($i = 0; $i < 7; $i++) {
        $out .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $out;
}


// ---- JSON body parser for POST endpoints ----
function read_json_body(): array {
    $raw = file_get_contents('php://input');
    if ($raw === false || $raw === '') return [];
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}
