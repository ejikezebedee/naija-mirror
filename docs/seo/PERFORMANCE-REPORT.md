# SEO programme: performance report (phase 11)

## Targets (Google's "good" thresholds, at the 75th percentile of real visits)

- Largest Contentful Paint (LCP): 2.5 s or less.
- Interaction to Next Paint (INP): 200 ms or less.
- Cumulative Layout Shift (CLS): 0.1 or less.

These are targets, not results.

## Measured before the programme (2026-12-14)

**Lab** means simulated loads, not real visitors. Tool: `tests/perf/lab.js` (local Playwright, Chromium) against the live site, emulating a mid-range phone: 390x844 viewport, CPU 4x slower, 1.6 Mbit/s down and 750 kbit/s up, 150 ms round trip. Each figure is the median of 3 runs: cold (empty cache, new browser context) and warm (reload in the same context). Raw data: `docs/seo/evidence/baseline-lab-live-2026-12-14.json`, which lands with PR 65.

Google's PageSpeed API was not used: its keyless daily quota was exhausted, and a key is an owner action.

| Page | LCP cold | LCP warm | CLS | Server response (TTFB) | Transfer | Requests |
|---|---|---|---|---|---|---|
| Home `/` | 1.61 s | 0.62 s | 0 | 269 ms | 211 KB | 14 |
| Story | 1.02 s | 0.75 s | 0 | 233 ms | 83 KB | 9 |
| Section (`/sections/business`) | 0.84 s | 0.75 s | 0 | 260 ms | 123 KB | 9 |
| Author (newsroom profile) | 1.18 s | 0.57 s | 0 | 284 ms | 61 KB | 9 |
| Country (`/countries/kenya`) | 0.98 s | 0.68 s | 0 | 260 ms | 121 KB | 10 |

The baseline crawl of 318 pages gave a median server response of 0.19 s (p75 0.22 s, max 0.66 s).

In the lab, every page is well inside the LCP and CLS targets. INP cannot be measured in a lab load (it needs real interactions); Total Blocking Time is a lab stand-in and is recorded by `seo:pagespeed` once a key exists.

## Field data (real visitors)

**Not available.** Two routes exist, and both are now built (PR 69); neither is switched on:

- CrUX through the PageSpeed API (needs the owner's key);
- Search Console's Core Web Vitals report (needs the Google connection).

CrUX also needs enough Chrome traffic per page or origin. When it has too little for a page, the stored row says so: "whole site" or "none".

## What the programme changed

- No new scripts, fonts or images.
- Structured data adds a small inline JSON-LD block per page (PR 66).
- The trailing-slash redirect (PR 65) runs before routing and only for paths ending in `/`.
- Daily checks run at 05:10 inside the app container (PR 68). They render about 300 to 600 pages and write nothing to the database. Their run time on the server is estimated at about a minute; it has not been measured yet.

**After measurements: not taken** (nothing is deployed). To compare like with like after release:

1. Re-run `tests/perf/lab.js` against the same five pages, with the same profile.
2. Once a key is saved, read the weekly `seo:pagespeed` rows on Admin → Analytics, where field and lab numbers are shown in separate columns.

## Earlier performance work

`docs/perf/` holds the site's earlier lab and accessibility measurements, before and after the 2026-11 performance pass. They are separate from this programme.
