/*!
 * fare-calc.js — Sydney Fixed Fare Taxi · interactive fare calculator widget.
 *
 * MUST stay lockstep with:
 *   scripts/generate_routes.py::compute_fare (Python)
 *   api/config.php::compute_fare           (PHP)
 *
 * Loads /api/locations.json (51 suburbs × 4 destinations + fare matrix),
 * renders a calculator into any `<div data-fare-calc>` placeholder. Optional
 * data-* attributes pre-fill the form:
 *   data-pickup="parramatta"
 *   data-dropoff="sydney-airport-t1"
 *   data-size="full" | "compact"
 */
(function () {
  "use strict";

  // -- Fare formula constants (lockstep) ----------------------------
  const FLAGFALL = 4.20;
  const PER_KM = 2.50;
  const PER_MIN = 0.80;
  const AIRPORT_SURCHARGE = 4.50;
  const OPERATOR_MARGIN = 0.25;
  const AIRPORT_MIN_SEDAN = 45;   // sedan-base floor for airport trips (lockstep with config.php / generate_routes.py)

  // Wheelchair-accessible priced at maxi/People-Mover parity (van-based vehicle,
  // same cost basis) — operator 2026-09-24, mirrors route-fare.php's override.
  const VEHICLE_MULT = { sedan: 1.00, suv: 1.15, maxi: 1.50, wheelchair: 1.50 };

  // -- Vehicle capacity matrix (operator rule, locked 2026-05-19) ---
  // Leather seats are expensive and easily damaged by overloading. The form
  // splits luggage into three counters (large / carry / oversize) and
  // auto-bumps UP if the customer's selected class can't fit the load.
  // Oversize ≥1 (golf clubs, surfboards, boxes) always bumps to people mover.
  // Sedan = LIGHT luggage only (≈1 large + 1 carry): a premium sedan boot won't
  // take 2 large + 2 carry and we won't load bags onto the seats. So 2 large OR
  // 2 carry bumps to SUV (Lexus RX 350 or similar) — which also routes the job
  // to the operator's own 5-seat RX 350. Do NOT "fix" this to fit more in a
  // sedan (operator-confirmed 2026-06-07; see memory vehicle_logic_suv_bias).
  const CAPACITY = {
    sedan: { pax: 2,  large: 2,  carry: 1,  oversize: 0 },
    suv:   { pax: 4,  large: 2,  carry: 2,  oversize: 0 },
    maxi:  { pax: 11, large: 99, carry: 99, oversize: 99 },
  };
  // Order by upgrade cost — lets us decide whether the customer's pick is too small.
  const CLASS_RANK = { sedan: 1, suv: 2, maxi: 3, wheelchair: 1 };

  // Destinations where checked luggage is heavy → maxi kicks in earlier
  // (international airport + both cruise terminals). Operator 2026-05-31:
  // >2 pax OR 3+ large bags on these routes ALWAYS needs a people mover/maxi.
  const STRICT_LUGGAGE_DESTS = new Set([
    "sydney-airport-t1", "white-bay-cruise-terminal", "overseas-passenger-terminal",
  ]);

  // The smallest class that PHYSICALLY fits the load (capacity/safety floor).
  function requiredVehicle(pax, large, carry, oversize, destSlug) {
    pax = Number(pax) || 1;
    large = Number(large) || 0;
    carry = Number(carry) || 0;
    oversize = Number(oversize) || 0;
    // Operator 2026-06-19: tier by PEOPLE + destination, not bag counts.
    //  • 1–2 pax domestic/local → sedan
    //  • 3–4 pax, OR international (T1)/cruise (each pax ≈ 1 large + 1 carry) → SUV
    //  • 5+ pax, or oversize items → People Mover
    // Lockstep with route-fare.php / quote.php / agent-quote.php.
    if (oversize >= 1 || pax >= 5)                        return "maxi";
    if (pax >= 3 || STRICT_LUGGAGE_DESTS.has(destSlug))   return "suv";
    return "sedan";
  }

  // The class we DEFAULT-select / recommend (operator preference, never below
  // the physical requirement): 1 pax → sedan anchor; 2–4 pax → SUV (RX 350)
  // comfort; 5+ → maxi. Strict luggage dests already push required → maxi.
  function recommendedVehicle(pax, large, carry, oversize, destSlug) {
    const req = requiredVehicle(pax, large, carry, oversize, destSlug);
    pax = Number(pax) || 1;
    let pref = "sedan";
    if (pax >= 5) pref = "maxi";
    else if (pax >= 2) pref = "suv";
    return (CLASS_RANK[pref] >= CLASS_RANK[req]) ? pref : req;
  }

  // Per-destination luggage profile (operator rule, locked 2026-05-19).
  // Customers under-declare luggage to avoid the SUV/maxi upcharge, so the
  // form enforces a per-pax MINIMUM that varies by destination:
  //   • International airport (T1) — 1 large + 1 carry per pax (checked bag is universal)
  //   • Domestic airport (T2/T3)   — 0 large + 1 carry per pax (many domestic flyers carry-on only)
  //   • Cruise terminals           — 1 large + 1 carry per pax (cruise passengers always have luggage)
  // The form snaps inputs UP to the floor on `change` events, AND the bump
  // compute uses max(declared, floor) so reducing the visible number doesn't
  // dodge the bump. Customers may freely declare MORE than the floor.
  const LUGGAGE_PROFILE = {
    "sydney-airport-t1":           { largePerPax: 1, carryPerPax: 1 },
    "sydney-airport-t2":           { largePerPax: 0, carryPerPax: 1 },
    "white-bay-cruise-terminal":   { largePerPax: 1, carryPerPax: 1 },
    "overseas-passenger-terminal": { largePerPax: 1, carryPerPax: 1 },
  };

  function luggageFloor(pax, dest) {
    if (!dest) return { large: 0, carry: 0 };
    const profile = LUGGAGE_PROFILE[dest.slug];
    if (!profile) {
      // Fall back to type-based: airport/cruise → 1+1 per pax, otherwise nothing.
      if (dest.type === "airport" || dest.type === "cruise") {
        const n = Math.max(1, Number(pax) || 1);
        return { large: n, carry: n };
      }
      return { large: 0, carry: 0 };
    }
    const n = Math.max(1, Number(pax) || 1);
    return { large: profile.largePerPax * n, carry: profile.carryPerPax * n };
  }

  // -- Extras pricing ----------------------------------------------
  const EXTRAS_PRICE = {
    meet_greet:     25,    // A$25 one-time
    baby_capsule:    0,    // free
    booster_seat:    0,    // free
    second_pickup:  15,    // A$15 detour fee (operator may adjust if >5km extra)
  };

  function ceilToFive(n) { return Math.ceil(n / 5) * 5; }

  // -- Day/time-aware surcharge (lockstep) --------------------------
  // Replaces the old flat late-night ×1.20. Sydney local time:
  //   Mon–Thu, before 22:00 ............................ ×1.00 (base)
  //   Mon–Thu, 22:00–05:59 ............................. ×1.10  (weeknight)
  //   Fri/Sat/Sun OR NSW public holiday, 06:00–21:59 ... ×1.15  (peak day)
  //   Fri/Sat/Sun OR NSW public holiday, 22:00–05:59 ... ×1.25  (peak night)
  // Night REPLACES the daytime rate — the two never stack.
  // NSW public-holiday dates (sourced from the Lux Move GCP fare-data.json
  // publicHolidays list, which is the operator's maintained NSW PH calendar —
  // shared infra, CLAUDE.md §2). Keep this array identical across all three
  // lockstep files (fare-calc.js / generate_routes.py / config.php).
  const NSW_PUBLIC_HOLIDAYS = new Set([
    // 2026
    "2026-01-01", "2026-01-26", "2026-04-03", "2026-04-04", "2026-04-05",
    "2026-04-06", "2026-04-25", "2026-06-08", "2026-08-03", "2026-10-05",
    "2026-12-25", "2026-12-26", "2026-12-28",
    // 2027
    "2027-01-01", "2027-01-26", "2027-03-26", "2027-03-27", "2027-03-28",
    "2027-03-29", "2027-04-25", "2027-06-14", "2027-10-04", "2027-12-25",
    "2027-12-27", "2027-12-28",
  ]);

  // Returns 1.00 | 1.10 | 1.15 | 1.25 for a Sydney-local "YYYY-MM-DDTHH:MM"
  // string. Empty/unparseable input → 1.00 (no surcharge).
  function surchargeMultiplier(isoOrLocal) {
    if (!isoOrLocal) return 1.00;
    const m = isoOrLocal.match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):/);
    if (!m) return 1.00;
    const y = +m[1], mo = +m[2], d = +m[3], hour = +m[4];
    const dateStr = `${m[1]}-${m[2]}-${m[3]}`;
    // Local-date weekday (construct in local time; the values are Sydney-local
    // wall-clock already, so we only need day-of-week, not absolute instant).
    const dow = new Date(y, mo - 1, d).getDay();  // 0=Sun … 6=Sat
    const isNight = (hour >= 22 || hour < 6);
    // "Peak" = Fri(5) / Sat(6) / Sun(0) OR a NSW public holiday.
    const isPeakDay = (dow === 5 || dow === 6 || dow === 0) ||
                      NSW_PUBLIC_HOLIDAYS.has(dateStr);
    if (isPeakDay) return isNight ? 1.25 : 1.15;
    return isNight ? 1.10 : 1.00;  // Mon–Thu
  }

  function computeFare(opts) {
    const km = Number(opts.km) || 0;
    const min = Number(opts.minutes) || 0;
    const accessFee = Number(opts.access_fee) || 0;
    const routeToll = Number(opts.route_toll) || 0;
    const airport = !!opts.airport;
    // Day/time-aware surcharge. Accept either the Sydney-local pickup string
    // (preferred — opts.pickup_at) or, for back-compat, the old boolean
    // opts.late_night (treated as the weeknight ×1.10 floor when true).
    let surcharge = 1.00;
    if (opts.pickup_at) surcharge = surchargeMultiplier(opts.pickup_at);
    else if (opts.late_night) surcharge = 1.10;
    const vClass = opts.vehicle_class || "sedan";
    const mult = VEHICLE_MULT[vClass] || 1.0;
    // Hero-route hand-curated sedan fare (Wave 0 ROUTE_FARE_OVERRIDES via
    // locations.json). When present, this REPLACES the formula-derived sedan
    // base; vehicle multipliers, late-night and extras still apply on top.
    const overrideSedan = Number(opts.fare_override) || 0;
    // Wave 2 explicit per-tier fares — `fare_aud` is a {sedan,suv,maxi} dict
    // emitted into locations.json for routes whose operator-signed-off SUV
    // and maxi prices don't follow the 1.15× / 1.50× multiplier exactly
    // (e.g. Wollongong SUV = $270, not the formulaic $275). When this is
    // present for the picked tier, it wins over both the override+multiplier
    // and the formula. Late-night and extras still apply on top.
    const tierOverride = (opts.fare_aud && Number(opts.fare_aud[vClass])) || 0;

    let fare;
    if (tierOverride > 0) {
      // Operator-signed-off explicit tier price. Use it as-is.
      fare = tierOverride;
    } else {
      // Either Wave-0 override + multiplier, or pure formula.
      let sedanBase;
      if (overrideSedan > 0) {
        sedanBase = overrideSedan;
      } else {
        let base = FLAGFALL + (PER_KM * km) + (PER_MIN * min) + accessFee + (routeToll * 2);  // RETURN toll — charged both ways silently (operator 2026-06-06)
        if (airport) base += AIRPORT_SURCHARGE;
        base = base * (1 + OPERATOR_MARGIN);
        sedanBase = base;
      }
      // Sedan tier IS the sedanBase (override OR formula). The formula path
      // pre-rounds; the override path is already a curated whole number.
      // Re-rounding sedan through ceilToFive silently inflates non-multiple-of-5
      // overrides ($128 → $130). Only round when a non-1.0 multiplier kicks in.
      if (overrideSedan === 0) sedanBase = ceilToFive(sedanBase);
      if (airport && sedanBase < AIRPORT_MIN_SEDAN) sedanBase = AIRPORT_MIN_SEDAN;  // operator 2026-09-27 airport minimum
      fare = (mult === 1.0) ? Math.round(sedanBase) : ceilToFive(sedanBase * mult);
    }
    // Day/time surcharge applied AFTER the vehicle multiplier, re-rounded UP
    // to A$5 (CLAUDE.md §22.2 step 3). ×1.00 is a no-op.
    if (surcharge !== 1.00) fare = ceilToFive(fare * surcharge);

    // Extras
    if (opts.meet_greet)    fare += EXTRAS_PRICE.meet_greet;
    if (opts.second_pickup) fare += EXTRAS_PRICE.second_pickup;
    // baby_capsule + booster_seat are free; no add

    return fare;
  }

  function isLateNightSydney(isoOrLocal) {
    if (!isoOrLocal) return false;
    // datetime-local input: "YYYY-MM-DDTHH:MM" → take hour directly (assumed Sydney local)
    const m = isoOrLocal.match(/T(\d{2}):/);
    if (!m) return false;
    const hour = parseInt(m[1], 10);
    return hour >= 22 || hour < 6;
  }

  function isRegional(km) {
    return km > 80;
  }

  // -- Locations data fetch (cached) --------------------------------
  let _locsPromise = null;
  function loadLocations() {
    if (!_locsPromise) {
      _locsPromise = fetch("/api/locations.json", { cache: "no-cache" })
        .then(r => r.ok ? r.json() : Promise.reject(new Error("locations fetch failed")));
    }
    return _locsPromise;
  }

  // -- Google Places loader (lazy, cached) --------------------------
  // Uses the Maps JS API loader for the **Places API (New)** — operator
  // confirmed (2026-05-19) that the Lux Move GCP project has "Places API
  // (New)" enabled (NOT the legacy Places API). The integration below
  // uses `AutocompleteSuggestion.fetchAutocompleteSuggestions()` + a
  // custom dropdown we render ourselves, so we keep our form styling AND
  // use the operator's enabled API. Customer can pick a suggestion OR
  // ignore the dropdown and type free-text (non-blocking — fare comes
  // from the suburb dropdown, not the address).
  let _mapsPromise = null;
  function loadGoogleMaps(apiKey) {
    if (!apiKey) return Promise.reject(new Error("no maps_api_key"));
    if (_mapsPromise) return _mapsPromise;
    _mapsPromise = new Promise((resolve, reject) => {
      if (window.google && window.google.maps && window.google.maps.importLibrary) {
        resolve(window.google);
        return;
      }
      const cbName = "__sffGmapsInit_" + Date.now();
      window[cbName] = () => { delete window[cbName]; resolve(window.google); };
      const script = document.createElement("script");
      script.async = true;
      script.src = `https://maps.googleapis.com/maps/api/js?key=${encodeURIComponent(apiKey)}&v=weekly&libraries=places&loading=async&callback=${cbName}`;
      script.onerror = () => { delete window[cbName]; _mapsPromise = null; reject(new Error("maps script failed")); };
      document.head.appendChild(script);
    });
    return _mapsPromise;
  }

  // Resolve the Places (New) library object. Critical: under loading=async the
  // legacy `libraries=places` param does NOT reliably expose the new classes
  // (AutocompleteSuggestion) on google.maps.places — they must be materialised
  // via importLibrary("places"). This was why the dropdown never appeared.
  let _placesPromise = null;
  function loadPlacesLib(apiKey) {
    if (_placesPromise) return _placesPromise;
    _placesPromise = loadGoogleMaps(apiKey).then(g => {
      if (g && g.maps && typeof g.maps.importLibrary === "function") {
        return g.maps.importLibrary("places");
      }
      return (g && g.maps && g.maps.places) || null;
    }).catch(err => { _placesPromise = null; throw err; });
    return _placesPromise;
  }

  // Tiny debounce — we only fire a Places request after the user pauses typing.
  function debounce(fn, wait) {
    let t = null;
    return function (...args) {
      clearTimeout(t);
      t = setTimeout(() => fn.apply(this, args), wait);
    };
  }

  // Attach Google Places suggestions to a text input. NON-BLOCKING:
  //   • Customer can pick a suggestion → formatted address written to input
  //   • Customer can ignore the dropdown and submit their typed text as-is
  //   • Fare is computed from the SUBURB DROPDOWN, not the address
  // Uses the new Places API (AutocompleteSuggestion) so it works on projects
  // that have only "Places API (New)" enabled (not the legacy Places API).
  function attachPlacesAutocomplete(inputEl, mapsKey, opts) {
    if (!inputEl || !mapsKey) return;
    if (inputEl.dataset.placesAttached === "1") return;
    inputEl.dataset.placesAttached = "1";

    // Build the dropdown container once. Positioned absolutely beneath the
    // input by CSS (.ffc-places-dropdown). Hidden until we have suggestions.
    const dropdown = document.createElement("div");
    dropdown.className = "ffc-places-dropdown";
    dropdown.setAttribute("role", "listbox");
    dropdown.hidden = true;
    // Clean OVERLAY anchored to the form card (operator 2026-09-23: dropdown was
    // either "covering the form" or making it "wobbly"). Appending to the form
    // card (a positioned, isolated ancestor) and positioning ABSOLUTELY means:
    //  • it never pushes the form around → no wobble (not in document flow), and
    //  • it's a direct card child at z-index:60 → it floats cleanly ON TOP of the
    //    bags/vehicle rows instead of being trapped behind them.
    // Positioned directly under the field; the field is scrolled toward the top
    // so the list shows above the on-screen keyboard.
    const formCard = inputEl.closest(".form-card") || inputEl.closest("form") || document.body;
    formCard.appendChild(dropdown);
    function positionDropdown() {
      // Position the overlay only — NO page scrolling. (Auto-scrolling on every
      // keystroke was making the mobile form jump "all over the place".)
      try {
        const host = inputEl.closest(".addr-input") || inputEl;
        const hr = host.getBoundingClientRect();
        const cr = formCard.getBoundingClientRect();
        dropdown.style.top   = Math.round(hr.bottom - cr.top + 6) + "px";
        dropdown.style.left  = Math.round(hr.left - cr.left) + "px";
        dropdown.style.width = Math.round(hr.width) + "px";
      } catch (e) {}
    }
    // Tap anywhere outside the field or the list closes the suggestions.
    document.addEventListener("pointerdown", (e) => {
      if (dropdown.hidden) return;
      if (e.target === inputEl || dropdown.contains(e.target)) return;
      clearDropdown();
    });

    // Session token reduces billing — one token spans a typing-then-pick session.
    let sessionToken = null;
    let activeIndex = -1;
    let currentSuggestions = [];

    function clearDropdown() {
      dropdown.innerHTML = "";
      dropdown.hidden = true;
      activeIndex = -1;
      currentSuggestions = [];
    }
    function renderDropdown(items) {
      currentSuggestions = items;
      dropdown.innerHTML = items.map((it, i) => {
        const main = (it.placePrediction.mainText && it.placePrediction.mainText.text) || "";
        const sec  = (it.placePrediction.secondaryText && it.placePrediction.secondaryText.text) || "";
        return `<button type="button" class="ffc-places-item" role="option" data-idx="${i}">
                  <span class="ffc-places-main">${main.replace(/</g, "&lt;")}</span>
                  <span class="ffc-places-sec">${sec.replace(/</g, "&lt;")}</span>
                </button>`;
      }).join("");
      dropdown.hidden = items.length === 0;
      if (items.length) { positionDropdown(); setTimeout(positionDropdown, 220); }
    }

    async function fetchSuggestions(query) {
      if (!query || query.trim().length < 2) { clearDropdown(); return; }
      let places;
      try { places = await loadPlacesLib(mapsKey); }
      catch (e) { clearDropdown(); return; }
      if (!places || !places.AutocompleteSuggestion) { clearDropdown(); return; }
      if (!sessionToken && places.AutocompleteSessionToken) {
        sessionToken = new places.AutocompleteSessionToken();
      }
      const center = { lat: opts.center_lat || -33.8688, lng: opts.center_lng || 151.2093 };
      // Places (New) caps the locationBias circle at 50,000 m. 100 km errored
      // ("Invalid circle.radius") and silently killed EVERY suggestion. It's a
      // bias (not a restriction), so a 50 km Sydney-centred circle still surfaces
      // regional addresses — just ranked lower.
      const radius_m = Math.min(50000, (opts.radius_km || 50) * 1000);
      try {
        const { suggestions } = await places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
          input: query,
          sessionToken: sessionToken,
          // No includedPrimaryTypes filter — taxi customers enter hotels,
          // landmarks and businesses (e.g. "Shangri-La Hotel"), not just street
          // addresses. The old street_address/premise/route filter hid all of
          // those. Sydney bias + AU region keep results relevant.
          includedRegionCodes: [opts.country || "au"],
          locationBias: { center, radius: radius_m },
          language: "en-AU",
          region: "au",
        });
        // A late response for a field the customer has already left (or typed past) must not
        // re-open the list — it was popping up over the pax stepper and swallowing the tap.
        if (document.activeElement !== inputEl || inputEl.value !== query) { clearDropdown(); return; }
        // Keep only predictions (place predictions only, no queries).
        const predictions = (suggestions || []).filter(s => s.placePrediction).slice(0, 6);
        renderDropdown(predictions);
      } catch (err) {
        console.warn("[fare-calc] Places suggestion fetch failed:", err && err.message);
        clearDropdown();
      }
    }

    async function pickSuggestion(idx) {
      const item = currentSuggestions[idx];
      if (!item || !item.placePrediction) { clearDropdown(); return; }
      // Pickup's list overlays the drop-off field, so without this the cursor stayed in
      // pickup and the customer's next typing never reached "Where to?" (2026-09-27).
      // Synchronous, inside the tap/Enter gesture, so the phone keyboard stays up.
      if (opts.nextInput) { clearDropdown(); opts.nextInput.focus(); }
      try {
        const place = item.placePrediction.toPlace();
        await place.fetchFields({ fields: ["formattedAddress", "displayName", "location", "id"] });
        inputEl.value = place.formattedAddress || place.displayName || inputEl.value;
        // Stash the resolved place identity on the input so callers (the live
        // point-to-point endpoint) can send an exact place_id / lat-lng instead
        // of relying on the typed text. NON-BLOCKING: free-text still works.
        inputEl.dataset.placeId = place.id || "";
        const loc = place.location;
        if (loc && typeof loc.lat === "function") {
          inputEl.dataset.lat = String(loc.lat());
          inputEl.dataset.lng = String(loc.lng());
        } else if (loc && loc.lat != null) {
          inputEl.dataset.lat = String(loc.lat);
          inputEl.dataset.lng = String(loc.lng);
        }
        if (typeof opts.onPick === "function") opts.onPick(inputEl);
        inputEl.dispatchEvent(new Event("change", { bubbles: true }));
      } catch (err) {
        // Fallback: at least take the prediction text.
        const txt = (item.placePrediction.text && item.placePrediction.text.text) ||
                    (item.placePrediction.mainText && item.placePrediction.mainText.text) || "";
        if (txt) {
          inputEl.value = txt;
          inputEl.dispatchEvent(new Event("change", { bubbles: true }));
        }
        console.warn("[fare-calc] Place details fetch failed:", err && err.message);
      } finally {
        clearDropdown();
        sessionToken = null;  // close the billing session after a pick
      }
    }

    const debouncedFetch = debounce(fetchSuggestions, 160);

    function onFocusOnce() {
      inputEl.removeEventListener("focus", onFocusOnce);
      loadPlacesLib(mapsKey)
        .then(places => {
          if (!places || !places.AutocompleteSuggestion) {
            console.warn("[fare-calc] AutocompleteSuggestion unavailable — falling back to native autocomplete only");
            return;
          }
          // Wire input events. Typing after a pick invalidates the stored
          // place identity (the text no longer matches) — clear it so we fall
          // back to address-string routing rather than a stale place_id.
          inputEl.addEventListener("input", () => {
            delete inputEl.dataset.placeId;
            delete inputEl.dataset.lat;
            delete inputEl.dataset.lng;
            debouncedFetch(inputEl.value);
          });
          inputEl.addEventListener("blur", () => setTimeout(clearDropdown, 150));
          inputEl.addEventListener("keydown", (e) => {
            if (dropdown.hidden || !currentSuggestions.length) return;
            if (e.key === "ArrowDown") {
              e.preventDefault();
              activeIndex = (activeIndex + 1) % currentSuggestions.length;
            } else if (e.key === "ArrowUp") {
              e.preventDefault();
              activeIndex = (activeIndex - 1 + currentSuggestions.length) % currentSuggestions.length;
            } else if (e.key === "Enter" && activeIndex >= 0) {
              e.preventDefault();
              pickSuggestion(activeIndex);
              return;
            } else if (e.key === "Escape") {
              clearDropdown();
              return;
            } else {
              return;
            }
            dropdown.querySelectorAll(".ffc-places-item").forEach((el, i) => {
              el.classList.toggle("is-active", i === activeIndex);
            });
          });
          dropdown.addEventListener("mousedown", (e) => {
            // mousedown (not click) so it fires before the input's blur
            const btn = e.target.closest(".ffc-places-item");
            if (btn) {
              e.preventDefault();
              const idx = parseInt(btn.dataset.idx, 10);
              pickSuggestion(idx);
            }
          });
          // If the input already has text when first focused, fire a search.
          if (inputEl.value && inputEl.value.length >= 2) debouncedFetch(inputEl.value);
        })
        .catch(err => console.warn("[fare-calc] Places autocomplete unavailable:", err && err.message));
    }
    inputEl.addEventListener("focus", onFocusOnce);
  }

  // -- Slug → human display text (for pre-filling address inputs) ----
  // Route / Wave pages embed the widget with data-pickup / data-dropoff
  // SLUGS. The point-to-point form takes free-text addresses, so we resolve
  // each slug to a sensible display string the customer can keep or edit.
  // Terminals/airports have fixed labels; suburbs resolve via locations.json.
  const TERMINAL_LABELS = {
    "sydney-airport-t1":           "Sydney Airport T1 (International)",
    "sydney-airport-t2":           "Sydney Airport T2/T3 (Domestic)",
    "sydney-airport-t3":           "Sydney Airport T2/T3 (Domestic)",
    "sydney-airport":              "Sydney Airport",
    "white-bay-cruise-terminal":   "White Bay Cruise Terminal",
    "overseas-passenger-terminal": "Overseas Passenger Terminal, Circular Quay",
  };

  function slugToDisplay(slug, locations) {
    if (!slug) return "";
    if (TERMINAL_LABELS[slug]) return TERMINAL_LABELS[slug];
    // Destination match (covers any non-suburb dropoff we didn't hardcode).
    const dest = (locations.destinations || []).find(d => d.slug === slug);
    if (dest) return dest.name || dest.short || dest.slug;
    // Suburb match → "Name, NSW <postcode>" so it geocodes well server-side.
    const sub = (locations.suburbs || []).find(s => s.slug === slug);
    if (sub) return sub.postcode ? `${sub.name}, NSW ${sub.postcode}` : `${sub.name}, NSW`;
    // Last resort: de-slug.
    return slug.replace(/-/g, " ").replace(/\b\w/g, c => c.toUpperCase());
  }

  // -- Widget markup (point-to-point, mirrors the homepage booking form) ----
  // The widget renders the SAME field set + class names as the homepage
  // <form data-booking-form>, so it can be driven by the SAME initBookingForm()
  // code path (CLAUDE.md §22.1 — one fare flow, no divergence). The only
  // difference is the widget pre-fills pickup_q / dropoff_q from the page's
  // data-pickup / data-dropoff slugs (kept fully editable).
  function bookingFormMarkup() {
    const veh = [
      ["sedan", "Premium Sedan", "1–2 pax · 2 bags"],
      ["suv", "Premium SUV", "3–4 pax · 4 bags"],
      ["maxi", "People Mover", "5+ pax · 7+ bags"],
      ["wheelchair", "Wheelchair Accessible", "1 chair + 3 pax"],
    ].map(([slug, label, cap]) =>
      `<button type="button" class="vehicle-option" data-veh="${slug}">
         <span>${label}</span>
         <span class="pax-cap">${cap}</span>
         <span class="price" data-veh-price>—</span>
       </button>`).join("\n");

    const stepper = (field, label, start) =>
      `<div class="stepper" data-field="${field}">
         <span class="stepper-label">${label}</span>
         <div class="stepper-ctrls">
           <button type="button" data-step="dec" aria-label="decrease ${label}">−</button>
           <span class="stepper-val">${start}</span>
           <button type="button" data-step="inc" aria-label="increase ${label}">+</button>
         </div>
       </div>`;

    return `
<form class="form-card" data-booking-form autocomplete="off" novalidate>
  <div class="form-step-label">Your trip</div>

  <input type="text" name="company" tabindex="-1" autocomplete="off" aria-hidden="true"
         style="position:absolute;left:-9999px;opacity:0;height:0;width:0;">
  <input type="hidden" name="when_mode" value="now">
  <input type="hidden" name="vehicle_class" value="sedan">
  <input type="hidden" name="vehicle_override" value="false">
  <input type="hidden" name="pax" value="0">
  <input type="hidden" name="large_bags" value="0">
  <input type="hidden" name="carry_bags" value="0">
  <input type="hidden" name="is_parcel_delivery" value="false">

  <div class="addrs">
    <label class="addr-input is-pickup">
      <span class="dot" aria-hidden="true"></span>
      <input type="text" name="pickup_q" placeholder="Pickup address"
             aria-label="Pickup address" autocomplete="off" autocapitalize="words"
             spellcheck="false" enterkeyhint="next">
    </label>
    <label class="addr-input is-dropoff">
      <span class="dot" aria-hidden="true"></span>
      <input type="text" name="dropoff_q" placeholder="Where to?"
             aria-label="Drop-off address" autocomplete="off" autocapitalize="words"
             spellcheck="false" enterkeyhint="next">
    </label>
  </div>

  <div class="dt-toggle">
    <button type="button" data-when="now" class="is-active">ASAP</button>
    <button type="button" data-when="later">Schedule</button>
  </div>
  <div class="dt-when" hidden>
    <input type="datetime-local" name="pickup_at" aria-label="Pickup date and time">
  </div>

  <div class="stepper-row">
    ${stepper("pax", "pax", 0)}
    ${stepper("large_bags", "large bag", 0)}
    ${stepper("carry_bags", "carry-on", 0)}
  </div>

  <div class="parcel-check" data-luggage-check hidden>
    <p class="parcel-check-text">No luggage declared — is that right, no bags at all (not even a carry-on)?</p>
    <div class="parcel-check-btns">
      <button type="button" class="btn-ghost-sm" data-luggage="no">No, let me add bags</button>
      <button type="button" class="btn-gold-sm" data-luggage="yes">Yes, no luggage</button>
    </div>
  </div>

  <input type="hidden" name="oversize_items" value="0">
  <button type="button" class="ffc-oversize-toggle" data-oversize-toggle>
    <span class="ffc-wheel-icon" aria-hidden="true">🏄</span>
    <span class="ffc-wheel-text">Bulky item — surfboard, golf clubs, pram or boxes?</span>
    <span class="ffc-wheel-action" data-oversize-action>+ Add</span>
  </button>

  <div class="parcel-check" data-parcel-check hidden>
    <p class="parcel-check-text">No passengers selected — is this a parcel or package delivery?</p>
    <div class="parcel-check-btns">
      <button type="button" class="btn-ghost-sm" data-parcel="no">No, add passengers</button>
      <button type="button" class="btn-gold-sm" data-parcel="yes">Yes, parcel delivery</button>
    </div>
  </div>

  <div class="vehicle-row">
    <span data-veh-label>Premium Sedan</span>
    <span class="small-text" data-veh-why style="color:var(--ink-3); font-size:11.5px;"></span>
    <button type="button" class="why" data-why>Why?</button>
  </div>
  <details class="vehicle-expander">
    <summary>More vehicle options</summary>
    <div class="vehicle-options">
      ${veh}
    </div>
  </details>

  <p class="parcel-check-text" data-wheelchair-note hidden style="margin:8px 2px 0;">
    Wheelchair accessible, Cabcharge or Taxi Transport Subsidy Scheme booking?
    Call us on <a href="tel:+61253010062">02 5301 0062</a> — we'll arrange your
    vehicle and payment directly.
  </p>

  <div class="bf-phone-early">
    <label class="addr-input">
      <span class="dot" aria-hidden="true" style="background:var(--ink-3);"></span>
      <input type="tel" name="phone" placeholder="Mobile number — we'll text your fixed fare" aria-label="Mobile number" autocomplete="tel" inputmode="tel">
    </label>
  </div>

  <p class="bf-contact-head" data-contact-heading hidden>Where do we send your fixed fare?</p>
  <div class="bf-contact" hidden>
    <label class="addr-input bf-contact-full">
      <span class="dot" aria-hidden="true" style="background:var(--ink-3);"></span>
      <input type="text" name="name" placeholder="Your name" aria-label="Your name" autocomplete="name" autocapitalize="words">
    </label>
    <label class="addr-input">
      <span class="dot" aria-hidden="true" style="background:var(--ink-3);"></span>
      <input type="email" name="email" placeholder="Email" aria-label="Email" autocomplete="email" inputmode="email">
    </label>
  </div>

  <button type="submit" class="cta--gold">Book now &rarr;</button>
  <p class="cta-microcopy">No meter, no surge · free cancellation 60+ min before pickup</p>

  <div class="bf-result" hidden>
    <div class="bf-fare">—</div>
    <div class="bf-detail"></div>
  </div>
</form>
`;
  }

  function buildWidget(host, locations) {
    const size = host.dataset.size === "compact" ? "compact" : "full";
    host.classList.add("ffc-pt", "ffc-pt--" + size);
    host.innerHTML = bookingFormMarkup();

    const form = host.querySelector("[data-booking-form]");
    if (!form) return host;

    // On /quote.html the widget is the transactional step: pre-fill from the
    // handoff query params and skip straight to /book.html after pricing.
    if (host.hasAttribute("data-quote-page")) {
      form.setAttribute("data-prefill-from-url", "");
      form.setAttribute("data-next", "book");
    }

    // Route / Wave pages: pre-fill pickup / drop-off from the embedded slugs
    // (kept fully editable). Skipped on /quote.html where the URL params win.
    const presetPickup = host.dataset.pickup || "";
    const presetDropoff = host.dataset.dropoff || "";
    if (!host.hasAttribute("data-quote-page")) {
      if (presetPickup && form.elements.pickup_q)
        form.elements.pickup_q.value = slugToDisplay(presetPickup, locations);
      if (presetDropoff && form.elements.dropoff_q)
        form.elements.dropoff_q.value = slugToDisplay(presetDropoff, locations);
    }
    return host;
  }

  // Legacy suburb-select activate() — RETIRED 2026-06-01. The widget now uses
  // the point-to-point booking form (initBookingForm), same as the homepage.
  // Kept as a thin shim so any stale callers don't throw.
  function activate(host, locations) {
    const form = host.querySelector("[data-booking-form]");
    if (form) initBookingForm(form, locations);
  }

  // =================================================================
  // BOOKING-FIRST HOMEPAGE FORM (added 2026-05-31)
  // A bespoke form (<form data-booking-form>) that REUSES the functions
  // above — computeFare(), requiredVehicle(), luggageFloor(),
  // attachPlacesAutocomplete() — so there's no second fare implementation
  // (CLAUDE.md §22.1 lockstep) and no new Google API wiring (the same
  // locations.maps_api_key powers Places here). Fare is still derived from
  // the SUBURB FARE ZONE: the free-text inputs resolve to a known suburb /
  // destination slug; resolvable → live fixed fare; free text → handed off
  // to /quote.html where the zone can be picked.
  // =================================================================
  const VEH_META = {
    sedan:      { label: "Premium Sedan",        cap: "1–2 pax · 2 large + 1 small" },
    suv:        { label: "Premium SUV · RX 350", cap: "2–4 pax · 2 large + 2 small" },
    maxi:       { label: "People Mover",         cap: "5+ pax · extra luggage" },
    wheelchair: { label: "Wheelchair Accessible", cap: "1 chair + 3 pax" },
  };

  // Map free text → a known destination slug (airport / cruise) by keyword.
  function resolveDropoffSlug(text, locations) {
    const t = (text || "").toLowerCase();
    if (!t) return "";
    // Exact destination name/short match first.
    for (const d of locations.destinations) {
      if (t.includes(d.short.toLowerCase()) || t.includes(d.name.toLowerCase())) return d.slug;
    }
    if (/t2|t3|domestic/.test(t)) return "sydney-airport-t2";
    if (/t1|international/.test(t)) return "sydney-airport-t1";
    if (/airport|kingsford|mascot/.test(t)) return "sydney-airport-t1";
    if (/white\s*bay/.test(t)) return "white-bay-cruise-terminal";
    if (/overseas|opt|circular\s*quay/.test(t)) return "overseas-passenger-terminal";
    return "";
  }

  // Map free text → a known suburb slug (the fare zone) by name containment.
  function resolveSuburbSlug(text, locations) {
    const t = (text || "").toLowerCase();
    if (!t) return "";
    let bestSlug = "", bestLen = 0;
    for (const s of locations.suburbs) {
      const n = s.name.toLowerCase();
      if (t.includes(n) && n.length > bestLen) { bestSlug = s.slug; bestLen = n.length; }
    }
    return bestSlug;
  }

  function pure_validateBookingForm(state) {
    // Pure: takes a plain state object, returns {valid, errors:[{field,message}]}.
    const errors = [];
    if (!state.pickup_q || state.pickup_q.trim().length < 4)
      errors.push({ field: "pickup_q", message: "Pickup address required" });
    if (!state.dropoff_q || state.dropoff_q.trim().length < 3)
      errors.push({ field: "dropoff_q", message: "Where are you going?" });
    if (!(state.pax >= 1))
      errors.push({ field: "pax", message: "At least one passenger" });
    const phoneDigits = (state.phone || "").replace(/[^\d]/g, "");
    if (phoneDigits.length < 8)
      errors.push({ field: "phone", message: "Mobile number required" });
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test((state.email || "").trim()))
      errors.push({ field: "email", message: "Valid email required" });
    if (state.when_mode === "later") {
      const ts = state.pickup_at ? new Date(state.pickup_at).getTime() : NaN;
      if (!state.pickup_at || isNaN(ts))
        errors.push({ field: "pickup_at", message: "Pickup time required" });
      else if (ts < Date.now() + 3600 * 1000)
        errors.push({ field: "pickup_at", message: "Pickup time must be at least 1 hour from now" });
    }
    return { valid: errors.length === 0, errors };
  }

  // 13cabs-style two-phase gate (operator 2026-09-22): PHASE 1 validates the
  // TRIP only (pickup + drop-off + pax + time) so we can price it and SHOW the
  // fixed fare before asking who they are. PHASE 2 validates CONTACT (mobile +
  // email) at the confirm step. Splits the old all-at-once validator.
  function pure_validateTrip(state) {
    const errors = [];
    if (!state.pickup_q || state.pickup_q.trim().length < 4)
      errors.push({ field: "pickup_q", message: "Pickup address required" });
    if (!state.dropoff_q || state.dropoff_q.trim().length < 3)
      errors.push({ field: "dropoff_q", message: "Where are you going?" });
    // No hard pax>=1 floor: 0 pax is valid (parcel/package delivery). The
    // "must consciously set pax" + parcel-delivery confirmation are enforced
    // at submit time in the form handler, same pattern as bagsTouched.
    if (state.when_mode === "later") {
      const ts = state.pickup_at ? new Date(state.pickup_at).getTime() : NaN;
      if (!state.pickup_at || isNaN(ts))
        errors.push({ field: "pickup_at", message: "Pickup time required" });
      else if (ts < Date.now() + 3600 * 1000)
        errors.push({ field: "pickup_at", message: "Pickup time must be at least 1 hour from now" });
    }
    return { valid: errors.length === 0, errors };
  }
  // Loose client-side mirror of config.php::is_obviously_fake_au_phone() — just
  // enough to catch an unusable number BEFORE we round-trip to sms-verify.php,
  // so the customer gets the international-format guidance immediately instead
  // of after a failed OTP send. The server still does the strict/authoritative
  // check; this is a fast, friendlier first pass.
  function isPlausiblePhoneFormat(raw) {
    const p = (raw || "").replace(/[^\d+]/g, "");
    if (/^0\d{9}$/.test(p)) return true;        // AU national format: 0XXXXXXXXX
    if (/^\+61\d{9}$/.test(p)) return true;      // AU E.164: +61XXXXXXXXX
    if (/^\+[1-9]\d{7,14}$/.test(p)) return true; // international E.164 with country code
    return false;
  }
  function pure_validateContact(state) {
    const errors = [];
    const phoneRaw = state.phone || "";
    const phoneDigits = phoneRaw.replace(/[^\d]/g, "");
    if (phoneDigits.length < 8) {
      errors.push({ field: "phone", message: "Mobile number required" });
    } else if (!isPlausiblePhoneFormat(phoneRaw)) {
      errors.push({
        field: "phone",
        callout: true,
        html: "That mobile number doesn't look right yet.<br>" +
          "<strong>Australian mobiles:</strong> 04XX XXX XXX.<br>" +
          "<strong>Booking from overseas?</strong> Include your country code with a "
          + "&ldquo;+&rdquo; &mdash; e.g. +1 415 555 0100 (US), +44 7911 123456 (UK), +64 21 123 4567 (NZ).<br>"
          + "Can't get it working? Call <a href=\"tel:+61253010062\">+61 2 5301 0062</a> and we'll book it for you.",
      });
    }
    if (!/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test((state.email || "").trim()))
      errors.push({ field: "email", message: "Valid email required" });
    return { valid: errors.length === 0, errors };
  }

  // Native Google Places autocomplete (PlaceAutocompleteElement) — Google's OWN
  // widget: it handles positioning, keyboard, debounce and the smooth dropdown
  // itself (no custom overlay jank). The original <input> becomes a hidden value
  // holder the rest of the form still reads; a selection writes address +
  // place_id + lat/lng back into it and fires 'change' (same contract as the
  // custom picker). Returns true if it mounted; false → caller falls back to the
  // custom attachPlacesAutocomplete() so the form NEVER ends up with no autocomplete.
  async function attachNativePlacesAutocomplete(inputEl, mapsKey, opts) {
    if (!inputEl || !mapsKey) return false;
    if (inputEl.dataset.placesAttached === "1") return true;
    let places;
    try { places = await loadPlacesLib(mapsKey); } catch (e) { return false; }
    const PAE = places && places.PlaceAutocompleteElement;
    if (typeof PAE !== "function") return false;   // browser/API lacks it → fall back
    let pac;
    try { pac = new PAE({ includedRegionCodes: [opts.country || "au"] }); }
    catch (e) { try { pac = new PAE(); } catch (e2) { return false; } }
    try {
      pac.className = "ffc-native-pac";
      if (inputEl.placeholder) { try { pac.setAttribute("placeholder", inputEl.placeholder); } catch (e) {} }
      inputEl.type = "hidden";                       // becomes the value holder
      inputEl.parentNode.insertBefore(pac, inputEl);
      inputEl.dataset.placesAttached = "1";
    } catch (e) { inputEl.type = "text"; return false; }

    const onSelect = (ev) => {
      const pred   = ev.placePrediction || (ev.detail && ev.detail.placePrediction);
      const direct = ev.place || (ev.detail && ev.detail.place);
      (async () => {
        try {
          const place = direct || (pred && pred.toPlace && pred.toPlace());
          if (!place) return;
          if (place.fetchFields) {
            await place.fetchFields({ fields: ["formattedAddress", "location", "id", "displayName"] });
          }
          inputEl.value = place.formattedAddress || place.displayName || inputEl.value || "";
          inputEl.dataset.placeId = place.id || "";
          const loc = place.location;
          if (loc) {
            const lat = typeof loc.lat === "function" ? loc.lat() : loc.lat;
            const lng = typeof loc.lng === "function" ? loc.lng() : loc.lng;
            if (lat != null) inputEl.dataset.lat = String(lat);
            if (lng != null) inputEl.dataset.lng = String(lng);
          }
          if (typeof opts.onPick === "function") opts.onPick(inputEl);
          inputEl.dispatchEvent(new Event("change", { bubbles: true }));
        } catch (e) { /* keep whatever's there */ }
      })();
    };
    pac.addEventListener("gmp-select", onSelect);
    pac.addEventListener("gmp-placeselect", onSelect);  // older event name; harmless if unused
    return true;
  }

  function initBookingForm(form, locations) {
    const $ = sel => form.querySelector(sel);
    const el = name => form.elements[name];
    const pickupQ  = el("pickup_q");   // pickup address (live point-to-point)
    const dropoffQ = el("dropoff_q");  // drop-off "Other" address (free-text)
    // Enter on pickup = "next field", never an early submit (dropdown pick still wins:
    // the Places handler preventDefaults first when a suggestion is highlighted).
    if (pickupQ && dropoffQ) pickupQ.addEventListener("keydown", (e) => {
      if (e.key === "Enter" && !e.defaultPrevented) { e.preventDefault(); dropoffQ.focus(); }
    });

    // Declutter (operator 2026-09-27): once a real fare is on screen the long hero
    // copy (eyebrow/H1/lede/trust-row) above the form is pure clutter for someone
    // trying to book/pay — hide it. Only present on the homepage-style form
    // (data-booking-form); a no-op everywhere else, including route-page widgets.
    let heroHidden = false;
    function hideHeroCopyOnceFareShown() {
      if (heroHidden) return;
      const hero = document.querySelector(".hero-brand");
      if (hero) { hero.style.display = "none"; heroHidden = true; }
    }
    const dropoffSel = el("dropoff_select"); // homepage destination dropdown (null on route widgets)

    // Google Places autocomplete on BOTH address inputs (operator directive
    // 2026-06-01: live point-to-point pricing — pickup AND drop-off are any
    // Sydney address). Non-blocking: the customer can pick a suggestion (we
    // stash its place_id + lat/lng for an exact Routes call) OR ignore the
    // dropdown and submit free text (the backend geocodes the string instead).
    const mapsKey = locations.maps_api_key || "";
    if (mapsKey) {
      const popts = locations.places_autocomplete || {};
      // Custom inline picker EVERYWHERE (operator directive 2026-09-22). Google's
      // native PlaceAutocompleteElement was trialled on the homepage but rejected:
      // on mobile it takes over the whole screen ("takes me to a different page")
      // and renders its own un-stylable black border. Our inline dropdown gives the
      // SAME Google suggestions under the field, no full-screen, and matches the
      // form's styling. attachNativePlacesAutocomplete() is kept for reference only.
      const useNative = false;
      const wire = (input, extra) => {
        const o = Object.assign({}, popts, extra || {});
        if (useNative) {
          attachNativePlacesAutocomplete(input, mapsKey, o)
            .then(ok => { if (!ok) attachPlacesAutocomplete(input, mapsKey, o); })
            .catch(() => attachPlacesAutocomplete(input, mapsKey, o));
        } else {
          attachPlacesAutocomplete(input, mapsKey, o);
        }
      };
      wire(pickupQ, { nextInput: dropoffQ });
      wire(dropoffQ);
    }

    // Default pickup_at = 2h ahead (used when "Book for later").
    const dt = new Date(Date.now() + 2 * 3600 * 1000);
    dt.setMinutes(Math.ceil(dt.getMinutes() / 15) * 15, 0, 0);
    const pad = n => String(n).padStart(2, "0");
    el("pickup_at").value =
      `${dt.getFullYear()}-${pad(dt.getMonth()+1)}-${pad(dt.getDate())}T${pad(dt.getHours())}:${pad(dt.getMinutes())}`;

    // Optional: seed the form from ?query params (used by /quote.html, which
    // the homepage form + route widgets hand off to). Pre-fills the two
    // address inputs, pax/luggage, contact, time — all stay editable. Pricing
    // is NOT trusted from the URL; the customer re-submits to re-price live.
    if (form.hasAttribute("data-prefill-from-url")) {
      const qp = new URLSearchParams(location.search);
      const setVal = (name, v) => { const node = el(name); if (node && v != null && v !== "") node.value = v; };
      setVal("pickup_q",  qp.get("pickup_address") || qp.get("pickup_q"));
      setVal("dropoff_q", qp.get("dropoff_address") || qp.get("dropoff_q"));
      // Legacy slug params (from older route-page CTAs) → display text.
      if (!el("pickup_q").value && qp.get("pickup"))
        el("pickup_q").value = slugToDisplay(qp.get("pickup"), locations);
      if (!el("pickup_q").value && qp.get("from"))
        el("pickup_q").value = slugToDisplay(qp.get("from"), locations);
      if (!el("dropoff_q").value && qp.get("dropoff"))
        el("dropoff_q").value = slugToDisplay(qp.get("dropoff"), locations);
      if (!el("dropoff_q").value && qp.get("to"))
        el("dropoff_q").value = slugToDisplay(qp.get("to"), locations);
      setVal("pax", qp.get("pax"));
      setVal("large_bags", qp.get("large_bags"));
      setVal("carry_bags", qp.get("carry_bags"));
      // Handoff already carried a declared luggage count → don't re-gate.
      if (qp.get("large_bags") != null || qp.get("carry_bags") != null) bagsTouched = true;
      setVal("phone", qp.get("phone"));
      setVal("email", qp.get("email"));
      const vc = qp.get("vehicle_class");
      if (vc && ["sedan","suv","maxi","wheelchair"].includes(vc)) {
        el("vehicle_class").value = vc;
        if (el("vehicle_override")) el("vehicle_override").value = "true";
      }
      if (qp.get("pickup_at")) {
        el("pickup_at").value = qp.get("pickup_at");
        el("when_mode").value = "later";
        const whenWrapEl = form.querySelector(".dt-when");
        if (whenWrapEl) whenWrapEl.hidden = false;
        form.querySelectorAll(".dt-toggle button").forEach(b =>
          b.classList.toggle("is-active", b.dataset.when === "later"));
      }
    }

    // Build a waypoint object for the backend: prefer the picked place_id /
    // lat-lng (exact), else the typed text (server geocodes it).
    function waypointFrom(inputEl) {
      const wp = { text: (inputEl.value || "").trim() };
      if (inputEl.dataset.placeId) wp.place_id = inputEl.dataset.placeId;
      if (inputEl.dataset.lat && inputEl.dataset.lng) {
        wp.lat = parseFloat(inputEl.dataset.lat);
        wp.lng = parseFloat(inputEl.dataset.lng);
      }
      wp.address = wp.text;
      return wp;
    }

    // Destination dropdown (homepage): terminals + "Other address". Route widgets
    // have no <select>, so these helpers fall back to the free-text input.
    // Destination = EITHER a terminal picked from the dropdown OR a typed
    // address/hotel — whichever the customer filled. A typed address wins (it's
    // more specific). They clear each other (wired below) so there's no conflict.
    function effectiveDropoffText() {
      const typed = ((dropoffQ && dropoffQ.value) || "").trim();
      if (typed) return typed;
      if (dropoffSel && dropoffSel.value) return dropoffSel.value.trim();
      return "";
    }
    function destWaypoint() {
      const typed = ((dropoffQ && dropoffQ.value) || "").trim();
      if (typed) return waypointFrom(dropoffQ);   // free-text (+place_id if picked)
      if (dropoffSel && dropoffSel.value) return { text: dropoffSel.value, address: dropoffSel.value };
      return waypointFrom(dropoffQ);
    }
    if (dropoffSel) {
      // Pick a terminal → clear any typed address (terminal becomes the dest).
      dropoffSel.addEventListener("change", () => {
        if (dropoffSel.value && dropoffQ) {
          dropoffQ.value = "";
          delete dropoffQ.dataset.placeId; delete dropoffQ.dataset.lat; delete dropoffQ.dataset.lng;
        }
        recompute();
      });
      // Type an address → deselect the terminal (typed address becomes the dest).
      if (dropoffQ) dropoffQ.addEventListener("input", () => {
        if (dropoffQ.value.trim() && dropoffSel.value) dropoffSel.value = "";
      });
    }

    function readState() {
      return {
        pickup_q: pickupQ.value,
        dropoff_q: effectiveDropoffText(),
        pax: parseInt(el("pax").value, 10) || 0,
        large_bags: parseInt(el("large_bags").value, 10) || 0,
        carry_bags: parseInt(el("carry_bags").value, 10) || 0,
        oversize_items: (el("oversize_items") && el("oversize_items").value === "1") ? 1 : 0,
        when_mode: el("when_mode").value,
        pickup_at: el("pickup_at").value,
        vehicle_class: el("vehicle_class").value,
        vehicle_override: el("vehicle_override").value === "true",
        phone: (el("phone") && el("phone").value) || "",
        email: (el("email") && el("email").value) || "",
        is_parcel_delivery: !!(el("is_parcel_delivery") && el("is_parcel_delivery").value === "true"),
      };
    }
    let unlocked = false;       // price stays hidden until phone+email submitted
    let lastQuote = null;       // last successful /api/route-fare.php response
    let lastQuoteKey = "";      // signature of the trip the lastQuote was for
    let lastBookHref = null;    // Stripe checkout_url already created for this trip
    let lastBookedKey = "";     // trip signature we've already auto-sent a pay-link for
    let verifiedPhoneToken = null; // OTP verified-phone token for this session
    let verifiedPhone = "";        // the phone string that token was issued for
    let otpPanel = null;           // OTP code-entry panel (built once, reused)
    let otpOnVerified = null;      // latest "verified → finalise" callback (avoids staleness)
    let bagsTouched = false;       // customer must declare luggage before we quote
                                   // (operator 2026-09-23: under-declared bags = wrong quote)
    // Customer must consciously set pax (0 is valid — parcel job). A count the form
    // already shows (1+, e.g. the homepage default or a ?pax= handoff) IS a visible
    // answer, so it counts as chosen; only a 0 start still needs a tap.
    // (2026-09-24: forms that displayed "1" still blocked submit until 0 then 1 was tapped.)
    let paxTouched = (parseInt(el("pax").value, 10) || 0) >= 1;
    let parcelConfirmed = false;   // set once the customer answers the 0-pax parcel-delivery prompt
    let luggageConfirmed = false;  // set once the customer answers the "no luggage?" prompt

    // A coarse drop-off "destination slug" guess for the luggage floor / strict
    // -dest rules only (NOT for pricing — pricing is live). Mirrors the keyword
    // map; returns "" when we can't tell (then no floor is forced).
    function guessDropoffSlug(text) {
      return resolveDropoffSlug(text, locations);
    }

    // -- Steppers ----------------------------------------------------
    form.querySelectorAll(".stepper").forEach(stp => {
      const fld = stp.dataset.field;
      const valEl = stp.querySelector(".stepper-val");
      const sync = () => { valEl.textContent = el(fld).value; };
      const markBags = () => { if (fld === "large_bags" || fld === "carry_bags") bagsTouched = true; };
      const markPax = () => {
        if (fld !== "pax") return;
        paxTouched = true;
        // Pax moved off 0 → this is a normal passenger trip again; clear any
        // earlier parcel-delivery confirmation so it doesn't stick around.
        if ((parseInt(el("pax").value, 10) || 0) > 0) {
          parcelConfirmed = false;
          if (el("is_parcel_delivery")) el("is_parcel_delivery").value = "false";
          const pc = form.querySelector("[data-parcel-check]");
          if (pc) pc.hidden = true;
        }
      };
      stp.querySelector('[data-step="dec"]').addEventListener("click", () => {
        el(fld).value = Math.max(0, (parseInt(el(fld).value, 10) || 0) - 1);
        markBags(); markPax(); sync(); recompute();
      });
      stp.querySelector('[data-step="inc"]').addEventListener("click", () => {
        el(fld).value = (parseInt(el(fld).value, 10) || 0) + 1;
        markBags(); markPax(); sync(); recompute();
      });
      sync();
    });

    // -- Parcel-delivery confirmation (0 pax) ------------------------
    (function setupParcelCheck() {
      const pc = form.querySelector("[data-parcel-check]");
      if (!pc) return;
      const yesBtn = pc.querySelector('[data-parcel="yes"]');
      const noBtn = pc.querySelector('[data-parcel="no"]');
      if (yesBtn) yesBtn.addEventListener("click", () => {
        parcelConfirmed = true;
        if (el("is_parcel_delivery")) el("is_parcel_delivery").value = "true";
        pc.hidden = true;
        if (typeof form.requestSubmit === "function") form.requestSubmit();
        else form.dispatchEvent(new Event("submit", { cancelable: true }));
      });
      if (noBtn) noBtn.addEventListener("click", () => {
        pc.hidden = true;
        const incBtn = form.querySelector('.stepper[data-field="pax"] [data-step="inc"]');
        if (incBtn) incBtn.click();
      });
    })();

    // -- "No luggage at all?" confirmation (friendlier than a validation
    // error demanding the customer tap an already-0 counter — operator
    // 2026-09-24: not everyone realises 0 still needs a conscious tap).
    (function setupLuggageCheck() {
      const lc = form.querySelector("[data-luggage-check]");
      if (!lc) return;
      const yesBtn = lc.querySelector('[data-luggage="yes"]');
      const noBtn = lc.querySelector('[data-luggage="no"]');
      if (yesBtn) yesBtn.addEventListener("click", () => {
        luggageConfirmed = true;
        bagsTouched = true;
        lc.hidden = true;
        if (typeof form.requestSubmit === "function") form.requestSubmit();
        else form.dispatchEvent(new Event("submit", { cancelable: true }));
      });
      if (noBtn) noBtn.addEventListener("click", () => {
        lc.hidden = true;
        const incBtn = form.querySelector('.stepper[data-field="large_bags"] [data-step="inc"]');
        if (incBtn) incBtn.click();
      });
    })();

    // -- Oversize/bulky item toggle (surfboard, golf clubs, pram, boxes) --
    // These don't fit the large/carry-on bag counters and force a People
    // Mover regardless of pax (mirrors requiredVehicle's oversize>=1 rule).
    // Previously hardcoded to 0 everywhere — customers had no way to declare
    // it (operator 2026-09-23 gap fix).
    (function setupOversizeToggle() {
      const btn = form.querySelector("[data-oversize-toggle]");
      if (!btn) return;
      const actionEl = btn.querySelector("[data-oversize-action]");
      btn.addEventListener("click", () => {
        const on = el("oversize_items").value !== "1";
        el("oversize_items").value = on ? "1" : "0";
        btn.classList.toggle("is-on", on);
        if (actionEl) actionEl.textContent = on ? "✓ Added" : "+ Add";
        recompute();
      });
    })();

    // -- Date/time toggle -------------------------------------------
    const whenWrap = $(".dt-when");
    form.querySelectorAll(".dt-toggle button").forEach(btn => {
      btn.addEventListener("click", () => {
        const mode = btn.dataset.when;
        el("when_mode").value = mode;
        form.querySelectorAll(".dt-toggle button").forEach(b =>
          b.classList.toggle("is-active", b === btn));
        if (whenWrap) whenWrap.hidden = (mode !== "later");
        recompute();
      });
    });

    // -- Vehicle option selection (PATCH 2) -------------------------
    form.querySelectorAll(".vehicle-option").forEach(opt => {
      opt.addEventListener("click", () => {
        if (opt.classList.contains("is-disabled")) return;
        const veh = opt.dataset.veh;
        el("vehicle_class").value = veh;
        el("vehicle_override").value = "true";  // customer consciously chose
        // Wheelchair/Cabcharge/subsidy-scheme bookings are call-to-book, not
        // online self-serve (operator 2026-09-24: keep the online flow simple).
        const note = form.querySelector("[data-wheelchair-note]");
        if (note) note.hidden = (veh !== "wheelchair");
        recompute();
      });
    });
    const whyBtn = $("[data-why]");
    if (whyBtn) whyBtn.addEventListener("click", () => {
      const exp = $(".vehicle-expander");
      if (exp) exp.open = !exp.open;
    });

    // -- Live recompute: auto-bump + vehicle UI ---------------------
    // Pricing is now SERVER-side (live point-to-point Google Routes). This
    // function only runs the local auto-bump / vehicle-UI logic and paints
    // tier prices from the LAST server quote (lastQuote.fares) when available
    // and the trip hasn't changed. No client-side fare math (tolls need the
    // server Routes call) — computeFare() is no longer called here.
    function recompute() {
      const st = readState();
      const vehLabelEl = $("[data-veh-label]");
      const vehWhyEl = $("[data-veh-why]");

      // Coarse drop-off slug guess — only for the luggage floor / strict-dest
      // rules, NOT for pricing. "" when we can't tell → no forced floor.
      const destSlug = guessDropoffSlug(st.dropoff_q);
      const destForFloor = destSlug
        ? (locations.destinations.find(x => x.slug === destSlug) || null)
        : null;

      // Floor + required (physical min) + recommended (operator default).
      const floor = luggageFloor(st.pax, destForFloor);
      const large = Math.max(st.large_bags, floor.large);
      const carry = Math.max(st.carry_bags, floor.carry);
      const need = requiredVehicle(st.pax, large, carry, st.oversize_items, destSlug);
      const rec  = recommendedVehicle(st.pax, large, carry, st.oversize_items, destSlug);

      // Selected class: if the customer consciously chose one, keep it (but
      // never below what physically fits). Otherwise default to RECOMMENDED.
      let vClass = st.vehicle_class || "sedan";
      if (!st.vehicle_override) {
        if (vClass !== "wheelchair") vClass = rec;
      }
      if (CLASS_RANK[vClass] < CLASS_RANK[need] && vClass !== "wheelchair") vClass = need;
      el("vehicle_class").value = vClass;

      // Prices come ONLY from the last server quote, and only if it's still
      // for the current trip + time + extras signature.
      const showPrices = unlocked && lastQuote && lastQuote.fares &&
                         lastQuoteKey === tripKey(st);
      const prices = showPrices ? lastQuote.fares
                                : { sedan: null, suv: null, maxi: null, wheelchair: null };

      // Paint vehicle options.
      form.querySelectorAll(".vehicle-option").forEach(opt => {
        const veh = opt.dataset.veh;
        const priceEl = opt.querySelector("[data-veh-price]");
        // No price mid-flow — the fare appears once, at the bottom result panel
        // ("the end"). Picking a tier here is about FIT; the single figure below
        // updates to match (operator 2026-06-07: showing price mid-booking loses
        // customers).
        if (priceEl) priceEl.textContent = "";
        const blocked = (veh !== "wheelchair") && (CLASS_RANK[veh] < CLASS_RANK[need]);
        opt.classList.toggle("is-disabled", blocked);
        opt.classList.toggle("is-selected", veh === vClass);
      });

      // Vehicle summary row — label + capacity REASON only. No price mid-flow:
      // the fare appears once, at the bottom result panel ("the end"), so the
      // customer decides on FIT here, not on price (operator 2026-06-07).
      if (vehLabelEl) vehLabelEl.textContent = VEH_META[vClass].label;
      let reason = "";
      if (vClass !== "sedan" && vClass !== "wheelchair") {
        const drivenByPax = (vClass === "maxi") ? (st.pax >= 5) : (st.pax >= 3);
        if (CLASS_RANK[need] > 1 && CLASS_RANK[vClass] >= CLASS_RANK[need]) {
          // Required by capacity — say what the bigger vehicle SOLVES, not price.
          reason = st.oversize_items >= 1
            ? "room for your surfboard, golf clubs, pram or boxes"
            : drivenByPax
              ? ("room for " + st.pax + " passengers")
              : "boot space for your bags — bags ride in the boot, not on the seats";
        } else if (vClass === "suv") {
          reason = "more room and a smoother ride";  // comfort default
        }
      }
      if (vehWhyEl) vehWhyEl.textContent = reason ? "(" + reason + ")" : "";

      // Fare panel — only after a successful server quote for this trip.
      const res = $(".bf-result");
      if (res) {
        if (showPrices && !lastQuote.regional && prices[vClass] != null) {
          res.hidden = false;
          hideHeroCopyOnceFareShown();
          // 13cabs-style (operator 2026-09-22): show the FIXED FARE up front, so
          // the customer sees the price BEFORE entering contact details. This
          // reverses the earlier contact-gated "no number on page" model.
          res.querySelector(".bf-fare").textContent = "A$" + prices[vClass];
          res.querySelector(".bf-detail").textContent =
            `Fixed fare · ${VEH_META[vClass].label} · ${st.pickup_q} → ${st.dropoff_q}. No meter, no surge — locked in writing.`;
        } else {
          res.hidden = true;
        }
      }
      return { st, vClass, need };
    }

    // Trip signature — when this changes, a prior server quote is stale.
    function tripKey(st) {
      return [
        (st.pickup_q || "").trim().toLowerCase(),
        (st.dropoff_q || "").trim().toLowerCase(),
        el("vehicle_class").value,
        st.when_mode === "later" ? st.pickup_at : "now",
        el("meet_greet") && el("meet_greet").checked ? "mg" : "",
        el("second_pickup") && el("second_pickup").checked ? "sp" : "",
      ].join("|");
    }

    // -- Validation UX (decision 6) ---------------------------------
    function fieldContainer(name) {
      // Stepper fields (pax / bags) use a hidden input that sits OUTSIDE the visible
      // stepper card — anchor their errors to the card or the message lands invisibly.
      const stepCard = form.querySelector('.stepper[data-field="' + name + '"]');
      if (stepCard) return stepCard;
      const node = el(name);
      if (!node) return null;
      return node.closest(".addr-input, .dt-when, .stepper") || node;
    }
    function clearErrors() {
      form.querySelectorAll(".field--error").forEach(n => n.classList.remove("field--error"));
      form.querySelectorAll(".field-error-msg").forEach(n => n.remove());
    }
    function showValidationErrors(errors) {
      clearErrors();
      errors.forEach(e => {
        const c = fieldContainer(e.field);
        if (!c) return;
        c.classList.add("field--error");
        const msg = document.createElement("p");
        msg.className = "field-error-msg" + (e.callout ? " field-error-msg--callout" : "");
        if (e.html) msg.innerHTML = e.html; else msg.textContent = e.message;
        // Stepper cards live in a 3-column grid — put their message under the whole row.
        const anchor = c.classList.contains("stepper") ? c.parentNode : c;
        anchor.parentNode.insertBefore(msg, anchor.nextSibling);
      });
      if (errors.length) {
        const first = el(errors[0].field);
        if (first && first.focus) first.focus();
      }
    }
    // Clear a field's error as soon as the customer edits it.
    ["pickup_q", "dropoff_q", "dropoff_select", "pickup_at", "phone", "email"].forEach(name => {
      const node = el(name);
      const clear = () => {
        const c = fieldContainer(name);
        if (c) { c.classList.remove("field--error"); }
        const anc = c && c.classList.contains("stepper") ? c.parentNode : c;
        const sib = anc && anc.nextSibling;
        if (sib && sib.classList && sib.classList.contains("field-error-msg")) sib.remove();
      };
      if (node) { node.addEventListener("input", clear); node.addEventListener("change", clear); }
    });

    // Recompute live on any field edit.
    ["input", "change"].forEach(ev => form.addEventListener(ev, e => {
      if (e.target && e.target.name) recompute();
    }));

    // -- Submit: validate → POST to live point-to-point pricing -----
    // The fare is computed SERVER-side from Google Routes (km/min/tolls) +
    // compute_fare. We never compute distance client-side (tolls need the
    // server Routes call). Regional trips (>80 km) come back flagged → we
    // show a "request a fixed quote" state instead of an instant price.
    // ===== OTP (phone verification) — anti-fraud gate, operator 2026-06-07 =====
    // Fake bookings are a real taxi-industry scam (rival drivers/competitors), so
    // we verify the phone with a 6-digit code BEFORE creating the Stripe session
    // and sending the pay-link. Works for AU and overseas numbers (Twilio Verify
    // is international — overseas customers enter their +country-code number).
    async function sendOtp(phone, panel) {
      const msg = panel && panel.querySelector(".bf-otp-msg");
      const err = panel && panel.querySelector(".bf-otp-err");
      if (err) { err.style.display = "none"; err.textContent = ""; }
      try {
        const r = await fetch("/api/sms-verify.php", {
          method: "POST", headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ phone }),
        });
        const d = await r.json().catch(() => ({}));
        if (r.ok && d && d.ok) {
          // d.sent === false means Twilio isn't configured (dev only) — still let them through.
          if (msg) msg.textContent = "We texted a 6-digit code to " + phone + ". Enter it to confirm your booking.";
        } else {
          // Surface the real reason instead of pretending we sent a code.
          const e = (d && d.error) || "";
          const callout = e === "invalid_au_mobile";
          const html =
            e === "rate_limit_phone" ? "Too many code requests for this number — please wait a few minutes, or call <a href=\"tel:+61253010062\">02 5301 0062</a>." :
            e === "rate_limit_ip"    ? "Too many attempts from your connection — please wait a few minutes, or call <a href=\"tel:+61253010062\">02 5301 0062</a>." :
            e === "invalid_au_mobile"? "That mobile number doesn't look right.<br>" +
              "<strong>Australian mobiles:</strong> 04XX XXX XXX.<br>" +
              "<strong>Booking from overseas?</strong> Include your country code with a "
              + "&ldquo;+&rdquo; &mdash; e.g. +1 415 555 0100 (US), +44 7911 123456 (UK), +64 21 123 4567 (NZ), then tap Resend.<br>"
              + "Can't get it working? Call <a href=\"tel:+61253010062\">+61 2 5301 0062</a> and we'll book it for you." :
            "We couldn't send your code just now — tap Resend, or call <a href=\"tel:+61253010062\">02 5301 0062</a>.";
          if (msg) msg.textContent = "";
          if (err) {
            err.innerHTML = html;
            err.classList.toggle("field-error-msg--callout", callout);
            err.style.display = "block";
          }
        }
      } catch (e) {
        if (msg) msg.textContent = "";
        if (err) { err.textContent = "Network error sending your code — tap Resend, or call 02 5301 0062."; err.style.display = "block"; }
      }
    }

    function showOtpStep(phone, onVerified) {
      otpOnVerified = onVerified;   // always point at the latest trip's callback
      if (!otpPanel) {
        otpPanel = document.createElement("div");
        otpPanel.className = "bf-otp";
        otpPanel.style.cssText = "margin-top:14px;";
        otpPanel.innerHTML =
          '<p class="bf-otp-msg" style="font-size:.9rem;margin:0 0 8px;">Enter the 6-digit code we just texted to confirm your booking.</p>' +
          '<input class="input bf-otp-code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" placeholder="6-digit code" style="text-align:center;letter-spacing:.3em;font-size:1.1rem;">' +
          '<button type="button" class="cta--gold bf-otp-verify" style="display:block;width:100%;margin-top:10px;">Verify &amp; complete booking &rarr;</button>' +
          '<p style="font-size:.8rem;margin:8px 0 0;text-align:center;">Didn\'t get it? <a href="#" class="bf-otp-resend">Resend code</a></p>' +
          '<p class="bf-otp-err" style="color:#c0392b;font-size:.85rem;margin:8px 0 0;display:none;"></p>';
        // Place the code panel directly AFTER the Book-now button so it appears
        // right where the customer just tapped — not buried below the result area
        // where they'd have to scroll to find it.
        const otpAnchor = form.querySelector('button[type="submit"]') || form.querySelector(".bf-result");
        if (otpAnchor && otpAnchor.parentNode) otpAnchor.parentNode.insertBefore(otpPanel, otpAnchor.nextSibling);
        else (form.querySelector(".bf-result") || form).appendChild(otpPanel);

        const codeEl = otpPanel.querySelector(".bf-otp-code");
        const errEl  = otpPanel.querySelector(".bf-otp-err");
        const vBtn   = otpPanel.querySelector(".bf-otp-verify");
        const showErr = m => { errEl.textContent = m || ""; errEl.style.display = m ? "block" : "none"; };

        vBtn.addEventListener("click", async () => {
          const code = (codeEl.value || "").replace(/\D/g, "");
          if (code.length < 4) { showErr("Enter the code from the text message."); return; }
          vBtn.disabled = true; vBtn.textContent = "Verifying…"; showErr("");
          try {
            const r = await fetch("/api/sms-verify-check.php", {
              method: "POST", headers: { "Content-Type": "application/json" },
              body: JSON.stringify({ phone: otpPanel.dataset.phone, code }),
            });
            const d = await r.json().catch(() => ({}));
            if (r.ok && d.ok && d.token) {
              otpPanel.style.display = "none";
              if (typeof otpOnVerified === "function") await otpOnVerified(d.token);
            } else {
              showErr(d.error === "wrong_code" ? "That code didn't match — check the text and try again." :
                      (d.error === "rate_limit" || d.error === "rate_limit_phone") ? "Too many attempts — wait a few minutes." :
                      "Couldn't verify that code — please try again.");
              vBtn.disabled = false; vBtn.textContent = "Verify & complete booking →";
            }
          } catch (e) {
            showErr("Network error — please try again.");
            vBtn.disabled = false; vBtn.textContent = "Verify & complete booking →";
          }
        });
        otpPanel.querySelector(".bf-otp-resend").addEventListener("click", (ev) => {
          ev.preventDefault(); sendOtp(otpPanel.dataset.phone, otpPanel);
        });
      }
      otpPanel.dataset.phone = phone;
      otpPanel.style.display = "block";
      // Pull the code panel into view so the customer sees it immediately after
      // tapping Book now (mobile input-focus alone doesn't reliably scroll).
      try { otpPanel.scrollIntoView({ behavior: "smooth", block: "center" }); } catch (e) {}
      const vBtn = otpPanel.querySelector(".bf-otp-verify");
      if (vBtn) { vBtn.disabled = false; vBtn.textContent = "Verify & complete booking →"; }
      // Hide the live "Continue/Pay" CTA while the customer verifies.
      const cta = form.querySelector(".cta--gold:not(.bf-otp-verify), [data-continue]");
      if (cta) cta.style.display = "none";
      sendOtp(phone, otpPanel);
      const codeEl = otpPanel.querySelector(".bf-otp-code");
      if (codeEl) { codeEl.value = ""; try { codeEl.focus(); } catch (e) {} }
    }

    // ---- 13cabs-style two-phase flow (operator 2026-09-22) ----
    // PHASE "trip": validate the trip only → price it server-side → SHOW the
    //   fixed fare number → unveil the contact step.
    // PHASE "contact": validate mobile+email → OTP → book → Stripe pay-link.
    // The customer sees the price BEFORE giving contact details, like 13cabs.
    let submitting = false;
    let phase = "trip";

    function revealContact() {
      const c = form.querySelector(".bf-contact");
      if (c) c.hidden = false;
      const h = form.querySelector("[data-contact-heading]");
      if (h) h.hidden = false;
    }
    function pricePayload(st) {
      const large = Math.max(st.large_bags, luggageFloor(st.pax, null).large);
      const carry = Math.max(st.carry_bags, luggageFloor(st.pax, null).carry);
      return {
        payload: {
          pickup:  waypointFrom(pickupQ),
          dropoff: destWaypoint(),
          pickup_at: st.when_mode === "later" ? st.pickup_at : "",
          when_mode: st.when_mode,
          pax: st.pax,
          large_bags: large,
          carry_bags: carry,
          oversize_items: st.oversize_items,
          vehicle_class: el("vehicle_class").value,
          meet_greet:    el("meet_greet") ? el("meet_greet").checked : false,
          second_pickup: el("second_pickup") ? el("second_pickup").checked : false,
          phone: (st.phone || "").trim(),
          email: (st.email || "").trim(),
          name: (el("name") && el("name").value || "").trim(),
        }, large, carry,
      };
    }

    // ===== Finalise: create Stripe session + text/email the pay-link =====
    // Runs only AFTER the phone is OTP-verified. Reads the cached priced quote
    // (lastQuote) + current state. book.php carries the verified token; with
    // SMS_VERIFY_REQUIRED=1 it also rejects unverified bookings server-side.
    async function finalize(verifiedToken) {
      const data = lastQuote;
      const st = readState();
      if (!data || !data.ref) {
        const params = new URLSearchParams({
          pickup_address: st.pickup_q.trim(), dropoff_address: st.dropoff_q.trim(),
          phone: st.phone.trim(), email: st.email.trim(),
        });
        window.location.href = "/quote.html?" + params.toString();
        return;
      }
      const large = Math.max(st.large_bags, luggageFloor(st.pax, null).large);
      const carry = Math.max(st.carry_bags, luggageFloor(st.pax, null).carry);
      const next = form.dataset.next || "quote";
      let href;
      if (next === "book" && data.ref) {
        href = "/book.html?ref=" + encodeURIComponent(data.ref);
      } else {
        const params = new URLSearchParams({
          ref: data.ref || "",
          pickup_address: st.pickup_q.trim(),
          dropoff_address: st.dropoff_q.trim(),
          pickup_at: st.when_mode === "later" ? st.pickup_at : "",
          pax: String(st.pax),
          large_bags: String(large),
          carry_bags: String(carry),
          oversize_items: String(st.oversize_items),
          bags: String(large + carry),
          vehicle_class: data.vehicle_class || el("vehicle_class").value,
          fare_aud: String(data.fare_aud),
          phone: st.phone.trim(),
          email: st.email.trim(),
        });
        href = "/quote.html?" + params.toString();
      }
      {
        let payHref = lastBookHref;
        if (data.ref && lastQuoteKey !== lastBookedKey) {
          const busy = form.querySelector(".cta--gold:not(.bf-otp-verify), [data-continue]");
          if (busy) { busy.textContent = "Preparing secure payment…"; busy.disabled = true; }
          try {
            const bookResp = await fetch("/api/book.php", {
              method: "POST",
              headers: { "Content-Type": "application/json" },
              body: JSON.stringify({
                ref:   data.ref,
                name:  (el("name") && el("name").value || "").trim(),
                phone: st.phone.trim(),
                email: st.email.trim(),
                verified_token: verifiedToken || "",
              }),
            });
            const bookData = await bookResp.json().catch(() => ({}));
            if (bookResp.ok && bookData && bookData.checkout_url) {
              payHref = bookData.checkout_url;
              // Conversion event — pushed to GTM AND sent to GA4 (gtag) so it
              // shows up in Google Ads as the "booking_lead" conversion.
              try { window.dataLayer = window.dataLayer || []; window.dataLayer.push({ event: "booking_lead", ref: data.ref }); } catch (e2) {}
              try { if (typeof gtag === "function") gtag("event", "booking_lead", { ref: data.ref }); } catch (e3) {}
            }
          } catch (e) { /* fall through to the funnel link */ }
          lastBookedKey = lastQuoteKey;
          lastBookHref = payHref;
        }

        // Booking is complete. We do NOT show a payment link/button on the page
        // (operator 2026-09-23) — the fixed fare + secure pay link are sent by
        // text & email from book.php. On-page we only confirm.
        const res = $(".bf-result");
        if (res) {
          res.dataset.locked = "1";
          res.hidden = false;
          hideHeroCopyOnceFareShown();
          let sent = res.querySelector("[data-sent-note]");
          if (!sent) {
            sent = document.createElement("p");
            sent.setAttribute("data-sent-note", "1");
            sent.style.cssText = "margin:12px 0 0;font-size:.92rem;line-height:1.5;color:var(--ink-2,#333);text-align:center;font-weight:600;";
            res.appendChild(sent);
          }
          sent.textContent = "✅ Booking confirmed! We've sent your confirmation by text and email, and we'll call to confirm your pickup. Questions? Call 02 5301 0062.";
        }
        // Replace the live CTA with a simple "complete" state — no pay button.
        const existing = form.querySelector("[data-continue]");
        if (existing) existing.remove();
        const liveCta = form.querySelector(".cta--gold:not(.bf-otp-verify)");
        if (liveCta) {
          const done = document.createElement("div");
          done.setAttribute("data-continue", "1");
          done.style.cssText = "text-align:center;margin-top:12px;font-weight:800;font-size:1rem;color:var(--primary,#0F1E3D);";
          done.textContent = "Booking complete ✓";
          liveCta.replaceWith(done);
        }
      }

    }

    // Phase 2 helper: OTP gate → finalise (create Stripe session + pay-link).
    // Already verified this session (same phone, 60-min token) → finalise now;
    // otherwise show the code-entry step and finalise once the code checks out.
    async function runBook(st) {
      const phoneNow = st.phone.trim();
      if (verifiedPhoneToken && verifiedPhone === phoneNow) {
        await finalize(verifiedPhoneToken);
      } else {
        verifiedPhoneToken = null;
        showOtpStep(phoneNow, async (token) => {
          verifiedPhoneToken = token;
          verifiedPhone = phoneNow;
          await finalize(token);
        });
      }
    }

    form.addEventListener("submit", async e => {
      e.preventDefault();
      if (el("company") && el("company").value) return;   // honeypot
      if (submitting) return;
      const st = readState();
      const cta = form.querySelector(".cta--gold:not(.bf-otp-verify)");

      // Trip edited after a fare was shown → drop back to re-price it.
      if (phase !== "trip" && lastQuoteKey !== tripKey(st)) phase = "trip";

      // ---------- PHASE 1: price the trip + SHOW the fixed fare ----------
      if (phase === "trip") {
        const { valid, errors } = pure_validateTrip(st);
        if (!valid) { showValidationErrors(errors); return; }
        // Luggage must be declared before we quote — an under-declared load is
        // priced as a sedan (wrong/gamed fare). Force a conscious choice (0 is
        // fine) via a friendly confirm prompt rather than a validation error —
        // a customer who sees "0" already showing has no reason to think they
        // need to tap it (operator 2026-09-24).
        // Luggage is OPTIONAL at booking (operator 2026-09-27): never block the quote/booking on
        // undeclared bags — the customer can review and edit luggage when they pay. The server still
        // applies the destination luggage floor so an undeclared load can't dodge the vehicle bump.
        // Pax must be a conscious choice too — 0 is valid (parcel/package job)
        // but the customer has to actually tap the stepper first.
        if (!paxTouched) {
          showValidationErrors([{ field: "pax",
            message: "How many passengers? Tap + to choose (0 means a parcel or package delivery)." }]);
          return;
        }
        // 0 pax + not yet confirmed → ask "is this a parcel delivery?" instead
        // of silently guessing. Confirming just labels the job; any payment
        // method still applies (operator 2026-09-23).
        if (st.pax === 0 && !parcelConfirmed) {
          clearErrors();
          const pc = form.querySelector("[data-parcel-check]");
          if (pc) { pc.hidden = false; try { pc.scrollIntoView({ behavior: "smooth", block: "center" }); } catch (e) {} }
          return;
        }
        // Mobile number required BEFORE pricing (operator 2026-10-13): most visitors who
        // see a price never give contact details, leaving nothing to follow up with. The
        // number is captured with the quote itself (route-fare.php) regardless of whether
        // they continue to full booking, so an operator can manually chase a real lead.
        // Only phone is gated here — name + email stay in the later .bf-contact step so
        // this doesn't reintroduce full contact-gating friction (CLAUDE.md §22.6 history).
        const phoneDigitsEarly = (st.phone || "").replace(/[^\d]/g, "");
        if (phoneDigitsEarly.length < 8 || !isPlausiblePhoneFormat(st.phone || "")) {
          showValidationErrors([{
            field: "phone",
            message: phoneDigitsEarly.length < 8
              ? "Mobile number required — we'll text your fixed fare to it."
              : "That mobile number doesn't look right yet (e.g. 04XX XXX XXX).",
          }]);
          return;
        }
        clearErrors();
        submitting = true;
        if (cta) { cta.dataset.label = cta.textContent; cta.textContent = "Getting your fixed fare…"; cta.disabled = true; }
        const { payload } = pricePayload(st);
        let resp, data;
        try {
          resp = await fetch("/api/route-fare.php", {
            method: "POST", headers: { "Content-Type": "application/json" },
            body: JSON.stringify(payload),
          });
          data = await resp.json();
        } catch (err) {
          submitting = false;
          if (cta && cta.dataset.label) { cta.textContent = cta.dataset.label; cta.disabled = false; }
          showValidationErrors([{ field: "dropoff_q", message: "Network error getting your fare — please try again." }]);
          return;
        }
        submitting = false;
        if (cta && cta.dataset.label) { cta.textContent = cta.dataset.label; cta.disabled = false; }
        if (!resp.ok && !data.regional) {
          showValidationErrors([{ field: "dropoff_q",
            message: data.detail || data.error || "We couldn't price that trip — try a more specific address." }]);
          return;
        }

        const res = $(".bf-result");
        if (data.regional) {
          // Regional (>80 km): no instant metro price — reveal contact, then on
          // confirm hand to the proven /quote.html request-a-quote server flow.
          unlocked = false; lastQuote = data; lastQuoteKey = tripKey(readState());
          if (res) {
            res.hidden = false;
            hideHeroCopyOnceFareShown();
            res.querySelector(".bf-fare").textContent = "Regional";
            res.querySelector(".bf-detail").textContent =
              data.message || "This is a regional trip — enter your details and we'll confirm your fixed quote by text and email.";
          }
          revealContact();
          phase = "regional";
          if (cta) cta.textContent = "Request my fixed quote →";
          try { (res || cta).scrollIntoView({ behavior: "smooth", block: "center" }); } catch (e2) {}
          return;
        }

        // Metro priced → cache, SHOW the fare number (recompute), unveil contact.
        unlocked = true; lastQuote = data; lastQuoteKey = tripKey(readState());
        if (data.vehicle_class) { el("vehicle_class").value = data.vehicle_class; el("vehicle_override").value = "true"; }
        // The trip key includes the vehicle class, so re-key AFTER the server's class is applied
        // (and again after recompute settles it) — otherwise the key mismatches, the fare panel
        // stays hidden and the customer reaches the contact step without ever seeing a price.
        lastQuoteKey = tripKey(readState());
        recompute();
        lastQuoteKey = tripKey(readState());
        recompute();
        revealContact();
        phase = "contact";
        if (cta) { cta.textContent = "Confirm booking →"; delete cta.dataset.label; }
        try { (res || cta).scrollIntoView({ behavior: "smooth", block: "center" }); } catch (e2) {}
        return;
      }

      // ---------- PHASE "regional": contact → server request-a-quote ----------
      if (phase === "regional") {
        const { valid, errors } = pure_validateContact(st);
        if (!valid) { showValidationErrors(errors); return; }
        clearErrors();
        const params = new URLSearchParams({
          pickup_address: st.pickup_q.trim(), dropoff_address: st.dropoff_q.trim(),
          pickup_at: st.when_mode === "later" ? st.pickup_at : "",
          pax: String(st.pax), phone: st.phone.trim(), email: st.email.trim(),
        });
        window.location.href = "/quote.html?" + params.toString();
        return;
      }

      // ---------- PHASE "contact": metro booking → OTP → Stripe ----------
      const { valid, errors } = pure_validateContact(st);
      if (!valid) { showValidationErrors(errors); return; }
      clearErrors();
      await runBook(st);
    });

    // Focus mode (operator 2026-09-23): on SEO/route pages, once the customer
    // taps an address field, collapse the page to just the booking form (hide
    // the SEO sections via body.ffc-focus). Only where the #fare-calculator SEO
    // layout exists — never on the homepage or the transactional funnel.
    (function setupFocusMode() {
      const seoSection = document.getElementById("fare-calculator");
      if (!seoSection || !form.closest("[data-fare-calc]")) return;
      let restore = null;
      const enter = () => {
        if (document.body.classList.contains("ffc-focus")) return;
        document.body.classList.add("ffc-focus");
        if (!restore) {
          restore = document.createElement("button");
          restore.type = "button";
          restore.className = "ffc-focus-restore";
          restore.textContent = "Show route details";
          restore.addEventListener("click", () => document.body.classList.remove("ffc-focus"));
          seoSection.appendChild(restore);
        }
      };
      [pickupQ, dropoffQ].forEach(inp => { if (inp) inp.addEventListener("focus", enter); });
    })();

    recompute();
  }

  function init() {
    const bf = document.querySelector("[data-booking-form]");
    const hosts = document.querySelectorAll("[data-fare-calc]");
    if (bf) {
      loadLocations()
        .then(locs => { try { initBookingForm(bf, locs); } catch (e) { console.error("[booking-form] init failed", e); } })
        .catch(err => console.error("[booking-form] locations load failed", err));
    }
    if (!hosts.length) return;
    loadLocations()
      .then(locs => {
        hosts.forEach(host => {
          try {
            buildWidget(host, locs);
            activate(host, locs);
          } catch (e) {
            console.error("[fare-calc] init failed for", host, e);
            host.innerHTML = '<div class="ffc-failed">Calculator unavailable — call 02 5301 0062 to book.</div>';
          }
        });
      })
      .catch(err => {
        console.error("[fare-calc] could not load locations:", err);
        hosts.forEach(host => {
          host.innerHTML = '<div class="ffc-failed">Calculator unavailable — call 02 5301 0062 to book.</div>';
        });
      });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
