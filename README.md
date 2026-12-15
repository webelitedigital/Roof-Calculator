# Roofing Calculator (WordPress plugin)

An instant roof replacement estimate tool for the Imperia Roofing & Exteriors website.

**Visitor flow:** address → confirm the roof on a satellite map (or enter the home size) → name, phone, email (+ consent) → price range.
The price is calculated on the server and shown **only after** the contact details are submitted.

**Cost:** free. The default provider uses no API keys or paid services. A Google Solar API provider is optional.

---

## 1. Install

1. WordPress Admin → **Plugins → Add New → Upload Plugin** → choose `roofing-calculator.zip` → **Install** → **Activate**.
2. Go to **Roof Calculator → Settings** and review the defaults (see §3). They are pre-filled with Imperia's phone number, brand colors and free-quote page.
3. Create a page (e.g. "Roof Cost Calculator"). In Elementor, drag in a **Shortcode** widget and enter:

   ```
   [roof_calculator]
   ```

   The block editor also works: add a Shortcode block.

### WP Rocket (important, the site uses it)

If **WP Rocket → File Optimization → Delay JavaScript execution** is on, add these to its exclusions list. Otherwise the calculator won't appear until the visitor scrolls or clicks:

```
/roofing-calculator/assets/js/roof-calculator.js
/roofing-calculator/assets/vendor/leaflet/leaflet.js
RoofCalcConfig
```

Then clear the WP Rocket cache.

---

## 2. How measurement works

### Free provider (default)

| Piece | Service | Cost |
|---|---|---|
| Address suggestions | Photon (OpenStreetMap data) | Free |
| Address lookup | Nominatim (OpenStreetMap) | Free |
| Building outline | OpenFreeMap vector tiles (OpenStreetMap buildings, CDN-cached, ~0.1 s) | Free, commercial use allowed |
| Satellite map | Esri World Imagery tiles via Leaflet (bundled) | Free, see note |

1. The roof outline is loaded automatically from OpenStreetMap building data and highlighted on the satellite map.
2. If the outline is wrong or missing, the homeowner **taps their roof** to select it. They can also switch to **Enter Home Size** (living area, stories, attached garage; no map needed), or trace the roof as a last resort.
   Home size: `footprint = living sq ft ÷ stories (+ 440 sq ft for an attached garage)`
3. The homeowner picks the roof steepness (flat / low / medium / steep / very steep).
4. Server calculation:

   ```
   roof sq ft = footprint sq ft × (1 + overhang %) × 1 / cos(pitch)
   ```

If the homeowner skips the map step, the lead is still captured and marked **"Needs manual measure"**.

### Automatic provider (recommended, 1.4.0)

The homeowner only enters an address. The calculator never asks how steep the roof is.

1. Address search and the satellite map are free (OpenStreetMap). If the type-ahead knows the street but not the house number, the exact house is looked up with Nominatim. Suggestions near **Prefer addresses near** (default: Bay Area) come first.
2. The free building outline finds the house, and the server asks the **Google Solar API** (Building Insights) for that building's roof area, pitch and number of faces.
3. If Google has no data for a home, the free outline is used with the **Assumed pitch** setting. The lead email shows the pitch as ASSUMED so the team can check it.

Setup: create a Google Cloud project with billing, enable **Solar API**, create an API key restricted to the Solar API, paste it as **Server API key**, and choose **Automatic** as the measurement provider. No browser key is needed. Google bills Building Insights calls beyond a monthly free allowance; check Google's current pricing.

### Google Solar provider (optional, all Google)

Set **Measurement provider = Google Solar API** and enter the keys. This gives automatic 3D roof area, pitch and roof faces. It needs a Google Cloud billing account (Maps JavaScript API, Places API (New), Solar API). Google includes free monthly usage and charges beyond it. If the provider is set to Google but no browser key is entered, the plugin falls back to the free provider.

---

## 3. Pricing settings

```
squares   = roof sq ft / 100 × (1 + waste %)
estimate  = squares × (material $/square + tear-off $/square) × pitch multiplier × complexity multiplier
range     = estimate − low %  …  estimate + high %        (never below the minimum job price, rounded to $100)
```

| Setting | Default | Notes |
|---|---|---|
| Roof types | Imperia's 10 roof systems (below) | One per line: `Name|$ per square|pitched, flat or any|page URL|no-tearoff` (last part optional). **The client must confirm their real prices.** |

Default roof types: every system listed on Imperia's Roofing, Residential Roofing and Commercial Roofing pages. Prices are typical US installed prices, because the site lists none. The client should adjust them:

| Roof type | $/square | Preselected for | Links to |
|---|---|---|---|
| Asphalt & Architectural Shingles | 500 | Sloped roofs | /asphalt-architectural-shingles/ |
| Metal Roofing | 1,000 | Sloped roofs | /metal-roofing/ |
| Concrete Tile Roofing | 900 | Sloped roofs | /tile-roofing/ |
| Clay Tile Roofing | 1,300 | Sloped roofs | /tile-roofing/ |
| Composite (Synthetic) Tile Roofing | 850 | Sloped roofs | /tile-roofing/ |
| Slate Roofing | 1,800 | Sloped roofs | /slate-roofing/ |
| Modified Bitumen Roofing | 600 | Flat roofs (2/12 or less) | /modified-bitumen-roofing/ |
| TPO Roofing | 650 | Flat roofs | /tpo/ |
| PVC Roofing | 750 | Flat roofs | /pvc-roofing/ |
| Roof Coating & Sealing | 300, no tear-off | Flat roofs | /roof-coating-sealing/ |

Sites upgrading from 1.0 get this list automatically, unless the client has already edited their list.

Every roof type is always offered and quoted. The "Offered for" column only decides which type is preselected: a flat-roof system when the homeowner picks "Flat or almost flat" (or Google measures 2/12 or less), otherwise a sloped-roof type. The results screen links each type to its page on the site.

| Setting | Default | Notes |
|---|---|---|
| Tear-off per square | 100 | |
| Waste | 12 % | |
| Minimum job | 5,000 | |
| Range | −10 % / +15 % | |
| Pitch multipliers | 1.00 / 1.15 / 1.30 / 1.50 | up to 6/12, 7–9/12, 10–12/12, over 12/12 |
| Overhang allowance | 8 % | Free provider only |
| Service ZIPs | (all) | Optional. Use `941*` to allow a ZIP prefix. |

**Calibrate before launch:** run 3–5 past jobs with known measurements (EagleView or invoices) through the calculator, then adjust the overhang, waste and prices until the ranges match.

---

## 4. Leads

- Stored under **Roof Calculator → Leads**, with name, phone, email, address, roof area, how it was measured, the estimate and the consent record. There's an **Export CSV** button.
- An email goes to the **Notify these emails** addresses. The homeowner gets a copy of the estimate, which can be switched off. Emails are sent through the site's existing WP Mail SMTP setup.
- **CRM webhook (optional):** every lead is POSTed as JSON to the URL you set. That covers GoHighLevel inbound webhooks, Zapier, Make, and others. Fields:
  `lead_id, created_at, first_name, last_name, name, email, phone, address, zip, latitude, longitude, material, measured, roof_area_sqft, roof_faces, roof_pitch, measured_by, estimate_low, estimate_high, all_estimates, consent, consent_text, source_url, admin_url`
- Developers can also hook into `do_action( 'roofcalc_lead_created', $post_id, $lead )`.

## 5. Spam & abuse protection

Honeypot field, per-IP rate limits (30 measurements and 10 leads per hour), and server-side validation. Each measurement creates a one-time token that expires after 2 hours.

---

## 6. Limitations & compliance (please read)

- **Accuracy.** The free provider is only as accurate as the outline and the steepness the homeowner chooses. Plan for ±10–20 %. Present the result as an *estimate*; the disclaimer setting handles this. Final pricing always comes after an inspection.
- **OpenStreetMap coverage.** Building outlines are good in most of the Bay Area but not complete. Tracing covers the gaps.
- **Free services.** Photon and Nominatim (address search) are community-run, with fair-use limits. Building outlines come from OpenFreeMap tiles, which are CDN-cached and fast. If any of these is unavailable, the visitor can still use **Enter Home Size**. Required credits are shown on the map ("© OpenStreetMap contributors").
- **Satellite imagery terms.** The default tiles are Esri World Imagery. Have the client review Esri's terms for commercial use. The tile URL is a setting, so another provider can be swapped in.
- **TCPA consent.** The consent wording is a template. Have the client's legal advisor approve it before launch.

## Files

```
roofing-calculator.php          bootstrap
includes/class-settings.php     admin settings page
includes/class-outline.php      free measurement (outline + pitch)
includes/class-solar.php        Google Solar measurement (optional)
includes/class-pricing.php      price ranges
includes/class-rest.php         /wp-json/roofcalc/v1/measure and /lead
includes/class-leads.php        lead storage, emails, webhook, CSV
includes/class-shortcode.php    [roof_calculator]
assets/js/roof-calculator.js    widget
assets/css/roof-calculator.css  styles (Imperia navy/gold, Roboto Condensed)
assets/vendor/leaflet/          Leaflet 1.9.4 (BSD-2-Clause)
```
