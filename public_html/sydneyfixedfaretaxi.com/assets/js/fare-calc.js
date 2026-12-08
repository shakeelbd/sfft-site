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

  const VEHICLE_MULT = { sedan: 1.00, suv: 1.15, maxi: 1.50, wheelchair: 1.00 };

  // -- Extras pricing (CLAUDE.md §21) -------------------------------
  const EXTRAS_PRICE = {
    meet_greet:     25,    // A$25 one-time
    baby_capsule:    0,    // free
    booster_seat:    0,    // free
    second_pickup:  15,    // A$15 detour fee (operator may adjust if >5km extra)
  };

  function ceilToFive(n) { return Math.ceil(n / 5) * 5; }

  function computeFare(opts) {
    const km = Number(opts.km) || 0;
    const min = Number(opts.minutes) || 0;
    const accessFee = Number(opts.access_fee) || 0;
    const routeToll = Number(opts.route_toll) || 0;
    const airport = !!opts.airport;
    const lateNight = !!opts.late_night;
    const vClass = opts.vehicle_class || "sedan";
    const mult = VEHICLE_MULT[vClass] || 1.0;

    let base = FLAGFALL + (PER_KM * km) + (PER_MIN * min) + accessFee + (routeToll * 2);
    if (airport) base += AIRPORT_SURCHARGE;
    base = base * (1 + OPERATOR_MARGIN);

    let fare = ceilToFive(base * mult);
    if (lateNight) fare = ceilToFive(fare * 1.20);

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

  // -- Widget rendering --------------------------------------------
  function buildWidget(host, locations) {
    const presetPickup = host.dataset.pickup || "";
    const presetDropoff = host.dataset.dropoff || "";
    const size = host.dataset.size === "compact" ? "compact" : "full";

    host.classList.add("ffc", "ffc--" + size);
    host.innerHTML = `
      <form class="ffc-form" autocomplete="off" novalidate>
        <input type="text" name="company" class="ffc-honey" tabindex="-1" autocomplete="off" aria-hidden="true">

        <div class="ffc-row ffc-row-route">
          <label class="ffc-field">
            <span class="ffc-label">Pickup suburb (fare zone)</span>
            <select name="pickup" required>
              <option value="">Pickup suburb…</option>
              ${locations.suburbs.map(s =>
                `<option value="${s.slug}"${s.slug===presetPickup?" selected":""}>${s.name}</option>`
              ).join("")}
            </select>
          </label>
          <span class="ffc-arrow" aria-hidden="true">→</span>
          <label class="ffc-field">
            <span class="ffc-label">Drop-off</span>
            <select name="dropoff" required>
              <option value="">Drop-off…</option>
              ${locations.destinations.map(d =>
                `<option value="${d.slug}"${d.slug===presetDropoff?" selected":""}>${d.short}</option>`
              ).join("")}
            </select>
          </label>
        </div>

        <div class="ffc-row ffc-row-address">
          <label class="ffc-field">
            <span class="ffc-label">Pickup street address <span class="ffc-req">*</span></span>
            <input type="text" name="pickup_address" placeholder="e.g. 12 Smith St, Parramatta NSW 2150" required>
          </label>
          <label class="ffc-field">
            <span class="ffc-label">Drop-off street address <span class="ffc-opt">(optional for airports/terminals)</span></span>
            <input type="text" name="dropoff_address" placeholder="Terminal name, or street if drop-off is a residence">
          </label>
        </div>

        <div class="ffc-row ffc-row-options">
          <label class="ffc-field">
            <span class="ffc-label">Pickup date &amp; time</span>
            <input type="datetime-local" name="pickup_at" required>
          </label>
          <label class="ffc-field ffc-narrow">
            <span class="ffc-label">Pax</span>
            <input type="number" name="pax" min="1" max="11" value="1" required>
          </label>
          <label class="ffc-field ffc-narrow">
            <span class="ffc-label">Bags</span>
            <input type="number" name="bags" min="0" max="20" value="1" required>
          </label>
          <label class="ffc-field">
            <span class="ffc-label">Vehicle</span>
            <select name="vehicle_class">
              <option value="sedan">Sedan (4 pax)</option>
              <option value="suv">SUV (5 pax) · +15%</option>
              <option value="maxi">Maxi (7+ pax) · +50%</option>
              <option value="wheelchair">Wheelchair accessible</option>
            </select>
          </label>
        </div>

        <div class="ffc-row ffc-row-extras">
          <span class="ffc-extras-label">Add to your booking</span>
          <label class="ffc-chk">
            <input type="checkbox" name="meet_greet">
            <span>Meet &amp; greet at airport <strong class="ffc-px">+A$25</strong></span>
          </label>
          <label class="ffc-chk">
            <input type="checkbox" name="baby_capsule">
            <span>Baby capsule <strong class="ffc-px ffc-px-free">Free</strong></span>
          </label>
          <label class="ffc-chk">
            <input type="checkbox" name="booster_seat">
            <span>Booster seat <strong class="ffc-px ffc-px-free">Free</strong></span>
          </label>
          <label class="ffc-chk">
            <input type="checkbox" name="second_pickup" data-role="second-toggle">
            <span>Add a second pickup <strong class="ffc-px">+A$15</strong></span>
          </label>
        </div>

        <div class="ffc-row ffc-row-second" data-role="second-row" hidden>
          <label class="ffc-field">
            <span class="ffc-label">Second pickup address</span>
            <input type="text" name="second_pickup_address" placeholder="e.g. 24 Park Rd, Westmead NSW 2145">
            <span class="ffc-hint">Second pickup is included in the +A$15 fee for detours up to ~5 km extra. Longer detours are quoted separately.</span>
          </label>
        </div>

        <div class="ffc-banner ffc-banner-info" data-role="regional-notice" hidden>
          <strong>Regional trip</strong> — bookings outside Greater Sydney require a 12-hour minimum hold. We'll confirm timing on your booking call.
        </div>
        <div class="ffc-banner ffc-banner-warn" data-role="address-notice">
          <strong>Address verified at pickup.</strong> If your actual address is significantly outside the fare zone you selected (e.g. you choose <em>Parramatta</em> but live in Westmead or Wentworthville), the operator will quote any extra distance before pickup. Honesty up front saves time at the kerb.
        </div>
        <div class="ffc-banner ffc-banner-err" data-role="error" hidden></div>
        <div class="ffc-result" data-role="result">
          <div class="ffc-result-meta">
            <span class="ffc-result-label">Fixed fare</span>
            <span class="ffc-result-detail" data-role="detail">Choose your pickup and drop-off</span>
          </div>
          <div class="ffc-result-price">
            <span class="ffc-cur">A$</span><span data-role="fare">—</span>
          </div>
        </div>
        <div class="ffc-actions">
          <button type="submit" class="ffc-btn ffc-btn-primary">Book this fare →</button>
          <a href="tel:+61480782608" class="ffc-btn ffc-btn-ghost">Or call 0480 782 608</a>
        </div>
        <p class="ffc-fine">Fares are locked in writing. SMS verification required to confirm. A$10 deposit on the next screen.</p>
      </form>
    `;
    return host;
  }

  function activate(host, locations) {
    const form = host.querySelector(".ffc-form");
    const fareEl = host.querySelector('[data-role="fare"]');
    const detailEl = host.querySelector('[data-role="detail"]');
    const errEl = host.querySelector('[data-role="error"]');
    const regionalEl = host.querySelector('[data-role="regional-notice"]');

    // Default pickup time = 2 hours from now, rounded to next 15
    const dt = new Date(Date.now() + 2 * 3600 * 1000);
    dt.setMinutes(Math.ceil(dt.getMinutes() / 15) * 15, 0, 0);
    const pad = n => String(n).padStart(2, "0");
    form.elements.pickup_at.value =
      `${dt.getFullYear()}-${pad(dt.getMonth()+1)}-${pad(dt.getDate())}T${pad(dt.getHours())}:${pad(dt.getMinutes())}`;

    function lookupRoute() {
      const p = form.elements.pickup.value;
      const d = form.elements.dropoff.value;
      if (!p || !d) return null;
      const route = locations.fares[p] && locations.fares[p][d];
      const dest  = locations.destinations.find(x => x.slug === d);
      if (!route || !dest) return null;
      return { route, dest, suburb: locations.suburbs.find(x => x.slug === p) };
    }

    // Second-pickup toggle: show/hide the address row
    const secondToggle = form.querySelector('[data-role="second-toggle"]');
    const secondRow    = host.querySelector('[data-role="second-row"]');
    if (secondToggle && secondRow) {
      secondToggle.addEventListener("change", () => {
        secondRow.hidden = !secondToggle.checked;
        if (!secondToggle.checked) {
          form.elements.second_pickup_address.value = "";
        }
      });
    }

    function update() {
      errEl.hidden = true;
      const r = lookupRoute();
      if (!r) {
        fareEl.textContent = "—";
        detailEl.textContent = "Choose your pickup and drop-off";
        regionalEl.hidden = true;
        return;
      }
      let pax = parseInt(form.elements.pax.value, 10) || 1;
      let vClass = form.elements.vehicle_class.value;
      // Auto-bump to maxi for 5+ pax with sedan
      if (pax >= 5 && vClass === "sedan") {
        vClass = "maxi";
      }
      const fare = computeFare({
        km: r.route.km,
        minutes: r.route.min,
        access_fee: r.dest.tolls,
        route_toll: r.route.toll_aud || 0,
        airport: r.dest.airport_surcharge,
        vehicle_class: vClass,
        late_night: isLateNightSydney(form.elements.pickup_at.value),
        meet_greet:    form.elements.meet_greet.checked,
        baby_capsule:  form.elements.baby_capsule.checked,
        booster_seat:  form.elements.booster_seat.checked,
        second_pickup: form.elements.second_pickup.checked,
      });
      fareEl.textContent = fare;
      const xtras = [];
      if (form.elements.meet_greet.checked)    xtras.push("meet & greet");
      if (form.elements.second_pickup.checked) xtras.push("2nd pickup");
      if (form.elements.baby_capsule.checked)  xtras.push("baby capsule");
      if (form.elements.booster_seat.checked)  xtras.push("booster seat");
      const xtraTxt = xtras.length ? " · incl " + xtras.join(", ") : "";
      detailEl.textContent =
        `${r.suburb ? r.suburb.name : r.route.km+"km"} → ${r.dest.short} · ${r.route.km}km · ${r.route.min} min${xtraTxt}`;
      regionalEl.hidden = !isRegional(r.route.km);
    }

    // Honeypot guard on submit
    form.addEventListener("submit", e => {
      e.preventDefault();
      if (form.elements.company && form.elements.company.value) {
        errEl.textContent = "Form blocked.";
        errEl.hidden = false;
        return;
      }
      const r = lookupRoute();
      if (!r) {
        errEl.textContent = "Please choose a pickup and a drop-off.";
        errEl.hidden = false;
        return;
      }
      const pickup_at = form.elements.pickup_at.value;
      if (!pickup_at) {
        errEl.textContent = "Please choose your pickup date and time.";
        errEl.hidden = false;
        return;
      }
      const past = new Date(pickup_at).getTime() < Date.now();
      if (past) {
        errEl.textContent = "Pickup time must be in the future.";
        errEl.hidden = false;
        return;
      }
      // Address required — protect against fare-zone gaming.
      const pickupAddr = (form.elements.pickup_address.value || "").trim();
      if (pickupAddr.length < 6) {
        errEl.textContent = "Pickup street address is required so the driver can find you.";
        errEl.hidden = false;
        form.elements.pickup_address.focus();
        return;
      }
      // If second pickup toggled, that address is also required.
      if (form.elements.second_pickup.checked &&
          (form.elements.second_pickup_address.value || "").trim().length < 6) {
        errEl.textContent = "Please enter the second pickup address.";
        errEl.hidden = false;
        form.elements.second_pickup_address.focus();
        return;
      }
      // Send to /quote.html with pre-filled params; the canonical server flow
      // (POST /api/quote.php → /book.html) still owns the durable record.
      const params = new URLSearchParams({
        pickup:                 form.elements.pickup.value,
        dropoff:                form.elements.dropoff.value,
        pickup_address:         pickupAddr,
        dropoff_address:       (form.elements.dropoff_address.value || "").trim(),
        pickup_at:              form.elements.pickup_at.value,
        pax:                    form.elements.pax.value,
        bags:                   form.elements.bags.value,
        vehicle_class:          form.elements.vehicle_class.value,
        meet_greet:             form.elements.meet_greet.checked ? "1" : "",
        baby_capsule:           form.elements.baby_capsule.checked ? "1" : "",
        booster_seat:           form.elements.booster_seat.checked ? "1" : "",
        second_pickup:          form.elements.second_pickup.checked ? "1" : "",
        second_pickup_address: (form.elements.second_pickup_address.value || "").trim(),
      });
      window.location.href = "/quote.html?" + params.toString();
    });

    // Live recompute on every change
    ["change", "input"].forEach(ev =>
      form.addEventListener(ev, update)
    );
    update();
  }

  function init() {
    const hosts = document.querySelectorAll("[data-fare-calc]");
    if (!hosts.length) return;
    loadLocations()
      .then(locs => {
        hosts.forEach(host => {
          try {
            buildWidget(host, locs);
            activate(host, locs);
          } catch (e) {
            console.error("[fare-calc] init failed for", host, e);
            host.innerHTML = '<div class="ffc-failed">Calculator unavailable — call 0480 782 608 to book.</div>';
          }
        });
      })
      .catch(err => {
        console.error("[fare-calc] could not load locations:", err);
        hosts.forEach(host => {
          host.innerHTML = '<div class="ffc-failed">Calculator unavailable — call 0480 782 608 to book.</div>';
        });
      });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", init);
  } else {
    init();
  }
})();
