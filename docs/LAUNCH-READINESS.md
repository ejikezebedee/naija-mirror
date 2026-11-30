# Launch readiness — completion report (2026-11-30)

Directive: the owner's "Final user completion and public launch directive". Branch `feature/launch-readiness` (stacked on `feature/footer-pages`, PR #7). **Nothing in this report is deployed** until the owner merges and releases.

Status words: **Implemented** (code exists) · **Tested** (automated tests on the commit in the pull request) · **Deployed** (running on thenaijamirror.com) · **Verified live** (checked on production).

## 1. What was inspected

- Production crawl of every public page reachable from the homepage (37 URLs, 2026-11-30): all returned 200; no broken internal links.
- Production database (read-only counts): **0 articles**, 0 media, 1 staff account (owner), 22 sections, 0 subscribers, 0 comments.
- Production configuration: indexing on; mail `MAIL_MAILER=log`; sessions, cache and queue on Redis; scheduler and queue worker containers running; logs to stderr plus a 90-day security log.
- Codebase: routes, controllers, views, admin dashboard, politics module, consent, feed, sitemaps.

**Why the homepage said "Our newsroom is preparing its first edition":** no article has ever been created in production. That is the correct empty state, not a fault (no deployment, cache or database problem). No articles were invented.

## 2. Work completed in this branch

| Area | What changed | Status |
|---|---|---|
| Brand | Official logo cut out of its background (transparent), dark-theme variant with light lettering, masthead (desktop and mobile), footer, newsroom sidebar, favicon set, Apple touch icon, web manifest, default social share image 1200×630, social banner 1500×500, square social profile image, email header; Organization schema logo. Generator: `resources/brand/make_brand.py` | Implemented, tested |
| Front page | Live strip, lead story, latest news, "Most read this week" (human views only, shown once three articles have readers), Featured, section blocks (politics, business, Africa, world, technology, education, science, health, entertainment, sports, culture, opinion) shown only when they have stories, no article repeated, second ad placement, honest welcome panel when nothing is published | Implemented, tested |
| Front-page configuration | Section order editable in Publisher settings (validated against real sections) | Implemented, tested |
| Sharing | WhatsApp, Facebook, X, LinkedIn, Telegram, email, copy link, device share sheet. Plain links only, so no third-party scripts and no tracking | Implemented, tested |
| Commercial | Content type "Sponsored" (sponsor name required, notice, `AdvertiserContentArticle` schema, outgoing links `nofollow`, excluded from the Google News sitemap); "contains affiliate links" disclosure; `ads.txt` managed in settings; direct-sold placements (existing) plus a new homepage slot | Implemented, tested |
| Political database | Government institutions (by branch) and officeholder terms (current and former = historical) as verified record types with the same source → verify → publish workflow; institution pages; offices on people's pages; search and filters (keyword, type, country, party, branch, year, current/former) | Implemented, tested |
| Footer pages | PR #7 (policy texts, contact inbox, cookie settings, RSS, privacy notice) | Implemented, tested (PR #7) |

Defects fixed along the way: the homepage cache key now carries a version, so an old cached homepage cannot break the new one after release. Larastan type gaps in the politics models were fixed properly, which shrank the baseline from 64 to 58 entries.

## 3. Test evidence (local, on the commit in the pull request)

| Check | Result |
|---|---|
| PHPUnit, SQLite | 152 tests: 151 passed, 1 skipped (pre-existing MySQL-only test) |
| PHPUnit, MariaDB 13.0.2 | 152 passed |
| Larastan level 5 | No errors; baseline reduced by 6 entries, none added |
| Migrations | fresh + 3-step rollback + migrate on SQLite and MariaDB 13.0.2 |
| Playwright + axe-core (Edge, desktop and mobile) | 47 passed, 1 skipped (pre-existing desktop-only keyboard test); axe WCAG A/AA on 13 pages |

User journeys covered by automated tests: anonymous reader (front page, sections, search, article, share, contact, corrections request, cookie settings, policies, political database search); editor (inbox, settings history, front-page order, politics records); author/editor/owner permissions; sponsored-content disclosure. **Not done:** a manual screen-reader pass, and a real-device check on a physical phone or tablet.

## 4. Production measurements (read-only, 2026-11-30, from one client in Europe)

| Check | Result |
|---|---|
| Time to first byte | `/` 0.30 s, `/politics` 0.15 s, `/about` 0.13 s, `/feed.xml` 0.12 s (single samples, not field Core Web Vitals) |
| TLS | Let's Encrypt, valid until 28 Feb 2027 |
| Redirects | `www` → apex 301; http → https **302** (should be 301) |
| Headers | CSP, X-Frame-Options DENY, nosniff, Referrer-Policy, Permissions-Policy present; **no HSTS** (owner decision); nosniff sent twice (harmless) |
| Access control | Staging returns 401 without credentials; `/admin` redirects to sign-in |

No penetration test or load test was run. The earlier code security review (PR #7) found no high-severity issue.

## 5. Blocked or not built — needs the owner

1. **Email delivery (blocks newsletter, notifications, password reset):** production cannot send email (`MAIL_MAILER=log`). Choosing a provider and an account is an owner decision. Options include Amazon SES (an AWS account you already use) and ZeptoMail. Once you choose, I configure the sender domain records (SPF, DKIM, DMARC) in Cloudflare, store the credentials in Coolify, and test real delivery. Staff password reset by email is also not built, because it depends on this. Today an administrator can reset a staff member's MFA, and the owner can reset passwords on the server.
2. **Publisher identity:** legal name, address, privacy contact, and whether an Impressum or responsible-editor notice is needed. Legal review of the policy texts.
3. **Advertising networks:** Google AdSense needs an AdSense account, and in Europe a Google-certified consent tool. Not activated. The settings already serve `ads.txt` once you paste it.
4. **HSTS and http → https 301:** turn on after you confirm HTTPS is permanent (`SITE_HSTS=true`), and change the proxy redirect to permanent.
5. **Monitoring and alerts, and off-site backups:** need a destination (an email or Telegram channel; a storage bucket). Local nightly backups with a tested restore exist.
6. **Content:** the site needs real articles from your newsroom, which only you can create. Publishing works end to end from the dashboard: write, review, approve, publish or schedule.

## 6. Not in this branch (honest scope)

- Reader accounts, bookmarks and personalised features: not part of the approved scope, and not added. Reading needs no registration.
- Navigation menu editor: the section navigation follows the sections you manage under Sections & tags. There is no separate menu builder.
- Newsletter sending and sponsorship: depends on the email provider (item 1).
