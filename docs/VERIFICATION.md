# Verification log

All results below were produced on 2026-11-30 on a Windows 11 developer machine (PHP 8.3.33 ZTS, Composer 2.11.3, Node 22.23.2). Nothing was run on a server; CI has not run because the repository has no remote yet. Raw outputs were kept outside the repository in `../.evidence/`.

## Baseline of the original archive (commit 34e3120, unmodified)
| Check | Result |
|---|---|
| `composer install` | Resolved Laravel 13.44.1, PHPUnit 12.5.45 |
| `composer validate --strict` | Valid (warning: no licence) |
| `composer audit` | No advisories |
| `vendor/bin/phpunit` | **7 errors / 7 tests** — `Class "Mockery" not found` (missing dev dependency) |
| `php artisan route:list` | 30 routes |
| `php artisan view:cache` | Compiled |
| `migrate --seed` (SQLite) | OK |
| Browser crawl | All public/admin pages responded; defects: 404s without security headers, empty 200 for out-of-range pages |

## Final state — PHPUnit/migrations re-run on commit 20be0bf (clean tree); Larastan, audit and E2E on c413a6b, 2026-11-30
(Later commits change documentation only.)

| Check | Command | Result |
|---|---|---|
| Unit/feature tests, SQLite | `vendor/bin/phpunit` | 112 tests, 581 assertions: 111 passed, 1 skipped (MySQL-only FULLTEXT test) |
| Unit/feature tests, MariaDB 13.0.2 | `vendor/bin/phpunit -c phpunit.mariadb.xml` | 112 passed, 583 assertions |
| Static analysis | `vendor/bin/phpstan analyse` (Larastan level 5) | No errors beyond baseline (78 typing entries) |
| Dependencies | `composer audit` / `composer validate --strict` | No advisories / valid |
| Migrations round-trip | `migrate:fresh --seed` → `migrate:rollback --step=9` → `migrate` | OK on SQLite and MariaDB 13.0.2 |
| Caches | `view:cache`, `route:cache`, `config:cache` | OK (125 routes, no closures) |
| Browser E2E (Edge, desktop + mobile) | `npx playwright test` in `tests/e2e` | 29 passed, 1 skipped (keyboard test is desktop-only) |
| Accessibility (automated) | axe-core WCAG 2.0–2.2 A/AA rules | 0 violations on 8 public pages (light) and homepage (dark). Automated rules only — not a full WCAG audit. |
| Manual browser journey | login → MFA enrolment with real TOTP → dashboard → composer preview (XSS escaped) → admin crawl (36 pages) | All 200 (one intended 301) |
| Query counts (warm cache) | scratch script | home 0, politics 8, article 11, search 5, sitemap/feed 0 |
| Independent review | read-only reviewer agent (NM-REV-1) + automated commit reviews | 4 medium + 6 low findings, all fixed except one noted in docs/SECURITY.md; regression tests in `tests/Feature/ReviewFindingsTest.php` |

## GitHub Actions CI (first run, 2026-11-30)
Run 46422438852 on branch `upgrade/production-foundation` (commit e1fdc9b): **all 5 jobs passed** — PHP 8.3 and 8.4 × SQLite and MariaDB 11.4 (tests, Larastan, composer audit, migration rollback round-trip, view/route/config caching) and Playwright + axe in Chromium. The run on `main` (the unmodified original archive) failed as expected: the original code lacks Mockery. Annotation: `actions/checkout@v4` / `setup-node@v4` target the deprecated Node 20 runtime; upgrade and pin by SHA before production.

## Simulations (not real integrations)
- Google Search Console and GA4 ingestion: tested with `Http::fake` responses shaped like the documented APIs. **No real Google account was contacted.**
- Mail: `Mail::fake` and the `log` transport. **No email was sent.**
- ClamAV: only the "scanner not configured" branch was exercised.

## Not verified
Concurrency of the politics row locks under real parallel requests (the locking is in place; PHPUnit runs requests sequentially). Any deployed environment; TLS/HSTS; Redis cache/session/queue drivers; real Core Web Vitals; screen-reader testing; Google Rich Results test; backup restore drill.
