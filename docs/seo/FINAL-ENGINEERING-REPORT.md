# SEO programme: final engineering report

Programme: "Enterprise SEO, Editorial Authority & Organic Growth Engineering Programme" (owner's PDF), phases 1 to 15. Report date: 2026-12-14. Live site at the time of writing (2026-12-15): image `sha-5de0754b46ba` (PR 64), rollback `sha-a2435bc4b0b2` (PR 82), per `docs/ENGINEERING-REGISTER.md` on main. PR 73 (sitemap shards capped at 50,000 addresses; About and Editorial policy left out of the sitemap while their text is empty) was merged into main on 2026-12-14. On 2026-12-15 main (at `5de0754`, with PRs 76, 77, 78, 79, 82 and 64 merged and released) was merged into every SEO branch again, keeping the rules of those PRs (sponsored stories carry no journalist byline, are kept off author pages and the pages sitemap, and their paid links stay `rel=sponsored`; MV-10's unlinked sources and profile links). The live and rollback tags change with each release: read them from the deploy log. **None of the work below is deployed.** All of it is in pull requests waiting for the coordinating session to merge and release. Review: each PR was checked by its author and then by the coordinating session's independent AI review workflow, whose findings were fixed in follow-up commits on the same branches. There are no GitHub review approvals and no review by a person.

Each measurement below says how it was obtained. "Not measured" means exactly that.

## 1. Executive summary (plain English)

The site already did most of the important search work well: fast pages, clean addresses, news sitemaps, story markup and honest bylines. The audit found 21 issues. None were severe for readers. The worst was an owner-input gap: who owns and funds the site is not published.

Seven pull requests fix or build most of what could be done without the owner. Not done: SEO-010 (manifest MIME type, a server change), SEO-015 (a separate social headline) and SEO-020 (one image shape for every use); see section 12. The pull requests deliver:

- one robots rule for every indexable page, empty pages kept out of Google, and a single address per page;
- structured data on every page type;
- search advice for editors, which never holds an automatic story;
- daily read-only site checks, with a report centre in the admin;
- Google Search Console and PageSpeed data, built but switched off until the owner connects them;
- pages for Nigeria's 36 states and the FCT, kept out of Google until they have real stories.

**Verdict: CONDITIONALLY READY** (section 16). The code is AI-reviewed (see above), tested and green in CI. It still has to be merged in order, tested together and checked live after release.

## 2. Original baseline findings

Full details: `docs/seo/BASELINE-AUDIT.md`, the register `docs/seo/issues.json` and the evidence in `docs/seo/evidence/` (all three land with PR 65). Method: a read-only crawl of the live site (318 pages, plus 400 further internal links checked), local Playwright lab loads (median of 3 runs on a throttled phone profile), and Google's documentation as read on 2026-12-14.

What already worked:

- HTTPS;
- canonical tags;
- the sitemap index and news sitemap;
- NewsArticle markup with BreadcrumbList;
- Organization and author markup;
- RSS;
- 404 and 410 handling;
- redirects with cycle detection;
- noindex on search and on stories hidden from Google;
- MV-10 handling (movement websites are never shown to readers);
- fast lab loads (section 7).

## 3. Defects discovered and 4. root causes

| ID | Severity | Defect | Root cause |
|---|---|---|---|
| SEO-001 | medium | 42 indexable pages did not allow large image previews | each template wrote its own robots value |
| SEO-002 | medium | Empty accountability and data pages were open to Google (two were also in the sitemap) | there was no empty-state rule |
| SEO-003 | low | `/news/x/` answered 200, giving a second address | the router ignores the slash, and nginx had no rewrite |
| SEO-004 | low | No feed per section | not built |
| SEO-005 | medium | 28% of stories have no photo | the newsroom publishes without a photo when no licensed one exists (correct), and there is no backfill |
| SEO-006 | medium | 23 lead photos are narrower than 1,200 px | small originals; nothing is upscaled (correct) |
| SEO-007 | low | 51 indexable pages had no structured data | only stories, home, authors and hubs had builders |
| SEO-008 | low | `sameAs` was not filtered for movement sites (none emitted) | values were copied as typed |
| SEO-010 | low | The web manifest is served with the wrong MIME type | the nginx MIME map |
| SEO-012 | medium | No repeatable SEO automation | only an on-demand admin page existed |
| SEO-013 | medium | The SEO admin had no history, filters or export | the page renders once per request |
| SEO-014 | low | Editors had no search preview or per-story warnings | only counters existed |
| SEO-015 | low | No separate social headline | not built |
| SEO-016 | medium | No Search Console detail, PageSpeed or CrUX data | not built |
| SEO-017 | high | Ownership, funding, editorial board, staff profiles and postal contact are not published | owner input is missing |
| SEO-018 | low | No HSTS header | an owner switch that is off |
| SEO-019 | info | No `security.txt` | needs a security contact |
| SEO-020 | low | One image aspect ratio | no focal-point cropping |
| SEO-021 | info | 103 internal links beyond the crawl cap were unchecked | the crawl cap |

