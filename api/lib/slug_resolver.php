<?php
/**
 * api/lib/slug_resolver.php — turn whatever Niki heard into a real suburb slug.
 *
 * Two-pass strategy used by api/agent-quote.php (and any other endpoint that
 * takes free-text suburb/place input):
 *
 *   1. EXACT slug match  → instant return.
 *   2. FUZZY match against the known-slug list using PHP's similar_text().
 *      Tolerant of common voice mishears (Brookville → brookvale, Pramada →
 *      parramatta, Bondai → bondi). Returns first slug with ≥75% similarity.
 *   3. GOOGLE GEOCODING fallback (only when the input doesn't fuzzy-match):
 *      sends the raw input + ", Sydney NSW Australia" to Google's Geocoding
 *      API, extracts the locality/suburb from the response, and re-runs the
 *      fuzzy matcher against THAT. Handles addresses ("12 Howlin St"), hotels
 *      ("Crown Sydney"), train stations ("Town Hall"), universities ("UNSW").
 *
 * Public API:
 *   resolve_pickup_slug(string $input, array $known_pickup_slugs): array
 *     Returns ['slug' => string|null, 'method' => 'exact'|'fuzzy'|'geocode'|'unknown',
 *             'matched_from' => string|null,
 *             'suggestions' => string[],
 *             'error' => string|null]
 *
 *   resolve_dropoff_slug(string $input, array $known_dropoff_slugs, array $known_suburb_slugs): array
 *     Drop-offs are usually one of the 4 destinations (airport-t1, etc.) but
 *     can also be a suburb. Tries destinations first, then suburbs, then
 *     geocode → suburb.
 *
 * All Google geocoding calls require GOOGLE_MAPS_API_KEY in .env. Without it
 * the fallback silently returns 'unknown' with helpful suggestions instead.
 */

declare(strict_types=1);

const SLUG_RESOLVER_MIN_SIMILARITY = 75.0;
const SLUG_RESOLVER_SUGGESTION_COUNT = 5;
const SLUG_RESOLVER_GEOCODE_TIMEOUT_S = 6;


function slug_normalise(string $input): string {
    $s = strtolower(trim($input));
    // Drop AU postcodes if appended ("Bondi 2026" → "Bondi")
    $s = preg_replace('/\b\d{4}\b/', '', $s);
    // Drop trailing state names
    $s = preg_replace('/\b(nsw|new south wales|australia|au)\b/', '', $s);
    // Normalise punctuation/spaces to single hyphens
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}


function slug_fuzzy_match(string $input, array $known_slugs): array {
    $needle = slug_normalise($input);
    if ($needle === '') return ['slug' => null, 'score' => 0.0, 'suggestions' => []];

    // Exact-after-normalisation
    if (in_array($needle, $known_slugs, true)) {
        return ['slug' => $needle, 'score' => 100.0, 'suggestions' => []];
    }

    // For street addresses, the suburb sits at the END and is 1–3 words. Try the
    // trailing 1, 2 AND 3 words joined — so "1 Bearing Rd Seven Hills" yields
    // "seven-hills" (a two-word suburb that the last-word-only match missed, which
    // sent Seven Hills→airport to the premium formula), and "12 Howlin St Brookvale"
    // still yields "brookvale".
    $needle_words = array_values(array_filter(preg_split('/[\s\-]+/', $needle)));
    $nw = count($needle_words);
    $cands = [$needle];
    for ($take = 1; $take <= 3 && $take <= $nw; $take++) {
        $cands[] = implode('-', array_slice($needle_words, $nw - $take));
    }
    // If the input is NOT a street address (doesn't start with a number), the suburb
    // is often at the START — "Bondi Beach" → "bondi", "North Sydney" → "north sydney".
    // Try the leading 1–2 words too. (Bugfix 2026-06-19: "Bondi Beach" wasn't matching
    // the 'bondi' slug, so it fell through to the premium formula.)
    if ($nw && !ctype_digit(substr($needle_words[0], 0, 1))) {
        $cands[] = $needle_words[0];
        if ($nw >= 2) $cands[] = $needle_words[0] . '-' . $needle_words[1];
    }
    $needles = array_unique(array_filter($cands, fn($s) => strlen($s) >= 3));

    // Phonetic codes — catches "pramada" sounding like "parramatta"
    $needle_metaphones = array_map('metaphone', $needles);

    $scored = [];
    foreach ($known_slugs as $slug) {
        $slug_word = str_replace('-', ' ', $slug);
        $best_pct = 0.0;
        foreach ($needles as $n) {
            similar_text($n, $slug, $pct);
            if (strpos($slug, $n) !== false || strpos($n, $slug) !== false) {
                $pct = min(100.0, $pct + 10.0);
            }
            // Phonetic match boost
            $slug_metaphone = metaphone($slug_word);
            foreach ($needle_metaphones as $nm) {
                if ($nm !== '' && $nm === $slug_metaphone) {
                    $pct = max($pct, 88.0);  // exact phonetic match -> high confidence
                    break;
                }
                if ($nm !== '' && $slug_metaphone !== '') {
                    similar_text($nm, $slug_metaphone, $mpct);
                    if ($mpct >= 80.0) {
                        $pct = max($pct, $mpct - 5.0);  // close phonetic match
                    }
                }
            }
            $best_pct = max($best_pct, $pct);
        }
        $scored[$slug] = $best_pct;
    }
    arsort($scored);

    $top_slug = array_key_first($scored);
    $top_score = $scored[$top_slug];
    $suggestions = array_slice(array_keys($scored), 0, SLUG_RESOLVER_SUGGESTION_COUNT);

    if ($top_score >= SLUG_RESOLVER_MIN_SIMILARITY) {
        return ['slug' => $top_slug, 'score' => $top_score, 'suggestions' => $suggestions];
    }
    return ['slug' => null, 'score' => $top_score, 'suggestions' => $suggestions];
}


