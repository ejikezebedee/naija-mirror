# Footer pages — implementation report

Specification: the owner's handover "THE NAIJA MIRROR — Footer Pages and Public Information" (30 November 2026). Branch `feature/footer-pages`. **Not deployed.**

## What each footer item does now

| Footer label | URL | Behaviour | Status |
|---|---|---|---|
| About | `/about` | Owner's text, editable in Publisher settings, "Last updated" date | Done |
| Editorial policy | `/editorial-policy` | Owner's text, editable, dated | Done |
| Corrections | `/corrections` | Owner's policy text + public corrections log + "Report an error" button (contact form, Corrections category) | Done |
| Contact | `/contact` | Spec text + working form → newsroom inbox; published contact addresses appear once set in settings | Done |
| Privacy | `/privacy` | Notice written from an audit of the deployed system; controller block from settings | **Publisher identity missing** (see below) |
| Political database | `/politics/data` (alias `/political-database`) | Existing verified-records database; disclaimer; truthful empty state | Done (no records yet) |
| RSS | `/feed.xml` (alias `/rss.xml`) | Valid RSS 2.0, every public story (also those marked "don't show in Google"; only `/feed-index.xml`, the feed for search engines, is limited to indexable stories), 30 items, ETag/304 (the hash changes when an item is removed), autodiscovery in `<head>` | Done |
| Cookie settings | `/cookies` (alias `/cookie-settings`) | Real inventory; no switches because no optional technology is in use; analytics choice appears only if GA4 is configured | Done |

Existing routes were kept; the spec's suggested paths are permanent redirects to them.

## How it is built (reuse, not duplication)

- Page texts stay in the existing `settings` store and the existing safe Markdown renderer (raw HTML escaped). The standard texts live in `resources/content/pages/*.md`; migration `2026_12_03_000100_footer_pages` copies them only into settings that are empty. Production had all four empty (checked 2026-11-30, values not read).
- `Setting::put()` now records the previous value in `setting_revisions`; Publisher settings shows "Last changed … · History", and `/admin/settings/history/{key}` lists earlier versions (owner and administrator only). Changes were already in the audit log (`settings.updated`).
- Contact enquiries: table `enquiries`, public `POST /contact` (`throttle:contact`: 3/min and 10/h per IP; honeypot; server validation; email required only for advertising and privacy requests), inbox at `/admin/enquiries` with status, internal note and audit event `enquiry.updated`. Nothing is emailed: production has no mail provider. The IP address is not stored, only the same daily-rotating keyed hash the comments use.
- Retention jobs in `routes/console.php`, run by the existing scheduler container: `enquiries:prune` (03:15 UTC) and `newsletter:prune-pending` (03:20 UTC). The periods are in `config/site.php` and stated in the privacy notice; change both together.
- Consent: the existing consent manager in `public/assets/site.js` now also serves the Cookie settings page and handles withdrawal. Without a GA4 ID there is no banner and nothing optional loads (checked by a browser test that records every network request).
- Retractions: new correction type, shown as a dated notice above the headline.

## Facts behind the privacy notice (audited 2026-11-30)

| Claim | Evidence |
|---|---|
| Access logs with IP, time, path, status, bytes, referrer, user agent; size-limited and overwritten | Nginx log format in the app container; Docker `json-file` with `max-size 10m`, `max-file 3`; the Traefik proxy has no access log configured |
| Session and XSRF cookies, 2 hours | `Set-Cookie` headers on production; `config/session.php` lifetime 120 |
| Theme in browser storage only | `public/assets/theme.js` (`mirror-theme`) |
| Reading statistics stored without personal data | `article_views` holds article, day, views, bot views only |
| No third-party fonts/scripts | Production CSP `default-src 'self'`, only `frame-src` YouTube nocookie |
| YouTube only after Play | `App\Support\YouTube` placeholder + `site.js` facade |
| Cloudflare DNS only, not in the request path | Cloudflare records are DNS-only (proxy off) |
| Staff access needs two-step verification and is audited | `mfa` middleware on admin routes; hash-chained audit log |

## Tests (results tied to the commit in the pull request)

| Check | Result |
|---|---|
| PHPUnit, SQLite | 138 tests: 137 passed, 1 skipped (pre-existing MySQL-only test) |
| PHPUnit, MariaDB 13.0.2 (local) | 138 passed |
| Larastan level 5 | No errors, no new baseline entries |
| Migrations | Up/down/up on SQLite and MariaDB 13.0.2 |
| Playwright + axe (Edge, desktop and mobile) | 43 passed, 1 skipped (pre-existing desktop-only keyboard test), against the local server |
| `composer audit` | No advisories |

Automated accessibility rules are not a full WCAG audit; no manual screen-reader pass was done.

## Rollback

`php artisan migrate:rollback --step=1` drops `enquiries` and `setting_revisions` (enquiries are lost: export them first if any matter) and removes the standard texts only if nobody edited them. Then deploy the previous image tag with the release script.

## Needs the owner (not invented, not published as placeholders)

1. **Publisher legal name and postal address** (Publisher settings). Until then the privacy notice says the details "will be added here" — a privacy notice without the controller's identity is incomplete.
2. **Privacy contact email** (new setting) and any other public contact addresses. The form works without them.
3. **Where the publisher is established** and whether a German Impressum / responsible-editor notice (DDG, MStV) or another jurisdiction's publisher information is required, and the competent supervisory authority. A lawyer should review the four policy texts; a template is not proof of compliance.
4. **Hosting location**: the data-centre country of the Hostinger server (hPanel shows it), to add to the "Service providers" section.
5. **Mail provider**: production runs `MAIL_MAILER=log`, so newsletter confirmation emails are **not sent** today, although the footer offers the newsletter. Choose a provider (then add it to the privacy notice), or ask for the sign-up form to be hidden until then.
6. **Political database scope**: filters by state, constituency or election year need new fields (terms, constituencies); not added because there are no records yet. Say if you want them before records are entered.
