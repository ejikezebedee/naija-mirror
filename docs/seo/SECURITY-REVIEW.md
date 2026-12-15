# SEO programme: security and privacy review (phase 14)

Date: 2026-12-14. Scope: PRs 65 to 71.

- **Method:** each PR was reviewed by its author, with tests for each control, and then by the coordinating session's independent AI review workflow, a **static** review that read the diffs. Its findings were fixed in follow-up commits on the same branches, each with a test. There are no GitHub review approvals.
- **Not done:** penetration test, dynamic scan, or review by a person. Another AI model's review is not independent human verification.

## 1. Outbound requests and SSRF

| Component | Control | Test |
|---|---|---|
| `seo:*` checks (`SiteChecker`, PR 68) | Every page is rendered by the app's own HTTP kernel (`Request::create`); **no network request is made**. Outside links are classified by host and counted, never fetched. It follows one redirect hop, and only to this site. XML is parsed with `LIBXML_NONET`. | `SeoAuditCommandTest`: `Http::assertNothingSent()` |
| PageSpeed (`PageSpeedClient`, PR 69) | Only `https` pages on the `APP_URL` host, with no user, password or port; anything else is refused before a request. Timeouts of 90 s (10 s to connect); at most 6 requests a minute; at most 6 pages a run. | `GoogleSeoDataTest` |
| Search Console sync (PR 69) | Fixed Google endpoints only, through the existing OAuth client. | `GoogleSeoDataTest` (simulation) |

## 2. Secrets

- The PageSpeed key is stored with the `encrypted:array` cast in `integrations`. It is sent only in the `X-Goog-Api-Key` header, never in an address.
- The key is never shown again, and the audit log records only "saved (not recorded)".
- A refused key is not flashed back into the session; this was a review finding, now fixed and tested.
- Error messages print only the HTTP status.
- Google OAuth tokens: unchanged, encrypted as before.

## 3. Authorization and audit

| Route | Permission | Audit event |
|---|---|---|
| `/admin/seo`, `/admin/seo/reports`, downloads, run | `seo.manage` (existing) | `seo.report.exported`, `seo.audit.queued` |
| PageSpeed key save and remove, sync buttons | `integrations.manage` (owner only) | integration events |
| Analytics pages and export | `analytics.view` (existing) | unchanged |

No new permission was needed, so `Role::PERMISSIONS` is unchanged. Tests check that an author is refused the SEO centre, and that an editor and an administrator are refused the PageSpeed key.

Other controls:

- **Report files** (PR 70): only names in the exact pattern `seo:audit` writes can be opened. `../`, other names and other extensions all give 404. Tested.
- **CSV exports** (PRs 69 and 70) are formula-safe: cells starting with `= + - @`, a tab or a carriage return get a leading quote. Tested.
- **"Run checks now"** is queued, never run inside the web request. It is limited to once every 15 minutes for the whole site, and the route is throttled.

## 4. Owner rules checked as security properties

- **MV-10 (no movement website address ever visible).**
  - `MovementUrlGuard` filters every URL in structured data (PR 66).
  - `seo:check-links` reports a link to a movement site by the page it is on.
  - Every address in a report passes one filter, including own-site addresses carrying a movement domain in their query. Such an address is printed as "[movement website address withheld]".
  - Tests in PRs 66 and 68 assert the address never appears.
- **Automatic publishing never held.** The editor search checks are advice only and change nothing (PR 67 test).
- **No invented people or data.** No author, review, rating or metric is created. Empty pages stay noindex (PRs 65 and 71).
- **No reader tracking added.** Checked pages are not counted as readings: the story-view counter is paused during checks (PR 68, a review finding, fixed and tested).

## 5. Independent review findings and fixes

| Severity | Finding (PR) | Fix |
|---|---|---|
| High | Audit renders counted as human story views (68) | No-op counter during the run, bot user agent; test with the page cache on |
| Medium | Redirect, canonical, image and sitemap findings could print an outside or movement address (68) | One `printable()` filter on every address |
| Medium | All page bodies held in memory (68) | Bodies are not kept after parsing |
| Low | A locked run under `--fail-on` returned success (68) | Exit code 3 |
| Low | `X-Robots-Tag` header ignored (68) | Read |
| Low | Refused API key flashed into the session (69) | Validator without flash |
| Low | Long search words truncated before hashing (69) | Full words hashed |
| Low | Device and country cells not formula-safe (69) | `csvSafe` |
| Medium | A control character in an address could be carried into a redirect (65) | Refused with 400 in both redirect middlewares |
| Medium | Two 301 hops for `/index.php/x/` and for an old address with a trailing slash (65) | One hop, after the trusted-host check |
| Medium | Checked pages counted as redirect hits; missing uploaded files not found (68) | Hits skipped during checks; files looked up on disk |
| Medium | A queued "Run checks now" could be killed at 60 s, leaving the lock held for an hour (70) | Own job with a 280 s limit; lock freed on failure, 30-minute expiry; atomic rate limit |
| Medium | Stories kept out of Google named in a listing's story list (66) | Left out, positions without gaps |
| Medium | The movement-site list read on every page view (66) | Cached per content version, indexed column |
| Medium | A PageSpeed refusal was silent; OAuth app in Testing would expire weekly (69) | Error shown on Integrations (Google's text never stored); setup steps corrected |
| Medium | State pages open to Google with fewer than three indexable stories (71) | Same count as the sitemap |
| Low | Title advice and search preview disagreed; acronyms flagged as shouting (67) | One shared limit; acronyms ignored |

## 6. Not covered

- **Staff profile links** accept any https address. Structured data filters them (PR 66), but the author page itself does not; this is an MV-10 follow-up for the session handling MV-10.
- **HSTS** and **security.txt** are owner decisions (SEO-018, SEO-019).
- The local tests run on native Windows **without a sandbox**. CI runs on GitHub's Linux runners.
