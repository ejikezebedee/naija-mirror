# Lab measurements (front end)

These scripts measure page weight and loading on a **local copy of the site with made-up stories**.
The numbers are **lab numbers, not field data**: they come from one computer with a simulated slow phone
connection, not from real readers. No Chrome UX Report or Search Console data was used (none is connected).

## What is measured

`lab.js` opens each page in Chromium (Playwright) as a mid-range phone:

- viewport 390 x 844, device pixel ratio 3, phone user agent;
- CPU slowed 4x, network 1.6 Mbit/s down, 750 kbit/s up, 150 ms round trip (Chrome DevTools throttling);
- **cold**: a new browser context, empty cache, 3 runs; **warm**: the same page again with the cache from the
  cold run, 3 runs;
- for each page the **median of the 3 runs** is reported: requests, kilobytes transferred, Largest Contentful
  Paint (LCP) and its element, layout shift (CLS), time to first byte, and the `Cache-Control` and `Set-Cookie`
  headers of the HTML.

Pages (override with `LAB_PAGES=/a,/b`): home `/`, article `/news/lab-nigeria-2`, opinion `/news/lab-opinion-1`,
section `/sections/world`, author `/authors/ada-okafor`, search `/search?q=budget`, podcast `/podcast`.

`shots.js` takes first-screen screenshots of the home page and an article at 320, 390, 768 and 1280 px wide, in
light and dark mode. `axe.js` runs axe-core (WCAG 2.0/2.1/2.2 A and AA rules) on eight core pages at the same
four widths in both modes and fails on any serious or critical issue.

## How to run

```sh
# 1. a local SQLite database with the lab stories (refuses any other database)
php artisan migrate:fresh --seed --force && php artisan storage:link && php tests/perf/lab-seed.php
# 2. a local server that serves static files with the same cache headers as production
php -S 127.0.0.1:8030 -t public tests/perf/router.php
# 3. measurements (Playwright and axe-core come from tests/e2e/node_modules)
node tests/perf/lab.js    http://127.0.0.1:8030 docs/perf/lab-after.json
node tests/perf/shots.js  http://127.0.0.1:8030 docs/perf/screenshots/after
node tests/perf/axe.js    http://127.0.0.1:8030
```

## The shop

```sh
php artisan migrate:fresh --seed --force && php artisan db:seed --class=E2eShopSeeder --force   # made-up products, local only
LAB_PAGES=/shop,/shop/example-front-and-back-shirt node tests/perf/lab.js http://127.0.0.1:8030 out.json
LAB_CART=/shop/example-front-and-back-shirt LAB_PAGES=/cart node tests/perf/lab.js http://127.0.0.1:8030 out.json
node tests/perf/interactions.js http://127.0.0.1:8030 out.json   # how fast a tap is answered
```

`E2E_CHANNEL=msedge` uses an installed browser; `NODE_PATH` may point to another `node_modules`. Results: `docs/perf/SHOP.md`.

## Limits

- The lab photos are generated pictures; real news photos are 2-3 times heavier, so real savings on image bytes
  are larger than the lab shows. `docs/perf/live-before.json` is a read-only reference run of the same script
  against the live site (3 runs per page, no load testing).
- PHP's built-in server is single-threaded and slower than the production nginx/PHP-FPM, so time to first
  byte is not comparable with production.
- Lab LCP on a throttled connection depends mostly on bytes and request order. It is a guide for comparing
  before and after, not a promise about Core Web Vitals in the field.
