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
 *                string $vehicle_class = 'sedan', bool $late_night = false): int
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
    ");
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
function compute_fare(
    float $km, int $minutes, bool $airport, int $tolls,
    string $vehicle_class = 'sedan', bool $late_night = false,
    int $route_toll = 0,
    bool $meet_greet = false, bool $second_pickup = false
): int {
    $flagfall = 4.20;
    $per_km   = 2.50;
    $per_min  = 0.80;
    $airport_surcharge = 4.50;
    $operator_margin = 0.25;   // lockstep with scripts/generate_routes.py OPERATOR_MARGIN

    $base = $flagfall + ($per_km * $km) + ($per_min * $minutes) + $tolls + ($route_toll * 2);
    if ($airport) $base += $airport_surcharge;
    $base = $base * (1.0 + $operator_margin);

    // Round UP to nearest A$5 (operator absorbs the margin)
    $sedan_fare = (int) (ceil($base / 5.0) * 5);

    $mult = 1.00;
    switch ($vehicle_class) {
        case 'suv':        $mult = 1.15; break;
        case 'maxi':       $mult = 1.50; break;
        case 'wheelchair': $mult = 1.00; break;
        default:           $mult = 1.00; break;
    }
    $fare = (int) (ceil(($sedan_fare * $mult) / 5.0) * 5);

    if ($late_night) {
        $fare = (int) (ceil(($fare * 1.20) / 5.0) * 5);
    }
    // Extras (CLAUDE.md §21): added AFTER the A$5 rounding so the price
    // increment shown to the customer is exact.
    if ($meet_greet)    $fare += 25;
    if ($second_pickup) $fare += 15;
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
