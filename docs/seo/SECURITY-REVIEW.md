# SEO programme: security and privacy review (phase 14)

Date: 2026-12-14. Scope: PRs 65 to 71.

- **Method:** each PR was reviewed by its author, with tests for each control. PRs 68 and 69 also had an independent **static** review by a separate reviewer agent, which read the diffs and ran nothing.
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

## 6. Not covered

- **Staff profile links** accept any https address. Structured data filters them (PR 66), but the author page itself does not; this is an MV-10 follow-up for the session handling MV-10.
- **HSTS** and **security.txt** are owner decisions (SEO-018, SEO-019).
- The local tests run on native Windows **without a sandbox**. CI runs on GitHub's Linux runners.