/**
 * Hit Google Geocoding API. Returns the first locality/sublocality result
 * (Sydney suburb name) or null if no usable result. Safe to call when
 * GOOGLE_MAPS_API_KEY is missing — returns null silently.
 */
function slug_geocode_to_suburb(string $input): ?string {
    // Prefer the IP-restricted server key. Fall back to the browser key only
    // if the server key isn't set (which would fail with REQUEST_DENIED but at
    // least the log will show the right diagnosis).
    $key = env('GOOGLE_MAPS_SERVER_KEY') ?: env('GOOGLE_MAPS_API_KEY');
    if (!$key) {
        log_line('slug_resolver: no Google Maps key in .env — geocode fallback unavailable');
        return null;
    }
    $address = trim($input) . ', Sydney NSW, Australia';
    $url = 'https://maps.googleapis.com/maps/api/geocode/json?'
         . http_build_query([
             'address'    => $address,
             'region'     => 'au',
             'components' => 'country:AU|administrative_area:NSW',
             'key'        => $key,
         ]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => SLUG_RESOLVER_GEOCODE_TIMEOUT_S,
        CURLOPT_CONNECTTIMEOUT => 3,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false || $status >= 400) {
        log_line("slug_resolver: geocode http $status for input='{$input}'");
        return null;
    }
    $data = json_decode((string)$body, true);
    if (!is_array($data) || ($data['status'] ?? '') !== 'OK' || empty($data['results'])) {
        log_line("slug_resolver: geocode no-result status=" . ($data['status'] ?? 'unknown') . " for input='{$input}'");
        return null;
    }

    // Look through the first result's address components for a locality/sublocality.
    // Sydney suburbs come back as locality OR sublocality_level_1 depending on the input.
    foreach ($data['results'] as $result) {
        $components = $result['address_components'] ?? [];
        $candidates = [];
        foreach ($components as $c) {
            $types = $c['types'] ?? [];
            if (array_intersect($types, ['locality', 'sublocality', 'sublocality_level_1', 'postal_town'])) {
                $candidates[] = $c['long_name'];
            }
        }
        if ($candidates) {
            // Prefer the most specific (last) suburb-level component
            return end($candidates);
        }
    }
    return null;
}