SEO-009 (`/search` is blocked in robots.txt) and SEO-011 (`/?page=2` shows the home page) are deliberate and correct.

## 5. Implemented corrections and 6. new capabilities

| PR | Branch | Head | What it does | Issues | CI |
|---|---|---|---|---|---|
| 65 | `claude/seo-indexing-directives` | `154726a9` | One robots value (`max-image-preview:large`) for every indexable page; empty pages noindex and out of the sitemap; trailing-slash 301; feed per section; baseline audit and crawler | 001–004 | 10/10 green |
| 66 | `claude/seo-structured-data` | `911934d0` | WebPage, CollectionPage, PodcastSeries and BreadcrumbList on every page type; `MovementUrlGuard` on every structured-data URL | 007, 008 | 10/10 green |
| 67 | `claude/seo-editor-panel` | `39190e41` | Search result preview and "Search checks" in the editor (Must fix / Recommendation / Note); advice only, never holds an automatic story | 014 | 10/10 green |
| 68 | `claude/seo-automation` | `c3955f2c` | `seo:audit` and seven `seo:*` checks, rendered inside the app (no network), daily at 05:10, JSON and Markdown reports; competitor analysis | 012, 021 | 10/10 green |
| 69 | `claude/seo-google-data` | `36baf723` | Search Console by query, device and country; sitemap status; PageSpeed readings (field and lab kept apart). Built, off until the owner acts | 016 | 10/10 green |
| 70 | `claude/seo-centre` | `0d54a61c` | Admin → SEO reports: history, filters, CSV/JSON/Markdown downloads, queued "Run checks now" (stacked on 68) | 013 | 10/10 green |
| 71 | `claude/seo-nigerian-states` | `526c681f` | The 36 states and the FCT on the existing topics, noindex until 3 stories allowed in Google (the sitemap's count) | phase 8 | 10/10 green |
| 75 | `claude/seo-discover-images` | `3f817979` | Follow-up for the owner's new brief: accurate "last changed" dates (sitemap, index, `article:modified_time`), approved photos in a story's text in the image sitemap, "Google Discover readiness" on the SEO page | Discover, image SEO, dashboard | 10/10 green |

Phase by phase: `docs/seo/IMPLEMENTATION-PLAN.md`. Machine-readable progress record: `docs/seo/PROGRESS.json`.

## 7. Before-and-after measurements

- **Before (measured 2026-12-14):** lab loads of the live site with `tests/perf/lab.js` (local Playwright, not Google's PageSpeed, whose keyless quota was exhausted): a 390x844 phone, CPU 4x slower, 1.6 Mbit/s down, 150 ms round trip, median of 3 runs per page. Largest paint: home 1.6 s, story 1.0 s, section 0.8 s, author 1.2 s, country 1.0 s. Layout shift 0 everywhere. Median server response 0.19 s. Details: `docs/seo/PERFORMANCE-REPORT.md`.
- **After: not measured.** Nothing is deployed. The changes add a little JSON-LD per page and no scripts or images. Re-measure after release with the same tool (`tests/perf/lab.js`, same profile) and with `seo:pagespeed` once the owner saves a key.
- **Field (real-visitor) data: not available.** It needs either the owner's PageSpeed key or Search Console, and enough Chrome traffic for CrUX to report.
- **Search results (clicks, impressions, positions): not measured.** Search Console is not connected (owner action). No ranking claim is made.

## 8. Automated test results

Details: `docs/seo/TEST-EVIDENCE.md`.

- Each PR adds feature tests: 14 + 9 + 8 + 14 + 10 + 8 + 8 = 71 new tests (counts on the final heads, after the review fixes), plus 5 in PR 75: 76 in all.
- Local full suite on each PR's final head (after main was merged in on 2026-12-15): 997 to 1,014 tests (per PR in `TEST-EVIDENCE.md`). The only failure is the known `PodcastTest` getid3 error, which happens only on this machine and passes in CI.
- CI (SQLite, MariaDB, migration round-trip, Playwright E2E) on the final heads: 10/10 green on every PR (65 to 71 and 75).
- Google tests are **simulation** (`Http::fake`), not a live connection.

## 9. Security verification results

Details: `docs/seo/SECURITY-REVIEW.md`.

- Every PR had a self-review by its author and an independent AI review by the coordinating session (static: it read the diffs). Its findings were fixed in follow-up commits on the same branches, each with tests; examples: checked pages counted as story views (PR 68), a lock left held by a killed run (PR 70), a duplicate redirect hop (PR 65), stories kept out of Google named in a page's story list (PR 66). No review by a person, no GitHub review approvals, no penetration test.
- No network fetch can be aimed elsewhere: `seo:*` renders inside the app, and PageSpeed accepts only this site's own https pages.
- Keys are stored encrypted and never logged.
- Every admin action is behind a role permission and audit-logged.
- MV-10 holds: no movement website address is emitted by any change, tested in PRs 66 and 68.

## 10. Google integration status

| Piece | Status |
|---|---|
| Search Console OAuth (read only) | Built before this programme; **not connected** (owner action) |
| Search Console pages, queries, devices, countries, sitemaps | Built (PR 69); runs daily once connected |
| GA4 | Built before this programme; **not connected** |
| PageSpeed Insights | Built (PR 69); **no key saved** (owner action) |
| Indexing API, any write to Google | Not built, on purpose: Google limits it to job and livestream pages |

Exact owner steps: `docs/seo/GOOGLE-INTEGRATION.md` (PR 69).

## 11. Remaining owner-input requirements

1. **Ownership, funding and legal publisher identity** (SEO-017). Needed for the About page and Organization markup; matters for trust and Google News.
2. **Editorial board and real staff bios**, if the owner wants human bylines. Nothing will be invented.
3. **Official social profiles** for Organization `sameAs`.
4. **Security contact** for `security.txt` (SEO-019).
5. **HSTS** switch decision (SEO-018).
6. **Connect Google** (Search Console, optionally GA4) and **save a PageSpeed key**. Steps are in `GOOGLE-INTEGRATION.md`.
7. **Search Console:** submit `sitemap.xml` and `news-sitemap.xml`, and check whether `/feed.xml` is submitted as a sitemap (PR 62 note).
8. **AI-crawler policy** in robots.txt: only if wanted; nothing is changed today.

## 12. Unresolved risks

- **Combined state untested.** PRs 65 to 71 each pass alone; together they have not been tested yet. A trial merge in the order of section 14 (`git merge-tree`, no files changed) gives these conflicts, and no others:
  - `CHANGELOG.md` at every merge: keep both entries.
  - PR 66 after PR 65, in `coverage/movements`, `listing`, `pages/privacy`, `pages/static` and `podcast` views: keep PR 65's `Robots::for(...)` robots lines and PR 66's `schema` sections.
  - PR 69 after PRs 68 and 70, in `routes/console.php`: keep both sets of schedules (the 05:10 `seo:audit` and PR 69's Google syncs and pruning).
  - Not a text conflict, but to change at merge time: PR 71's states list still writes its robots value by hand and builds its JSON-LD inline, because `Robots::for()` (PR 65) and `SchemaBuilder::collectionPage()` (PR 66) are not on its branch. Switch both once 65 and 66 are on `main`.
  Run the full suite after merging.
- **Rich Results Test not run.** The markup is unit-tested against Google's required fields but has not been validated with Google's own tool. Do it on the live site after release (step 3 of the readiness list).
- **SEO-005 and SEO-006** (missing or small photos) are editorial and stay open.
- **SEO-010** (manifest MIME) needs an nginx change on the server; not done.
- **Staff profile links** (`Admin/AccountController`) still accept any https address. PR 66 keeps movement sites out of the structured data, but the public author page can still show such a link. Reported to the coordinator as an MV-10 follow-up.
- **The daily check's run time** on the production server is estimated, not measured (about one minute for 300 pages).

## 13. Database migration requirements

Two additive migrations: PR 69's `2026_12_14_000300_search_console_detail_and_pagespeed` (three new tables) and PR 66's `2026_12_14_000400_article_sources_movement_site_index` (one index on `article_sources.on_movement_site`). Nothing existing changes. The release script backs up the database before migrating. No other PR changes the database.

## 14. Deployment procedure

Release with the server script, staging first (`docs/infrastructure/README.md`): after the merges reach `main` and the "Laravel checks" and "Production image" workflows pass, run `ssh kvm4 /root/bin/naija-mirror-deploy staging sha-<12>`, check staging, then the same with `production` once the owner authorizes it. The script backs up the database first and stops if that fails, then migrates and smoke-tests. Merge order:

1. 65, 66, 67, 68;
2. 70 (stacked on 68);
3. 69 (migration);
4. 71;
5. this docs PR.

Bring each PR up to date with the new `main` by merging `main` into it (no rebase, no force-push) and wait for CI before merging. Release only after the full suite passes on the merged `main`. Releasing to production needs the owner's authorization, as always.

## 15. Rollback procedure

`docs/seo/ROLLBACK-PLAN.md`. Quickest: run the release script with the previous image tag, taken from `/var/log/naija-mirror-deploy.log` on the server (staging first). Otherwise revert a PR's merge commit and release again. PR 69's tables are ignored by older images; drop them with `migrate:rollback --step=1` only if wanted.

## 16. Production readiness verdict

**CONDITIONALLY READY.** The evidence and the conditions are in `docs/seo/PRODUCTION-READINESS.md`.
