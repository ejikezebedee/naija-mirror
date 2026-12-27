# Handover — start here

Last updated: **2026-12-15 19:03Z, PR #90** (`sha-353006dab4e3`). The current list of done and open work is `docs/ENGINEERING-REGISTER.md`; it replaces the release notes below where they differ. Read this first in a new session, then `docs/infrastructure/README.md`
(server runbook) and `CHANGELOG.md`. Secrets are never in this file: it only says where they are.

## 1. Where things stand

| Area | State |
|---|---|
| Live site | https://thenaijamirror.com, image **`sha-353006dab4e3`** (PR #90, released 2026-12-15 19:03Z). Rollback target: **`sha-5b03d6e844f8`** (PRs #88 and #89), then `sha-59a7cb1c8272` (PR #86). Roll back with `ssh kvm4 /root/bin/naija-mirror-deploy production <tag>` |
| Staging | https://staging.thenaijamirror.com (password-protected, `noindex`); the release script sends each image there first |
| Code | `main` = `6d91e18` (PR #73), all released. Open: PR #64 (MV-10 follow-up), PRs #65 to #72 (SEO programme); see `docs/ENGINEERING-REGISTER.md` |
| Content | Stories by the owner and by the AI newsroom (22 AI stories went live on 2026-12-12, see 5f); old `/article/...` links forward. No podcast episode yet |
| Search | Indexing on (`SITE_INDEXABLE=true`). Search Console property `sc-domain:thenaijamirror.com` verified; sitemaps submitted |
| Email | Self-hosted on the VPS, sending and receiving verified; owner reads `newsroom@` in a mail app |
| Monitoring | Health watch every 5 min emails `newsroom@`. The server makes no backup of its own since 2026-12-15; the hosting provider copies the whole server once a week (`docs/infrastructure/README.md` § 8) |

## 2. Where everything runs

- **Hostinger VPS KVM 4** `srv1159488.hstgr.cloud` — `145.223.117.153` / `2a02:4780:41:8328::1`, Ubuntu 22.04, hPanel VPS id **1159488**, paid until 2027-11-28. Access: `ssh kvm4` (key `~/.ssh/hostinger-kvm4`).
  `31.97.152.43` is **not** this server: never deploy there.
- **Everything is in Docker.** The website is a Coolify service of 8 containers (`app`, `worker`, `video-worker`, `scheduler`, `mariadb`, `redis`, `meilisearch`, `clamav`), named `<name>-<service id>`:
  production `hrqivekvguedt1qcbt9ykqey`, staging `drtqdwmqqdam7nuregtbkpny`. Coolify v4 + Traefik; dashboard only through an SSH tunnel.
- **Mail server**: one `mailserver` container (docker-mailserver), plain `docker compose` in `/root/mailserver` (not Coolify). Notes: `/root/mailserver/README.md`.
- **DNS**: Cloudflare (owner's account), zone `thenaijamirror.com`, all records "DNS only". `cf` CLI on the owner's PC refreshes its own login. Registrar: GoDaddy.
- **Hostinger "Cloud Startup" plan** is a separate product with nothing of this site on it; hPanel says it goes offline around 2026-12-04 (owner's decision).

## 3. How to do the usual things

| Task | How |
|---|---|
| Release | Merge to `main` → wait for "Laravel checks" and "Production image" on GitHub → `ssh kvm4 /root/bin/naija-mirror-deploy staging sha-<12>` → check → same with `production` (owner's OK). The script backs up first and aborts if that fails, waits for 6 healthy containers (`meilisearch` has no health check), migrates, smoke-tests. **Compose changes** (new services or settings) are not part of the script: edit the server copy `/root/naija-mirror-<env>-compose.yml` (keep a dated backup; staging has its password label, production its www redirect), then send it base64-encoded as `docker_compose_raw` with `/root/bin/coolify-api PATCH /services/<uuid>`, before running the script |
| Roll back | Run the release script with the previous tag (see `/var/log/naija-mirror-deploy.log`). **Only for a release that contains the AI newsroom** (branch `feature/newsroom-api`): first run `php artisan newsroom:before-rollback`, then `php artisan newsroom:before-rollback --confirm` in the app container (older images do not know the role `ai_desk`); see `docs/newsroom/DEPLOYMENT-READINESS.md` §3. **From the release with the offline page on**: a rollback to an older image does not remove the service worker from readers' browsers (`/sw.js` then answers 404 and browsers keep the one they have). It only passes pages through, so it can stay; if the worker itself is the fault, make a new release with `deploy/service-worker/sw-off.js` as `public/sw.js` (steps in that file) |
| Change a setting in production | No `tinker` in the image. Write a small PHP bootstrap script, `docker cp` it into `app-hrqivekvguedt1qcbt9ykqey`, run it with `php`, delete it (`docker exec -u root … rm`). Record an audit entry (`AuditLogger`) as the owner, and `ContentCache::bump()` when pages show the value |
| Backup / restore check | No nightly copy on the server any more, and a release makes none: take a snapshot at the hosting provider right before a release. After a restore run `php artisan shop:after-restore` |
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
- Backups: only the hosting provider's weekly copies of the whole server; daily ones cost extra.
- An outside uptime check (the health watch cannot report the whole server being down).
- Hostinger Cloud Startup plan renewal (separate from this site).
- AdSense or other ad networks (needs a certified consent tool).

**Engineering, ready to do:**
- In 2–3 weeks: read the DMARC reports in `newsroom@` and, if clean, tighten SPF to `-all` and DMARC to `p=quarantine`.
- Check whether the Hostinger MCP connector loads in a new session (`session_connectors_status`); the owner signed it in on 2026-11-30, but that session still listed it as needing sign-in.
- Images (`/brand/*.png`) do not send `nosniff` (base image's `performance.conf`); low priority.
- Releases restart the service (~30–40 s offline); zero-downtime releases before traffic grows.
- Coolify 2FA; hPanel firewall as a second layer; pin GitHub Actions in `ci.yml`.

**AI newsroom v2 (branch `feature/newsroom-api`, not released):**
- The daily AI newsroom moves from root SSH to a checked newsroom API with three separate keys. Built and tested locally (commit `3d6d0c4`); **not deployed**. (Status as written on 2026-12-01. Since 2026-12-12 the owner's Windows task runs the v2 runner: see 5f.)
- Read: `docs/newsroom/DEPLOYMENT-READINESS.md` (release order, rollback, open owner decisions), `docs/newsroom/TEST-EVIDENCE.md` (what was tested and what was not), `docs/newsroom/SECURITY-ASSESSMENT.md` (controls and remaining risks), `docs/newsroom/OPERATIONS.md` (daily running).
- Release needs the owner's words to merge the named pull request and a separate yes for production.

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

## 5e. Enterprise Stage 3 (released 2026-12-01, `sha-dd125820138a`)

- **Investigations** (`/admin/investigations`; opening one: editors and section editors). Only the team and the owner see an investigation; evidence files (15 MB, type checked, ClamAV) and source references are encrypted; notes are append-only; every view, download and reveal is in the audit log.
- **Data** (`/admin/datasets`; analysts prepare, editors publish): CSV datasets with source, licence and method; bar, line and table charts drawn on the server; a line containing only `[chart:N]` puts a chart in a story. Public `/data` pages with CSV download (not in the sitemap: owner's decision).
- **Video** (`/admin/videos`; `media.upload` uploads, `media.approve` approves): MP4/MOV/WebM up to 300 MB and 60 minutes, converted by FFmpeg (in the image: Debian 7.1.5) on the `video-worker` service (queue connection `redis-video`) to 720p MP4 without metadata, with a poster; captions (.vtt/.srt); `[video:N]` in a story once converted, captioned (or "no speech") and approved. A conversion interrupted by a release keeps the original: "Try converting again". Videos are on the server disk (`storage-app` volume), so backups grow with them.
- **Passkeys** (My account → Passkeys; needs password + authenticator code): "Sign in with a passkey" on the sign-in page, or "Use my passkey" instead of the code. Removing one signs out other sessions; the owner's two-step reset removes them. Library `web-auth/webauthn-lib`.
- **Search**: production `SEARCH_DRIVER=meilisearch` (set 2026-12-01 after `search:rebuild`; verified live: a misspelt word finds the story). The `meilisearch` service (`getmeili/meilisearch:v1.59.0`, private network, analytics off, volume `meili-data`) only ranks; the database decides what is shown and answers when Meilisearch is down (skipped for a minute after a failure). The editorial workflow keeps the index current; `search:rebuild` runs nightly at 04:10. Staging keeps `SEARCH_DRIVER=database` (no stories). Each site has its own `MEILI_MASTER_KEY` in Coolify (generated on the server, never shown). Hardening still open: a Meilisearch API key limited to the `articles*` indexes in place of the master key.
- **Release record**: staging, then production, each with a fresh backup; 4 migrations; on both, inside the app container: FFmpeg conversion, metadata removal, poster and the crafted-file refusal, real Meilisearch rebuild and search (production: 2 stories, typo tolerance), all new screens 200 as the owner.
- **Rolling back to Stage 2** (`sha-eefbf9ba1012`): the new tables stay (harmless); set `SEARCH_DRIVER=database` first; stories containing `[chart:N]` or `[video:N]` would show those lines as text. The compose additions can stay (the old image ignores them); previous server copies: `/root/naija-mirror-*-compose.yml.bak-20261201-stage3`.
- Not yet tried for real: sign-in with a passkey on a phone or security key; a video uploaded through the browser; a real dataset and chart in a story.

## 5f. Releases and newsroom changes on 2026-12-12

**Releases** (all with `ssh kvm4 /root/bin/naija-mirror-deploy`, staging first, then production). The morning releases (1 to 3) passed the smoke test 5/5 on each; for the afternoon releases (4 and 5) the results are in `/var/log/naija-mirror-deploy.log` on the server.

| Order | Pull request | Merge commit | Image |
|---|---|---|---|
| 1 | #38 hotfix: movements hub shows news only | `0acdaa6` | `sha-0acdaa6668aa` |
| 2 | #39 movements desk | `1239f0a` | `sha-1239f0af4100` |
| 3 | #40 Igbo section and grouped menu | `db83a7a` | `sha-db83a7a2c500` |
| 4 | #42 front page in blocks and two-row header (owner: "Yes, release it") | `42a4634` | `sha-42a4634195c1` |
| 5 | #43 regional beat desks, #44 excerpt and writing rules, #45 link previews and short `/s/` share links, #46 covers for live stories (Commons download fix, section cards) (owner: "Yes, release both") | `1ebcde4` | `sha-1ebcde4a4263` |
| 6 | #48 getID3 1.9.29 (five upstream security fixes; a crafted M4A podcast upload could exhaust memory) (owner: "Yes, release it") | `ff6df94` | `sha-ff6df94be498` (**current production**) |

Release 6 has no migration. Release 5 added one migration, `newsroom_cover_proposals` (a new table only; older images do not use it).

Rollback target: **`sha-1ebcde4a4263`**. Older ones, newest first: `sha-42a4634195c1`, `sha-db83a7a2c500`, `sha-1239f0af4100`, `sha-0acdaa6668aa`, `sha-3c81c689dc8b`, `sha-dd125820138a`. The newsroom rollback step in section 3 still applies.

**Daily AI newsroom on the owner's PC:** the Windows task "Naija Mirror newsroom" (daily at 07:00, time limit 23 hours) runs the v2 runner `newsroom-plugin/runner/newsroom.ps1` from the main checkout (switched 2026-12-12). Log: `%USERPROFILE%\NaijaMirrorNewsroom\newsroom-runs.log`. **Never `tail -F` that log**: it locks the file and the runner loses log lines. Since PR #43 the regional beat desks (`runner/newsroom-beats.ps1`) run alongside it, each in `%USERPROFILE%\NaijaMirrorNewsroom\beats\<beat>` with its own log.

**Newsroom on 2026-12-12:**
- **22 AI stories went live** on 2026-12-12. The PC desk logs for that day's runs list 15 of them: main desk 1, beats africa 4, americas 5, asia 1, europe-mideast 2, nigeria 2, igbo 0. The other 7 are not in those logs; check Admin before quoting a breakdown.
- **Movements desk switched on** from the server on the owner's instruction (audit log entry 766). The lawyer's review is still recommended.
- **Publish key renewed** with the new scope `stories:cover` (key `pc-publish-20261212-135528`); the old key `pc-publish-20261211-230745` is revoked.
- **Covers for live stories without a photo:** the backfill run attached 4 covers (stories 59, 63, 68 and 113); 13 stayed without one because the independent check refused the photo or none was found. Story 56 got library media #20 (the API refuses a photo a person added to the library, so it is attached outside the API).
- **Server runner** (PR #47, runs the newsroom on the server on the owner's Max subscription): built and reviewed, **not installed**. It needs the owner's own `claude setup-token` token, placed on the server by him (`deploy/newsroom-runner/OWNER-STEPS.md` on that branch), and his go-ahead.
- **Lesson:** run the newsroom desks from the main checkout, never from a `.claude\worktrees\...` folder. The guard (`newsroom-plugin/hooks/guard-rules.mjs`) treats any path containing `.claude` as secret, so from a worktree it blocks the plugin's own reference files.

**Open items:**
- PR #35 reader comments: waiting for the owner to approve the privacy text.
- PR #47 server runner: waiting for the owner's `claude setup-token` and his go-ahead to install it on the server.
- Google Alerts RSS input for the Igbo beat: needs the owner's feed links.
- Standing release authorization: draft in `docs/release/STANDING-RELEASE-AUTHORIZATION-DRAFT.md`, **DRAFT – NOT APPROVED**, owner authorization line empty. Until the owner approves the exact text in chat, the release rule in section 6 stands.

## 6. Working rules for this project

- The owner merges, or tells Claude in plain words to merge ("Yes, you merge it"); the app's safety check blocks merges otherwise.
- Production releases, public changes, DNS, indexing, paid services and anything legal need the owner's explicit yes.
- All article writes go through `App\Services\Editorial\ArticleWorkflow`; new permissions go into `App\Enums\Role::PERMISSIONS`; no new Larastan baseline entries.
- Never print secrets. Where they live: Coolify (encrypted envs), `/root/mailserver/secrets/` and `/root/*.txt` on the server (root-only), `../.toolchain` locally.
- Explain things to the owner in plain language, step by step; the owner is not a server specialist.

### Later on 2026-12-12
- Second Windows scheduled task **"Naija Mirror newsroom beats"** (owner: "Yes, create it"): daily 07:20, runs `newsroom-plugin\runner\newsroom-beats.ps1 -Beats nigeria,igbo,africa,asia,americas,europe-mideast` from the main checkout. The 07:00 task "Naija Mirror newsroom" runs only the main desk (with the movements stage when the movements switch is on).
- Movements: one story live so far (`abia-court-strikes-out-kanu-suit-against-ejiofor`). Igbo: none on 2026-12-12 before a rerun from the main checkout (first run refused by G4/G5).