function resolve_pickup_slug(string $input, array $known_pickup_slugs): array {
    $input = trim($input);
    if ($input === '') {
        return ['slug' => null, 'method' => 'unknown', 'matched_from' => null,
                'suggestions' => [], 'error' => 'input_empty'];
    }
    $normalised = slug_normalise($input);
    // 1. EXACT
    if (in_array($normalised, $known_pickup_slugs, true)) {
        return ['slug' => $normalised, 'method' => 'exact', 'matched_from' => $input,
                'suggestions' => [], 'error' => null];
    }
    // 2. FUZZY
    $fuzzy = slug_fuzzy_match($input, $known_pickup_slugs);
    if ($fuzzy['slug']) {
        log_line("slug_resolver: fuzzy '{$input}' → '{$fuzzy['slug']}' (score={$fuzzy['score']})");
        return ['slug' => $fuzzy['slug'], 'method' => 'fuzzy', 'matched_from' => $input,
                'suggestions' => $fuzzy['suggestions'], 'error' => null];
    }
    // 3. GEOCODE
    $geocoded_suburb = slug_geocode_to_suburb($input);
    if ($geocoded_suburb) {
        $geo_fuzzy = slug_fuzzy_match($geocoded_suburb, $known_pickup_slugs);
        if ($geo_fuzzy['slug']) {
            log_line("slug_resolver: geocode '{$input}' → '{$geocoded_suburb}' → slug '{$geo_fuzzy['slug']}'");
            return ['slug' => $geo_fuzzy['slug'], 'method' => 'geocode',
                    'matched_from' => $geocoded_suburb,
                    'suggestions' => $geo_fuzzy['suggestions'], 'error' => null];
        }
        // Geocoded but suburb isn't in our pricing data
        return ['slug' => null, 'method' => 'unknown', 'matched_from' => $geocoded_suburb,
                'suggestions' => $fuzzy['suggestions'],
                'error' => "geocoded to '{$geocoded_suburb}' but we don't have fare data for that suburb yet"];
    }
    // Nothing matched
    return ['slug' => null, 'method' => 'unknown', 'matched_from' => null,
            'suggestions' => $fuzzy['suggestions'],
            'error' => 'no_match'];
}


function resolve_dropoff_slug(string $input, array $known_dest_slugs, array $known_suburb_slugs): array {
    $input = trim($input);
    if ($input === '') {
        return ['slug' => null, 'method' => 'unknown', 'matched_from' => null,
                'suggestions' => [], 'error' => 'input_empty'];
    }
    $normalised = slug_normalise($input);
    // 1. Exact destination
    if (in_array($normalised, $known_dest_slugs, true)) {
        return ['slug' => $normalised, 'method' => 'exact', 'matched_from' => $input,
                'suggestions' => [], 'error' => null];
    }
    // 1b. Exact suburb
    if (in_array($normalised, $known_suburb_slugs, true)) {
        return ['slug' => $normalised, 'method' => 'exact', 'matched_from' => $input,
                'suggestions' => [], 'error' => null];
    }
    // 2. Fuzzy destination (airport/cruise mishears)
    $fuzzy_dest = slug_fuzzy_match($input, $known_dest_slugs);
    if ($fuzzy_dest['slug']) {
        log_line("slug_resolver: dest fuzzy '{$input}' → '{$fuzzy_dest['slug']}' (score={$fuzzy_dest['score']})");
        return ['slug' => $fuzzy_dest['slug'], 'method' => 'fuzzy', 'matched_from' => $input,
                'suggestions' => $fuzzy_dest['suggestions'], 'error' => null];
    }
    // 3. Fuzzy suburb
    $fuzzy_sub = slug_fuzzy_match($input, $known_suburb_slugs);
    if ($fuzzy_sub['slug']) {
        log_line("slug_resolver: dest-as-suburb fuzzy '{$input}' → '{$fuzzy_sub['slug']}'");
        return ['slug' => $fuzzy_sub['slug'], 'method' => 'fuzzy', 'matched_from' => $input,
                'suggestions' => $fuzzy_sub['suggestions'], 'error' => null];
    }
    // 4. Geocode → suburb
    $geocoded_suburb = slug_geocode_to_suburb($input);
    if ($geocoded_suburb) {
        $geo_fuzzy = slug_fuzzy_match($geocoded_suburb, $known_suburb_slugs);
        if ($geo_fuzzy['slug']) {
            log_line("slug_resolver: dest geocode '{$input}' → '{$geocoded_suburb}' → slug '{$geo_fuzzy['slug']}'");
            return ['slug' => $geo_fuzzy['slug'], 'method' => 'geocode',
                    'matched_from' => $geocoded_suburb,
                    'suggestions' => $geo_fuzzy['suggestions'], 'error' => null];
        }
        return ['slug' => null, 'method' => 'unknown', 'matched_from' => $geocoded_suburb,
                'suggestions' => $fuzzy_sub['suggestions'],
                'error' => "geocoded to '{$geocoded_suburb}' but we don't have fare data for that suburb yet"];
    }
    return ['slug' => null, 'method' => 'unknown', 'matched_from' => null,
            'suggestions' => array_merge($fuzzy_dest['suggestions'], $fuzzy_sub['suggestions']),
            'error' => 'no_match'];
}
