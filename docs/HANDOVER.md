# Handover — start here

Last updated: **2026-12-01, Stage 2 release**. Read this first in a new session, then `docs/infrastructure/README.md`
(server runbook) and `CHANGELOG.md`. Secrets are never in this file: it only says where they are.

## 1. Where things stand

| Area | State |
|---|---|
| Live site | https://thenaijamirror.com, image **`sha-eefbf9ba1012`** (enterprise Stage 2, PRs #22–#25). Rollback: `sha-730dce7e7d03` (Stage 1), before that `sha-c11a6cf2194c` — read 5b/5d before rolling back |
| Staging | https://staging.thenaijamirror.com (password-protected, `noindex`), same image |
| Code | `main` = `eefbf9b` (PR #25). Everything up to PR #25 merged and released |
| Content | Two stories published by the owner (now at `/news/apcs-campaign-strategies-may-be-unintentionally` and `/news/2027-elections-nigerian-opposition-parties-agree-hold-joint`; old `/article/...` links forward). No podcast episode yet |
| Search | Indexing on (`SITE_INDEXABLE=true`). Search Console property `sc-domain:thenaijamirror.com` verified; sitemaps submitted |
| Email | Self-hosted on the VPS, sending and receiving verified; owner reads `newsroom@` in a mail app |
| Monitoring | Health watch every 5 min emails `newsroom@`; nightly local backups; restore drill passed |

## 2. Where everything runs

- **Hostinger VPS KVM 4** `srv1159488.hstgr.cloud` — `145.223.117.153` / `2a02:4780:41:8328::1`, Ubuntu 22.04, hPanel VPS id **1159488**, paid until 2027-11-28. Access: `ssh kvm4` (key `~/.ssh/hostinger-kvm4`).
  `31.97.152.43` is **not** this server: never deploy there.
- **Everything is in Docker.** The website is a Coolify service of 6 containers (`app`, `worker`, `scheduler`, `mariadb`, `redis`, `clamav`), named `<name>-<service id>`:
  production `hrqivekvguedt1qcbt9ykqey`, staging `drtqdwmqqdam7nuregtbkpny`. Coolify v4 + Traefik; dashboard only through an SSH tunnel.
- **Mail server**: one `mailserver` container (docker-mailserver), plain `docker compose` in `/root/mailserver` (not Coolify). Notes: `/root/mailserver/README.md`.
- **DNS**: Cloudflare (owner's account), zone `thenaijamirror.com`, all records "DNS only". `cf` CLI on the owner's PC refreshes its own login. Registrar: GoDaddy.
- **Hostinger "Cloud Startup" plan** is a separate product with nothing of this site on it; hPanel says it goes offline around 2026-12-04 (owner's decision).

## 3. How to do the usual things

| Task | How |
|---|---|
| Release | Merge to `main` → wait for "Laravel checks" and "Production image" on GitHub → `ssh kvm4 /root/bin/naija-mirror-deploy staging sha-<12>` → check → same with `production` (owner's OK). The script backs up first and aborts if that fails, waits for 6/6 healthy, migrates, smoke-tests |
| Roll back | Run the release script with the previous tag (see `/var/log/naija-mirror-deploy.log`) |
| Change a setting in production | No `tinker` in the image. Write a small PHP bootstrap script, `docker cp` it into `app-hrqivekvguedt1qcbt9ykqey`, run it with `php`, delete it (`docker exec -u root … rm`). Record an audit entry (`AuditLogger`) as the owner, and `ContentCache::bump()` when pages show the value |
| Backup / restore check | Nightly 02:15 UTC (`/root/bin/naija-mirror-backup`); drill: `/root/bin/naija-mirror-restore-drill` |
| Health watch | `/root/bin/naija-mirror-watch` (cron every 5 min). Alerts after a problem is seen on **two runs in a row**, plus one "OK again" email. Test: `NM_WATCH_TEST=1 /root/bin/naija-mirror-watch` |
| Email addresses | `ssh kvm4 docker exec mailserver setup alias add <x>@thenaijamirror.com newsroom@thenaijamirror.com` |
| Local tests | `source ../.toolchain/env.sh`; `php vendor/bin/phpunit` (SQLite); MariaDB 13 local on port 3417; `vendor/bin/phpstan`; Playwright in `tests/e2e` |

## 4. What was done on 2026-11-30 (in order)

1. **Cloudflare**: `cf` CLI login that refreshes itself (no repeated browser sign-in).
2. **Search Console**: connected through Composio; owner verified the domain with a DNS TXT record (never delete it); sitemaps submitted.
3. **Footer pages** (PR #7): About, Editorial policy, Corrections, Contact form with newsroom inbox, Privacy notice from a real audit, Cookie settings, RSS/database redirects, setting revision history.
4. **Launch readiness** (PR #8): official logo (light/dark, favicon, share images), adaptive front page, share links, sponsored/affiliate disclosures, ads.txt, political institutions and offices with search, email settings for the app.
5. **Self-hosted email** on the VPS (owner chose this over Amazon SES): Postfix/Dovecot/Rspamd/DKIM/Fail2ban; DNS A/MX/SPF/DKIM/DMARC; test emails landed in the owner's Gmail inbox.
6. **Contact-form alerts** (in PR #8): alert email carries only category, reference, time and a newsroom link.
7. **Release** of #7 + #8 → `sha-567ab9db4f3c` (staging first, backup, 3 migrations); live checks passed.
8. **Production settings** (owner's yes, audited): alert address `newsroom@`; public contacts `editor@`, `corrections@`, `tips@`, `privacy@`.
9. **16 addresses** into `newsroom@`: postmaster, abuse, hostmaster, webmaster, dmarc, privacy, tips, corrections, editor, advertising, info, contact, editorial, press, legal, jobs. Owner connected a mail app (IMAP `mail.thenaijamirror.com:993` TLS, SMTP `:587` STARTTLS) and sent/received successfully.
10. **Reverse DNS** (PTR) for `145.223.117.153` → `mail.thenaijamirror.com`, set in hPanel through the built-in browser pane; authoritative answer confirmed (resolver caches catch up within 24 h).
11. **Operations**: restore drill (46 tables, all rows match); health watch; permanent **301** from `http://` and `www` (`/data/coolify/proxy/dynamic/naija-mirror-https.yaml`).
12. **PR #9**: `X-Content-Type-Options` sent once per page; runbook and changelog updated → released `sha-5087ba334621`.

Mistakes worth remembering: three false "Server problem" emails while building the watch (empty-queue bug) and one during a release (ClamAV still starting) — fixed with the two-runs rule. A YAML escaping error in the proxy file broke file-based proxy rules for about 7 seconds — use single-quoted regexes in Traefik YAML.

## 5. Open items

**Owner decisions (do not act without a clear yes):**
- Publisher legal name and address (Impressum), legal review of the policy texts.
- HSTS (`SITE_HSTS`), once HTTPS is confirmed everywhere.
- Off-site backups (needs a paid storage provider) — today's backups are on the same server.
- An outside uptime check (the health watch cannot report the whole server being down).
- Hostinger Cloud Startup plan renewal (separate from this site).
- AdSense or other ad networks (needs a certified consent tool).

**Engineering, ready to do:**
- In 2–3 weeks: read the DMARC reports in `newsroom@` and, if clean, tighten SPF to `-all` and DMARC to `p=quarantine`.
- Check whether the Hostinger MCP connector loads in a new session (`session_connectors_status`); the owner signed it in on 2026-11-30, but that session still listed it as needing sign-in.
- Images (`/brand/*.png`) do not send `nosniff` (base image's `performance.conf`); low priority.
- Releases restart the service (~30–40 s offline); zero-downtime releases before traffic grows.
- Coolify 2FA; hPanel firewall as a second layer; pin GitHub Actions in `ci.yml`.

## 5a. Podcast (branch `feature/podcast`, 2026-12-01)

**How the owner publishes an episode (one page):**
1. Newsroom → **New podcast episode** (sidebar, or "+ New podcast episode" on the overview and article list). The type "Podcast episode" and the section "Podcast" are already chosen.
2. Fill in **Episode title**, **Short summary** and **Show notes** (what the episode is about, guests, links).
3. Under **Episode audio**, choose the finished MP3 or M4A file (up to 300 MB). Optional: episode number, season, "Explicit".
4. Optional: a cover image (upload, or choose one from the library) — same as for articles.
5. Press **Publish now**. A progress bar shows the upload ("Uploading the audio… 45%"); keep the page open until "Published" appears. "Save draft" keeps it private.

If something goes wrong the page says what to do in plain words (wrong file type, too large, virus scanner busy, no audio yet). A stored audio file or cover stays selected after an error, so it does not have to be uploaded again. The same file uploaded twice is stored once.

**Where it appears:** `/podcast` (hub with players, newest first; "Podcast" in the site navigation), each episode's own page (player, download link, show notes), a "Latest podcast" strip on the front page, the sitemap, and the podcast feed **`/podcast/feed.xml`** (Apple Podcasts / Spotify). Show title, description, artwork (square, ≥ 1600 px) and contact email: Publisher settings → Podcast (defaults: "The Naija Mirror Podcast", `public/brand/podcast-artwork.jpg`, the editorial email).

**Submitting the feed (owner's decision, external accounts):** Apple: podcastsconnect.apple.com → "+" → New Show → "Add a show with an RSS feed" → `https://thenaijamirror.com/podcast/feed.xml`. Spotify: creators.spotify.com → "Add your podcast" → "Somewhere else" → same URL (Spotify emails a code to the podcast contact email). Both need at least one published episode first. Indexing must be on (it is in production); staging's feed is empty on purpose.

**Technical notes:** episodes are articles (`kind = podcast`) with `audio_id` → `podcast_audios` (public disk `podcast/<uuid>/<name>.mp3`, served by nginx with Range support). Large files are sent by the form in 4 MB parts (`POST /admin/podcast-audio`, `PodcastAudioController`), so no PHP/nginx limit was raised and the proxy's 60-second request limit does not apply; the last part runs `AudioIngestor` (finfo MIME sniffing, getID3 format/duration check, sha256 duplicate reuse limited to copies the uploader may attach, ClamAV). ClamAV must accept 300 MB streams: `CLAMD_CONF_StreamMaxLength`/`CLAMD_CONF_MaxFileSize` in `deploy/docker-compose.yml` (must be added in Coolify too). Audio files are never deleted automatically: an archived episode's file stays (another episode may use it). Unfinished part uploads are removed when the same person starts a new upload a day later. Rolling the image back to a version without podcasts while episodes exist breaks pages listing them (unknown content type): change them first with `UPDATE articles SET kind='news' WHERE kind='podcast'` or roll forward.

## 5b. Reader analytics and short addresses (released 2026-12-01, `sha-c11a6cf2194c`)

- **Where to look**: Newsroom → Audience analytics, section 1 "Readers" (live readers, visitors, views, read-to-the-end, stories/topics doing best, sources, countries, devices, clicks, shares, per-story view, CSV).
- **How it counts**: `public/assets/site.js` (signed-out readers only) → `POST /hit` → `App\Services\Analytics\Tracker`. Daily totals only; no IP or user agent stored; daily salt in Redis cache only (`analytics:salt:<day>`, 2 days); `analytics:prune` every 10 minutes. Country file `storage/app/geoip/dbip-country-lite.mmdb` (DB-IP, CC BY 4.0) installed on staging and production 2026-12-01; `analytics:geoip-update` refreshes it on the 3rd of each month (and nightly if missing). Verified live: a real browser visit was stored with source, device and country.
- **Staging caught a bug** that tests missed: with cached routes and trusted hosts, every count failed silently (`SuspiciousOperationException`, not logged). Fixed in PR #16 with a test that compiles routes like production.
- **Addresses**: stories are at `/news/<slug>`; earlier slugs in `article_slug_history`; `/article/<old>` and `/news/<old>` → 301 (published stories only, query string kept). Editors can type a "Web address" on the article form.
- **Rollback caution**: images before `sha-0ae781aec153` know only `/article/<slug>`. Rolling back would break every `/news/` link (shared links, sitemap, Google). Roll forward instead; if a rollback is unavoidable, first run `php artisan migrate:rollback --step=1` on the current image (restores the original slugs) and accept that `/news/` links 404 until the next release.
- **Next**: the owner asked (2026-12-01) to turn the site into an enterprise news platform following `Master.pdf`. Plan and owner decisions: `docs/ENTERPRISE-ROADMAP.md`. Stage 1 = newsroom roles/desks/assignments, homepage builder, breaking news, Government Accountability Centre, executive dashboard.

## 5c. Enterprise Stage 1 (released 2026-12-01, `sha-730dce7e7d03`)

The owner asked to turn the site into an enterprise news platform following `Master.pdf`; plan in `docs/ENTERPRISE-ROADMAP.md`. Stage 1 is live:
- **Roles** (`App\Enums\Role`): the plan's role matrix. Section editors and multimedia producers are limited to their desks' sections (`Role::DESK_SCOPED`, `User::canAccessFor()`, enforced in `ArticlePolicy` and `ArticleWorkflow`). Editors no longer edit ad placements (`ads.manage`); comments use `comments.moderate`.
- **Desks and assignments** (`/admin/desks`, `/admin/assignments`): deadlines on the calendar, email to the assignee, legal-review sign-off by a legal reviewer only.
- **Front page** (`/admin/front-page`) and **Breaking news** (`/admin/breaking`): choices stored as settings with revisions; the breaking bar is cached but filtered by expiry at render time.
- **Government Accountability Centre** (`/accountability`): projects, promises and budget lines are political-database entity types (`Entities::ACCOUNTABILITY`) with the same source + independent verification rule. It is **empty**: records must be entered from official documents. Community reports (`/admin/community-reports`) are never auto-published; contacts encrypted, removed after 90 days (`accountability:prune-reports`, 03:25).
- **Executive dashboard** (`/admin/executive`): owner, administrator, Editor-in-Chief, managing editor. Revenue shows "not connected".
- Verified: 269 tests on SQLite and MariaDB 13; new screens rendered on staging and production (MariaDB 10.11); independent review, fixes applied. Not done: photo uploads in community reports, accountability pages in the sitemap.
- **Next**: Stage 2 (advertising manager, newsletter campaigns, complaints and appeals, notifications, public API). Owner decisions still open: company registration and payments, AdSense + consent banner, AI provider and budget, offsite backups, languages.

## 5d. Enterprise Stage 2 (released 2026-12-01, `sha-eefbf9ba1012`)

- **Advertising** (`/admin/ads`, invoices `/admin/ads/invoices`; commercial manager, administrator, owner; invoices also finance manager): advertisers, campaigns with dates, places, section/topic targeting, caps, budget and CPM/CPC/flat pricing; adverts in the plan's sizes from approved media; separate approval (another person when independent approval is on, excluding whoever last changed the terms). `App\Services\Ads\AdServer` serves contextually with the house ad as fallback; viewable impressions come through the `/hit` beacon, clicks through signed day-bound `/ad/...` links; billing limits per reader and per network address (IPv6 /64). Invoices are records only (no payments).
- **Newsletter issues** (`/admin/newsletter/issues`, editors): compose, preview, test to yourself, send to confirmed subscribers via the queue (30 a minute, each subscriber once). `newsletter:recover` every 10 minutes. With independent approval on, nobody who wrote or edited the issue may send it. RFC 8058 one-click unsubscribe.
- **Complaints** (public `/complaints`, newsroom `/admin/complaints`), one appeal decided by a different editor, **legal register** (`/admin/legal`) and **retention schedule** (`/admin/retention`). `complaints:prune` at 03:30.
- **Public API v1** (`/api/v1/...`, `/developers`): summaries only, 60/min per address. **Notifications** (top bar, `/admin/notifications`), queued, email copies opt-in per person.
- Not yet used for real: a newsletter issue through the VPS mail server, a paid campaign. Owner decisions still open (roadmap): payments/memberships, AdSense + consent banner, AI provider, offsite backups, languages, phone push.

## 6. Working rules for this project

- The owner merges, or tells Claude in plain words to merge ("Yes, you merge it"); the app's safety check blocks merges otherwise.
- Production releases, public changes, DNS, indexing, paid services and anything legal need the owner's explicit yes.
- All article writes go through `App\Services\Editorial\ArticleWorkflow`; new permissions go into `App\Enums\Role::PERMISSIONS`; no new Larastan baseline entries.
- Never print secrets. Where they live: Coolify (encrypted envs), `/root/mailserver/secrets/` and `/root/*.txt` on the server (root-only), `../.toolchain` locally.
- Explain things to the owner in plain language, step by step; the owner is not a server specialist.
