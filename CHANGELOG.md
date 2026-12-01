# Changelog

## Unreleased — enterprise Stage 3

### Part C: video studio (PR pending)

- **Videos** (`/admin/videos`; existing permissions: `media.upload` uploads and edits own videos until approved, `media.approve` approves, edits any, retries and deletes): MP4, MOV or WebM up to 300 MB (inside ClamAV's 310M limit) and 60 minutes, sent in 4 MB parts (the part-upload code is now shared with podcast audio: `App\Services\Media\ChunkedUpload`). The upload request only checks size and the content-sniffed type, then queues the rest, so it answers well inside the proxy's 60-second limit; parts of one upload are handled one at a time and a repeated last part returns the same video.
- **Checks and conversion** (`TranscodeVideo` on its own queue connection `redis-video`, retry_after 4000 s, tried once): FFprobe (a real video stream, at most 60 minutes and 8K), malware scan, then FFmpeg to H.264/AAC MP4 at most 720p with the index at the start, all metadata removed (phone videos carry the recording location) and a JPEG poster frame. FFmpeg and FFprobe always open uploads with the container format fixed to the sniffed type, only the MP4/MOV and Matroska/WebM demuxers allowed and only local files, so a file disguised as a video cannot make them open playlists or other files. Unacceptable files are deleted with the reason shown; an interrupted or failed conversion keeps the original for "Try converting again".
- **Captions**: WebVTT or SRT per language (English, Pidgin, Yorùbá, Hausa, Igbo, French), rebuilt cue by cue (validated timings and settings, text escaped, only `<b>`, `<i>`, `<u>` kept, control characters, STYLE, REGION and NOTE blocks dropped), served same-origin as `text/vtt` at `/videos/{uuid}/captions/{lang}.vtt` for approved videos (newsroom staff can preview others, never cached).
- **In stories**: a paragraph containing only `[video:N]` shows the browser's own player (poster, caption tracks, download link, caption and credit) once the video is converted, approved by an editor (with independent approval on, not the uploader) and captioned or marked "no speech". Withdrawing approval moves the files to a new random address, so links in already-served pages stop working.
- **Server changes (owner approval at release)**: the image installs FFmpeg (Debian package); `deploy/docker-compose.yml` adds a `video-worker` service (`queue:work redis-video --queue=video --timeout=3700 --tries=1`, 1 CPU, 1 GB, 120 s stop grace) that Coolify's compose must also get. Videos live on the server disk (public storage), so nightly backups grow with them.
- **Audit**: uploaded, rejected (malware), updated, captions added and removed, approved, withdrawn, retried, deleted.
- Migration `2026_12_08_000300_videos`. Stylesheet version 2026.12.7.
- **Independent review** (read-only security agent, including a local experiment with a crafted file): no critical or high findings. Fixed: a file sniffing as QuickTime but parsed by FFmpeg as a DASH manifest could open other local files (format, demuxer and protocol now pinned; regression test with that file); withdrawn videos stayed reachable at published URLs and captions were served for unapproved videos; slow last-part requests could create duplicate videos or a false error (checks moved to the worker, per-upload lock and remembered result); deploys and timeouts deleted the only original (kept now, job and worker timeouts aligned, stale work folders pruned); control characters could bypass the caption cleaner; unlimited unfinished uploads per person (now two); cover art could be converted instead of the video; dimensions above the column range (now refused above 8K).
- Tests: `VideoStudioTest` (9, with real FFmpeg conversions of generated clips; reported as skipped where FFmpeg is missing), `PodcastTest` unchanged and passing. Full suite 316 on SQLite (1 skipped, as before) and 316 on MariaDB; Larastan clean.

### Part B: data journalism (PR #28)

- **Datasets** (`/admin/datasets`; new permissions `datasets.manage`: editors, section editors, analysts, multimedia producers; `datasets.publish`: editors): upload a CSV (up to 2 MB, 5,000 rows, 30 columns; comma, semicolon or tab separated; UTF-8 or Windows-1252) with its source, source link, licence and how it was compiled. Files that would lose data (extra values beyond the header, values over 500 characters) are refused with the row number. Semicolon files are read with decimal commas (33,3 = 33.3); editors can switch this per dataset.
- **Charts**: bar (one value per row), line (up to four series, each with its own colour and dash pattern) or table, drawn on the server as SVG (no JavaScript; colours follow light and dark mode), with a text description for screen readers, a "Show the numbers" table and the source under every chart. Non-numbers are gaps, never zero.
- **In stories**: a paragraph (or quote or list item) containing only `[chart:N]` shows that chart, only while its dataset is published; publishing, unpublishing and every change refresh cached story pages.
- **Public pages**: `/data` (published datasets), `/data/{slug}` (charts, source, licence, method, the first 200 rows) and `/data/{slug}/download.csv` (all rows; spreadsheet formulas neutralised). Not added to the sitemap (indexing changes wait for the owner).
- **Separation of duties**: with independent approval on, the creator and everyone who edited a dataset since it was last published cannot publish it, and a change to a published dataset takes it off the website until someone else republishes it (production runs single-editor mode, where changes apply in place). Only editors who can publish may change a published dataset (checked again under the row lock).
- **Audit**: dataset created, updated, published, unpublished; chart created, updated, deleted.
- Migration `2026_12_08_000200_datasets_and_charts`. Stylesheet version 2026.12.6.
- **Independent review** (read-only security agent): no critical or high findings; no XSS, leaks of unpublished data or IDOR found. Fixed: decimal-comma numbers read ten times too large; division by zero and infinite values in line charts; a race letting a non-publisher change a just-published dataset; the admin list loading every dataset's rows; charts in quotes or lists not resolved; silent truncation or dropping of CSV values; a header named "0" renamed.
- Tests: `DataJournalismTest` (7). Full suite 307 on SQLite (1 skipped, as before) and 307 on MariaDB; Larastan clean.

### Part A: investigation centre (PR #27)

- **Investigations** (`/admin/investigations`, plan module 06; new permission `investigations.create`: editors and section editors). Need to know: an investigation, its evidence and its log are visible only to active newsroom members on its team, and to the platform owner. Everyone else, administrators and the Editor-in-Chief included, gets "not found". The lead (or the owner) sets the status (open, reporting, with legal, ready to publish, published, closed), the lead, the team and the resulting story; only active newsroom members can be lead or members, existing members keep their "added" date, and the story list holds only stories the person may see.
- **Evidence**: document, interview, data, photo, recording, source, public record or other, with description, public link and optional file. Files up to 15 MB (inside the production PHP upload limits), type detected from content (PDF, Word, Excel, CSV, text, JPEG/PNG/WebP, MP3/M4A, MP4), malware-scanned, stored encrypted with the application key on the private disk with a SHA-256 fingerprint, downloaded only as an attachment by team members.
- **Confidential sources**: an optional source reference per piece of evidence, encrypted in the database and never shown on the page; a team member reveals it with a deliberate form post (not a link), and the reveal is audited.
- **Log**: append-only notes (no edit or delete route).
- **Audit**: list viewed, investigation created, viewed and updated (status, lead and story changes, members added and removed), evidence added and downloaded, source revealed, note added.
- Migration `2026_12_08_000100_investigations` (`investigations`, `investigation_user`, `investigation_evidence`, `investigation_notes`).
- **Independent review** (read-only security agent): no critical or high findings. Fixed: story list and story link limited to stories the member may see; lead and members must be active newsroom members (rejected, not silently dropped); upload limit set to 15 MB to fit production PHP limits; existing members' added date kept; source reveal is a POST with CSRF; files encrypted without an extra base64 layer (less memory); download filename header built with an ASCII fallback; lead and story changes and the list view audited; a stored file is removed if its record cannot be saved.
- Tests: `InvestigationsTest` (6). Full suite 300 on SQLite (1 skipped, as before) and 300 on MariaDB; Larastan clean.

## Released 2026-12-01 — `sha-eefbf9ba1012` (PRs #22–#25, enterprise Stage 2)

- Merged in order #22 → #23 → #24 → #25. Staging first (four migrations; public pages, API and robots.txt answered; ten new newsroom screens rendered on staging's MariaDB 10.11; `newsletter:recover` and `complaints:prune` scheduled), then production after a backup (migrations in 0.7 s). Live checks: home, complaints, developers, API (2 stories, summaries only, no body; `Access-Control-Allow-Origin: *`; `X-RateLimit-Limit: 60`), accountability, podcast, a story, sitemap; `/admin/ads` requires sign-in; `Disallow: /ad/` in robots.txt; ten new newsroom screens render on production. Rollback: `sha-730dce7e7d03` (Stage 2 tables would be dropped only by a migration rollback; keep the release backup).
- Not yet exercised with real use: a real newsletter issue through the VPS mail server, a real advertising campaign.

### Part D: public API and notification centre (PR #25)

- **Public read-only API v1** (`/api/v1/…`, plan § 24): articles (list with section/topic/kind filters and pagination, single story), categories, topics (with story counts), authors, podcast episodes (with audio file details), breaking news, elections, public projects, promises, budgets. Published and verified material only; **summaries and links, not full article text** (full-text syndication is a licensed product). JSON with `Access-Control-Allow-Origin: *`, `Cache-Control: public, max-age=60`, `noindex`; 60 requests a minute per address (`throttle:api` on every route); topic and author aggregates cached. OpenAPI 3.1 document at `/api/v1/openapi.json`; developer page `/developers` with terms (credit and link, no key needed).
- **Notification centre** (Laravel database notifications): "Notifications" with an unread count in the newsroom top bar and `/admin/notifications` (open marks read and only follows links into this site; mark all read). Sent for: new or reassigned assignments; a story sent for review (to everyone who may approve it in that section, desk scoping included); review decisions (to the writer); new complaints (to `complaints.manage`); new community reports (to `community.reports`). Lines carry no reader personal data. **Email copies** are opt-in per person on the account page (`users.notify_by_email`). Push notifications to phones remain an owner decision (roadmap).
- Migration `2026_12_07_000400_notifications` (`notifications`, `users.notify_by_email`).
- **Independent review of Stage 2** (read-only agent, plus the automated commit reviews): no high-severity findings; authorization, IDOR, redirects, escaping, API data scope and newsletter double-send protection held up. Fixed: notifications are queued after the change is saved and sent one person at a time (a mail failure never stops others); ad billing limits treat an IPv6 /64 as one address while IPv4-mapped and NAT64 addresses keep their IPv4 identity; the year's first invoice number is retried on a clash; interrupted newsletter sends are recovered every ten minutes (`newsletter:recover`: stuck deliveries marked failed, never resent; orphaned queued ones re-dispatched); with independent approval on, nobody who wrote or edited an issue may send it (every editor recorded through `EditorTrail`, check and claim under one row lock); subscriber addresses are stripped from delivery errors; the plain-text email is no longer HTML-escaped. Noted, not changed: opening a notification marks it read on a GET (only the person's own; links stay on this site). **Rollback caution**: the Stage 2 migrations' `down()` drop invoices, complaints, the legal register and newsletter deliveries; the release script's backup must be kept before any rollback.
- Tests: `ApiAndNotificationsTest` (6). Full suite 291 on SQLite (1 skipped, as before) and 291 on MariaDB; Larastan clean.

### Part C: complaints, appeals, legal register (PR #24)

- **Complaints** (public `/complaints`, linked from every story and the corrections page): formal complaints about accuracy, fairness/right of reply, privacy, harassment, copyright, moderation decisions or other standards matters; the story is recognised from its address (old addresses too); reference NC-XXXXXX emailed at once (the acknowledgement contains nothing the visitor typed, not even the name, and one address receives at most three a day, so the form cannot be used to message strangers); name and email required, encrypted at rest. Newsroom queue `/admin/complaints` (new permission `complaints.manage`: editors and legal reviewers): start investigating, decide (upheld, partly upheld, not upheld) with an explanation emailed to the complainant and an optional linked correction on the same article, withdraw, internal notes; overdue flag after 14 days; views and changes audited.
- **Appeals**: the decision email carries a signed link valid for 28 days; one appeal per complaint (claimed atomically); the appeal must be decided by a different editor from the original decider; the outcome is emailed and is final.
- **Legal register** (`/admin/legal`; new permission `legal.register`: owner, administrator, Editor-in-Chief, legal reviewer): defamation and takedown notices, copyright claims, court orders, regulator letters, data-protection requests; counterparty, related article, received date, deadline (flagged when passed), responsible person, summary, outcome, https link to the document in the owner's own store; open / waiting / closed; viewing and changes audited.
- **Data retention schedule** (`/admin/retention`): every personal-data rule the scheduled jobs enforce, in one table. New job `complaints:prune` (daily 03:30) removes complainants' name and email two years after closure; the complaint record stays.
- Migration `2026_12_07_000300_complaints_legal_register`.
- Tests: `ComplaintsAndLegalTest` (4). Full suite 285 on SQLite (1 skipped, as before) and 285 on MariaDB; Larastan clean.

### Part B: newsletter issues (PR #23)

- **Newsletter issues** (`/admin/newsletter/issues`; new permission `newsletter.send`: editors): compose a subject, inbox preview text, introduction, up to 10 published stories in a chosen order (drag rows), and an optional sponsor slot labelled "Sponsored · name" (https link, `rel=sponsored`); preview in the browser (the email's own strict security policy: no scripts); "Send a test to me"; send to all confirmed subscribers after an explicit confirmation; stop a send in progress.
- **Delivery**: `SendNewsletterCampaign` creates one delivery row per confirmed subscriber (unique per issue and subscriber, insert-ignore), then `SendNewsletterDelivery` jobs, 30 a minute through the site's own mail server; each row is claimed atomically before mailing, so nobody receives an issue twice (double clicks and re-runs included); people who unsubscribe meanwhile are skipped; failures are counted without logging the address. Issues are locked once sending starts.
- **Email**: HTML and plain-text parts, every value escaped, links tagged `utm_source=newsletter` (shown as source "Newsletter" in Audience analytics), no tracking pixels, footer with why the reader gets it, one-click unsubscribe link, privacy notice and the publisher's address. RFC 8058 headers `List-Unsubscribe` + `List-Unsubscribe-Post: List-Unsubscribe=One-Click`; the signed unsubscribe address now accepts mail clients' one-click POST without a CSRF token (the signature authorises it).
- Migration `2026_12_07_000200_newsletter_campaigns`.
- Tests: `NewsletterCampaignTest` (5). Full suite 281 on SQLite (1 skipped, as before) and 281 on MariaDB; Larastan clean.

### Part A: advertising manager (PR #22)

- **Advertising manager** (`/admin/ads`; `ads.manage` and `ads.approve`: owner, administrator, commercial manager): advertisers (business contacts, billing address); campaigns with start/end (UTC), places on the site, contextual targeting by section and topic only (never by person), total and daily impression caps, per-reader daily frequency cap, share of voice (weight), pricing CPM / CPC / flat with rate and optional budget (delivery stops when it is spent); statuses draft → waiting for approval → approved (scheduled / running / ended) / paused / rejected; changing an approved campaign's dates or targeting sends it back for approval. **Adverts** in the plan's standard sizes (728×90, 970×250, 300×250, 300×600, 320×50, 336×280) from approved media-library images whose shape must match, linking to an https address, each approved separately (by another colleague when independent approval is on).
- **Serving** (`App\Services\Ads\AdServer`): the four existing places show a running campaign's advert when one fits the place, page and caps (weighted random), otherwise the house placement (now "House ads"). Labelled "Advertisement · advertiser", `rel="sponsored"`, no third-party code, no cookies.
- **Counting**: a viewable impression is counted when at least half of the advert has been on screen for one second (signed token, through the reader-analytics beacon; signed-in staff are not counted); clicks go through `/ad/{creative}/{slot}/{token}` (signed, robots excluded, only the advert's own address, no open redirect; `Disallow: /ad/` in robots.txt). Frequency caps use the same daily, unlinkable visitor code as reader analytics (`App\Services\Analytics\VisitorId`; the salt is read from the cache each time); per-reader counts are deleted after two days.
- **Reports**: impressions, clicks, click-through and delivered value per campaign and advert, by day, CSV export.
- **Invoices** (`/admin/ads/invoices`; `ads.invoices` also for the finance manager): numbered NM-YYYY-0001 per year, amount in naira stored as kobo, optional VAT % (the owner's accountant decides), period, due date; draft → issued → paid (bank/payment reference required) or cancelled; printable invoice with the publisher's legal name and address. The site takes no payments.
- **Billing integrity** (after an automated security review of the first commit): impression and click tokens are bound to the day (yesterday's still accepted around midnight); views and clicks count only while the campaign is running; at most 20 billed impressions per reader and 200 per network address, campaign and day (counted, then read back); a click counts once per network address, advert and day (a browser name is easy to change, the address is not); whoever created a campaign or last changed its terms (not just its name or notes) cannot approve it (independent approval); changing price, budget, caps or weight of an approved or paused campaign also needs fresh approval.
- Advertiser self-service (advertisers logging in) is not included: it needs advertiser accounts and payments (Stage 4).
- Migration `2026_12_07_000100_advertising_manager` (`advertisers`, `ad_campaigns`, `ad_creatives`, `ad_stats_daily`, `ad_frequency`, `ad_invoices`).
- Tests: `AdvertisingManagerTest` (7). Full suite 276 on SQLite (1 skipped, as before) and 276 on MariaDB; Larastan clean.

## Released 2026-12-01 11:35 UTC — `sha-730dce7e7d03` (PRs #18–#21, enterprise Stage 1)

- Merged in order #18 → #19 → #20 → #21. Released to staging first (three migrations; all public Accountability pages answered; ten newsroom screens rendered without errors on staging's MariaDB 10.11), then to production after a backup (migrations in 0.8 s). Live checks: home, Accountability hub and trackers, evidence, report form, podcast, sitemap and feed answer 200; `/sections/accountability` and old `/article/…` links answer 301; newsroom pages still require sign-in; eight new newsroom screens render on production. Rollback: `sha-c11a6cf2194c` (the new tables are additive; roll forward if possible).

### Part D: executive dashboard (PR #21)

- **Executive dashboard** (`/admin/executive`; new permission `executive.view`: owner, administrator, Editor-in-Chief, managing editor): 7/28/90-day view of visitors, page views, read-to-the-end and newsletter subscribers with change against the previous period; visitors per day; top stories, sections and sources; stories and podcast episodes published (by section and by writer); newsroom workload (review queue, drafts, scheduled, open/overdue/done assignments, breaking news); accountability (verified records, awaiting verification, community reports); readers waiting (comments, enquiries). Revenue is shown as "not connected yet" rather than a number.
- **Independent review of Stage 1** (read-only agent): no high-severity findings; desk scoping, assignment access, community-report privacy and escaping held up. Fixed: closed assignments (and signed-off review outcomes) can only be reopened by editors; desk-scoped editors cannot move a colleague's story to a section outside their desks; expired breaking alerts disappear on time even from the cached bar; the report form links only verified projects; the evidence list fetches sources of live records only; a mistaken accountability update can be removed (re-verification required); an unused redirect removed. Kept by design: section editors and multimedia producers approve staged images site-wide (images are not tied to sections and covers need it); editors no longer manage ad placements (commercial manager, administrator, owner).
- Tests: `ExecutiveDashboardTest` (2). Full suite 266 on SQLite (1 skipped, as before) and 266 on MariaDB; Larastan clean.

### Part C: Government Accountability Centre (PR #20)

- **Government Accountability Centre** (`/accountability`), built on the political database's engine, so every record follows the same rules: draft → official source → verified by a colleague who did not enter or edit it → published; any later edit or new update clears verification.
  - **Public project tracker** (`/accountability/projects`): sector, state/Federal, LGA, agency, contractor, official responsible (linked to the political database), status (announced … completed, stalled, abandoned), budget vs released vs spent (whole naira, shown as ₦12.5bn with bars and percentages), dates, "past the promised date" flag, timeline of dated updates with sources, related coverage, sources and verification. **Road infrastructure / Education / Healthcare trackers** are the project tracker filtered by sector.
  - **Promise tracker** (`/accountability/promises`): who promised what and when (quoted, with where it was said), deadline, assessment (not started, in progress, kept, partly kept, broken, cannot be verified yet) with reasons; tally by assessment.
  - **Budget tracker** (`/accountability/budgets`): approved allocation vs released vs spent per budget line, by year and government, summed by sector, each line linked to its official document.
  - **Evidence centre** (`/accountability/evidence`): every official source behind published records. **Public officials directory** links to the political database. **Accountability reports**: a new "Accountability" section (created by the migration; its section page is the hub).
  - **Community reports** (`/accountability/report`): readers report a project or service problem (state, LGA, place, optional project, description, optional name and contact, explicit acknowledgement; honeypot; rate-limited). Never published as submitted. Newsroom queue `/admin/community-reports` (new permission `community.reports`: editors, fact-checkers, moderators): status (new, being checked, verified, not confirmed, duplicate), newsroom note, linked project, "delete contact details now"; views and changes audited. Contact details are encrypted at rest and removed after 90 days; unconfirmed/duplicate reports deleted after 180 days (`accountability:prune-reports`, daily).
- Newsroom: "Accountability trackers" and "Community reports" in the sidebar; projects, promises and budget lines appear in the political database overview with their verification queues; "Updates" timeline on each record.
- Migration `2026_12_06_000300_accountability_centre`: `public_projects`, `public_commitments`, `budget_lines`, `accountability_updates`, `community_reports`, section "Accountability".
- Reader analytics counts the Accountability pages.
- Tests: `AccountabilityCentreTest` (6). Full suite 264 on SQLite (1 skipped, as before); Larastan clean; browser check on the local site with a clearly marked sample record (removed afterwards). No real accountability data has been entered: every record must come from an official source.

### Part B: homepage builder and breaking news (PR #19)

- **Homepage builder** (`/admin/front-page`, editors): choose the lead story, number up to 5 top stories for "Latest news" (drag rows to reorder; number boxes work without JavaScript), order and show/hide the section blocks. Choices are stored as publisher settings (with revisions) and audited (`homepage.updated`); a chosen story that stops being public falls back to the automatic choice. "What readers see now" preview on the page.
- **Breaking news** (`/admin/breaking`, editors): a short line with an optional link to a published story or a web address, label Breaking / Developing / Alert, shown for 1–24 hours in a red bar at the top of every public page; "End now"; earlier alerts listed; audited (`breaking.published`, `breaking.ended`). Sidebar shows "on" while an alert runs.
- Migration `2026_12_06_000200_breaking_alerts`.
- Sidebar count badges are readable on the dark sidebar (also fixes the existing "Reader enquiries" badge).
- Tests: `FrontPageBuilderTest` (6). Full suite 258 on SQLite (1 skipped, as before); Larastan clean; browser check on the local site (bar and builder).

### Part A: newsroom roles, desks and assignments (PR #18)

- **Newsroom roles from the owner's role matrix** (`App\Enums\Role`): Platform owner, Administrator, Editor-in-Chief, Managing editor, Editor, Section editor, Journalist (stored value `author`, unchanged), Correspondent, Contributor, Fact-checker, Legal reviewer, Multimedia producer, Commercial manager, Finance manager, Moderator, Analyst, Technical administrator. Stored values of existing roles are unchanged. Staff page: "What each role can do".
- **Desk-scoped rights** (`Role::DESK_SCOPED`, `User::canAccessFor()`): section editors and multimedia producers edit, approve and publish only stories in the sections (and sub-sections) of their desks; applied in `ArticlePolicy` and `ArticleWorkflow` (moving a story to another section and publishing it is refused with a plain message).
- **Separate permissions**: comments → `comments.moderate` (editors + moderator); ad placements → `ads.manage` (owner, administrator, commercial manager — editors no longer edit ad placements, keeping editorial and commercial decisions apart); enquiries also for moderators.
- **Desks** (`/admin/desks`): name, sections covered, members and leads. **Assignments** (`/admin/assignments`): story, follow-up, photos, video, podcast, fact check, legal review, edit, research; assignee, desk, deadline (UTC), priority; statuses open → in progress → filed → done / cancelled; the assignee is emailed (title, deadline, link only). Journalists see their own work; section editors manage their desks' work; legal reviews can only be signed off by a legal reviewer, and legal reviews and fact checks need a written outcome. Deadlines appear on the editorial calendar (now open to all staff; non-library roles see only their own stories) and "My assignments" on the overview. All changes audited.
- Migration `2026_12_06_000100_newsroom_desks_assignments`: `desks`, `category_desk`, `desk_user`, `assignments`.
- Tests: `NewsroomManagementTest` (12). Full suite 252 on SQLite (1 skipped, as before) and 252 on MariaDB; Larastan clean.

## Released 2026-12-01 10:20 UTC — `sha-c11a6cf2194c` (PRs #15 + #16)

- Released to staging (where the counting bug below was found) and then production after a backup; migration ran in 0.2 s; two live stories got short addresses and their old links answer 301. Country file installed on both. Live check: a real browser visit was stored (source, device, browser, country). Rollback: `sha-b79ea26d7a91` (see HANDOVER 5b first).

### Fix (PR #16, branch `fix/analytics-trusted-host`)

- **Fix: reader counts were silently dropped in production setups.** Found on staging before the production release of `sha-0ae781aec153`: `Tracker::resolve()` matched routes with a request for `localhost`; with cached routes (production) the matcher reads the host, and TrustHosts only allows the site's own host, so every beacon raised `SuspiciousOperationException` (not logged by Laravel) and nothing was stored. The check now uses `APP_URL`'s host. Regression test uses compiled routes and trusted hosts like production (fails without the fix).

### Reader analytics and short addresses (PR #15, branch `feature/analytics-short-urls`)

- **Short article addresses.** Stories now live at `/news/<short-slug>`: the first meaningful words of the headline, at most 60 characters (small words such as "the", "of" and "to" left out), `-2`, `-3` … on a clash. Editors may type their own on the article form ("Web address"); a published story's address can only be changed by someone with `articles.publish`. Every earlier slug is kept in `article_slug_history`, so `/article/<old>` and `/news/<old>` answer **301** to the current address, and an old slug can never be given to a different story. Changes go through `ArticleWorkflow` and are audited (`article.slug_changed`). The migration shortens existing slugs (history kept; `down()` restores the original). Comment form posts to `/news/<slug>/comments` (the old path still accepted). SEO audit understands both paths and forwarded links.
- **Reader analytics (first-party, no cookies).** A small script in `assets/site.js` (signed-out readers only) sends page views, referrer/`utm_source`, clicks by page area (`data-area`), outbound hosts, share buttons, podcast plays, newsletter submissions and "read to the end" (end of story text on screen after ≥ 15 s) to `POST /hit` (no session/cookies/CSRF; same-origin check; 120/min per IP; always 204). `App\Services\Analytics\Tracker` keeps **daily totals only**: site, pages, sources, devices, browsers, systems, countries, events. Visitors are counted once a day with an HMAC of IP + browser using a random salt of the day; salts and marks are deleted after two days (`analytics:prune`, every 10 minutes), IPs and user agents are never stored. Declared bots are counted separately and excluded.
- **Countries**: local lookup in the free DB-IP "IP to Country Lite" database (CC BY 4.0, attribution on the dashboard); `analytics:geoip-update` downloads and checks it (monthly on the 3rd, and nightly while missing), stored in `storage/app/geoip/` (the `storage-app` volume). Package `maxmind-db/reader` ^1.12 (Apache-2.0) added.
- **Dashboard** (Audience analytics, section 1 "Readers"): on the site now + what is being read, visitors, page views, pages per visitor, read-to-the-end, robots filtered; daily chart (inline SVG); stories doing best (views, readers, read-to-end %, shares, change vs previous period); topics doing best (sections, tags, writers); sources, countries, devices, browsers/apps, systems; clicks by area, most clicked links, shares, outside links, podcast plays, other pages, newsletter submissions; per-story view (`?article=ID`); CSV export `source=readers`. Existing server counts, Search Console and GA4 sections kept (now 2–4).
- Privacy page and cookie page: fixed "Visitor statistics (no cookies)" section describing the above. Asset version 2026.12.5 so browsers load the new script.
- Review (independent agent, read-only) findings fixed before merge: old addresses forward only for published stories; forwards keep `?utm_source`; non-story pages count only when the section/topic/writer exists (political database pages grouped by page type); unknown campaign tags become "Other campaign"; more than 300 new values per kind and day are grouped as "Other"; the day's salt lives only in the cache (not the database or backups); rate limit 300/min per IPv4 address or IPv6 /64; a slug clash at save time retries (automatic) or explains (typed) instead of a 500; comments posted from an old address work; `storage/app/geoip/` ignored by git.
- Tests: `ShortUrlTest` (11), `ReaderAnalyticsTest` (12); four existing tests moved to `/news/`. Full suite 239 tests on SQLite (1 skipped, as before) and 239 on MariaDB 13 locally; Larastan clean; migration rollback/re-run checked locally; real browser check on the local site (beacon 204, no CSP errors, old address forwards, dashboard renders). DB-IP download tested locally (Nigerian, UK, US addresses resolve correctly).

## Unreleased — 2026-12-01 (branch `feature/podcast`)

- **Podcast section.** New content type "Podcast episode" (`ArticleKind::Podcast`) using the existing one-page form: title, summary, show notes, audio file (MP3/M4A, up to 300 MB), optional cover, episode/season/explicit, "Publish now". "New podcast episode" in the newsroom opens the form with type and section chosen. Publishing an episode without audio is refused in `ArticleWorkflow` with a plain message.
- **Audio uploads**: `App\Services\Media\AudioIngestor` — finfo MIME sniffing (audio/mpeg, audio/mp4, audio/x-m4a; anything else refused), format and duration read with getID3 (`james-heinrich/getid3` 1.9.28, MPL-2.0/LGPL-3.0), sha256 duplicate reuse (only of a copy the uploader may attach: own upload, or any for editors with `media.approve`; others get their own copy, so another user's row is never handed out), ClamAV scan with the image rules (infected = refused + audited; unavailable = only with `MEDIA_ALLOW_UNSCANNED`; other errors = refused). Stored on the public disk (`podcast/<uuid>/…`), served by nginx with Range support. The form sends large files in 4 MB parts with a progress bar (`POST /admin/podcast-audio`); buttons are disabled with "Uploading… please keep this page open" during any upload. Cover kept / audio kept after a failed save.
- **Public**: `/podcast` hub (cover, title, date, duration, inline player, feed link), "Podcast" in the navigation (`/sections/podcast` → 301), episode pages with an accessible `<audio controls preload="metadata">`, duration, download link, show notes, `PodcastEpisode` + `AudioObject` structured data; "Latest podcast" strip on the front page (episodes no longer appear in the news blocks); episodes in the article sitemap; CSP states `media-src 'self'`.
- **Podcast feed** `/podcast/feed.xml`: RSS 2.0 with iTunes tags (author, owner, image, category News, explicit, type, per-episode duration/episode/season/image) and `podcast:guid`; enclosure with length and type; only visible, indexable episodes; ETag/304; empty while the site is not indexable.
- **Publisher settings → Podcast**: title, description, artwork (approved, square, ≥ 1600 px; default `public/brand/podcast-artwork.jpg`, 3000 × 3000, from `resources/brand/make_podcast_art.py`), contact email (default: editorial email).
- **Migration** `2026_12_04_000100_podcast`: table `podcast_audios`; `articles.audio_id` (FK, null on delete), `episode_number`, `season_number`, `explicit`; section "Podcast" added if missing (rollback removes it only while empty).
- **Deployment**: Dockerfile `PHP_MAX_EXECUTION_TIME=300` (also nginx's FastCGI timeout; the final part of a 300 MB upload is scanned in that request). `deploy/docker-compose.yml`: ClamAV `CLAMD_CONF_StreamMaxLength=310M`, `CLAMD_CONF_MaxFileSize=310M`, `CLAMD_CONF_MaxScanSize=400M` — production clamd currently refuses streams over 100 MB, so episodes above 100 MB are refused until this is applied in Coolify. Upload body limits unchanged (parts are 4 MB).
- Tests: `tests/Feature/PodcastTest.php` (37 tests, real form posts and part uploads, fixtures in `tests/fixtures/audio/`); Playwright: axe and overflow on `/podcast`, feed link. Full suite 217 tests (1 skipped, as before), Larastan clean.

## Unreleased — 2026-12-01 (branch `fix/publishing-cover-choice`)

- **Fix: the owner could not publish.** Production evidence: one `POST /admin/articles` at 23:51:45 UTC (302 back to the form, no article, no new media), then `POST /admin/media/1/approve`. Media #1 was staged with complete details, but the editor's cover list only offered approved images, so the same file was attached again and refused as "already in the library (media #1)"; nothing was saved.
- Cover list now offers every image the form accepts (approved, plus staged images the user may use). Attaching a file that is already in the library reuses that image (missing details completed, never overwritten; approved when the user may approve). Authors still cannot use someone else's staged image.
- **One-page publishing** (single-editor mode): "Publish now" and "Save draft" buttons on the article form; "Publish now" publishes a brand-new article on the first submit (approval recorded through `ArticleWorkflow`). Cover details never block there: empty alt text uses the headline, credit and licence default to "The Naija Mirror" / "Own photo" (prefilled, editable). With independent approval on, the details stay required.
- Plain-English validation messages; after a failed save the stored cover stays selected, or the form says the file must be chosen again. Confirmation messages say where the article stands (published, draft, ...).
- Tests: `PublishWithCoverTest` (replays the incident), `OnePagePublishingTest`.

## Unreleased — 2026-11-30 (branch `docs/handover-2026-11-30`, docs only)

- `docs/HANDOVER.md`: where things stand, how to release and roll back, what was done on 2026-11-30, open items. `CLAUDE.md` status points to it. Runbook: health watch now alerts after two failing runs in a row.

## Released 2026-11-30 19:25 UTC — `sha-567ab9db4f3c` (PRs #7 and #8)

- Footer pages and launch readiness (entries below) released to staging, then production, with the release script (backup first, 3 migrations, smoke test). Rollback: `sha-127a560e5f89`.
- Operations after the release (server, not in the image): contact-form alerts to `newsroom@` switched on and tested; 16 addresses deliver to `newsroom@`; public contact addresses set; reverse DNS set; permanent 301 from http and `www` to `https://thenaijamirror.com`; health watch emailing `newsroom@`; restore drill (46 tables, all row counts match). Details: `docs/infrastructure/README.md` §§ 9, 10, 10a.

## Unreleased — 2026-11-30 (branch `ops/headers-monitoring-records`)

- nginx: pages no longer send `X-Content-Type-Options` twice (`fastcgi_hide_header` drops the app's copy; nginx's remains on every response). Tested in a throwaway container; takes effect with the next image release.
- Runbook and changelog updated for the 2026-11-30 release and the operations above.

## 2026-11-30 — launch readiness (PR #8, released in `sha-567ab9db4f3c`)

- **Brand**: official logo integrated (transparent light and dark variants, masthead, footer, newsroom), favicon set, web manifest, default share image, social images, email header; generator in `resources/brand/make_brand.py`.
- **Front page**: live strip, lead, latest, "Most read this week" from real human views, featured, section blocks shown only when they have stories, no duplicates, configurable section order, `home-mid` ad slot, welcome panel when nothing is published. Cache key versioned (`home:v2`).
- **Sharing** links on articles (no third-party scripts). **Sponsored** content type with sponsor name, disclosure, nofollow links, `AdvertiserContentArticle`, excluded from the news sitemap; **affiliate links** disclosure; **ads.txt** from settings.
- **Political database**: institutions and officeholder terms (current and historical) with the existing verification workflow; institution pages; offices on people's pages; search with filters.
- Larastan: trait and model types fixed; baseline 64 → 58 entries.
- Report: `docs/LAUNCH-READINESS.md`.

## 2026-11-30 — footer pages (PR #7, released in `sha-567ab9db4f3c`)

### Footer pages (spec: owner’s “Footer Pages and Public Information” handover)
- **About, Editorial policy, Corrections policy, Privacy notice**: standard texts in `resources/content/pages/*.md`, installed by migration `2026_12_03_000100_footer_pages` into settings that are empty (production: all four were empty). Existing text is never replaced; rollback removes only unchanged standard text. Pages show "Last updated".
- **Revision history** for every publisher setting (`setting_revisions`), visible in Publisher settings ("History"). The legal name is no longer required to save other settings.
- **Contact**: working form → newsroom inbox (Admin → Reader enquiries; permission `enquiries.manage` = owner, administrator, editor). Reference numbers, honeypot, 3/min and 10/h rate limit, no email sent, message text never logged. `enquiries:prune` (daily 03:15 UTC) deletes closed enquiries after 12 months, spam after 30 days.
- **Privacy notice** written from an audit of real processing (access logs, session/XSRF cookies, theme storage, aggregate view counts, contact form, newsletter, comments, click-to-load YouTube, Hostinger hosting, Cloudflare DNS only). Publisher identity and the new `contact.privacy_email` come from settings. `newsletter:prune-pending` (daily 03:20 UTC) deletes sign-ups never confirmed after 30 days.
- **Cookie settings** page `/cookies`: inventory of what is really used; no banner or switches while no analytics tag is configured; with GA4 configured, equal "Essential only" / "Allow analytics" choices and withdrawal that deletes `_ga` cookies.
- **RSS**: `/rss.xml` → `/feed.xml` (301); feed description per spec; ETag + 304 (changes when items are removed). **Political database**: `/political-database` → `/politics/data` (301), disclaimer, truthful empty state. `/cookie-settings` → `/cookies`.
- **Corrections**: "Report an error" opens the form on the Corrections category; new correction type "Retraction" shows a dated notice above the headline.
- Tests: `tests/Feature/FooterPagesTest.php` (17 tests); Playwright: footer links by keyboard, contact journey, no third-party requests on `/cookies`; axe on `/editorial-policy`, `/contact`, `/privacy`, `/cookies`.
- Open (owner): publisher legal name and address, privacy contact, hosting data-centre location, mail provider (production `MAIL_MAILER=log`: newsletter confirmations are not sent), Impressum/responsible-editor assessment, legal review of the policy texts. See `docs/FOOTER-PAGES.md`.

## Unreleased — 2026-11-30 (branch `infra/docker-coolify`, not deployed)

### Container deployment (Hostinger KVM 4 + Coolify)
- Added `Dockerfile` (PHP 8.4 FPM + Nginx, unprivileged, GD WebP/AVIF, intl, exif, bcmath; no automatic migrations), `.dockerignore`, `deploy/docker-compose.yml` (app, queue worker, scheduler, MariaDB 11.4, Redis 7.4, ClamAV; no host ports; resource limits) and `.github/workflows/image.yml` (build + push to GHCR after "Laravel checks" passes on `main`).
- Verified on the server in a throwaway stack (removed afterwards): image builds; all six services healthy; all migrations run on MariaDB 11.4; `/up`, `/`, `/sitemap.xml`, `/robots.txt` return 200; wrong Host header returns 400; ClamAV reachable; Redis serves cache, queue and sessions. The GitHub workflow has not run yet.
- Server platform, inventory and runbook: `docs/infrastructure/README.md`.
- Open: GHCR pull access on the server, Coolify project and secrets, domain and DNS, staging, off-site backups and a restore drill, alerting, pinning the actions in `ci.yml` to SHAs (`image.yml` is pinned and builds only pushes to `main` of this repository). No public launch without owner sign-off.

## 2.0.0-rc — 2026-11-30 (branch `upgrade/production-foundation`, not deployed)

### Phase 0 — baseline (defects found and fixed)
- **Tests could not run**: `mockery/mockery` was missing from `require-dev`; all 7 original tests errored. Added; the original 7 now pass (adapted to new helpers).
- **Security headers missing on error responses** (404/419/500): headers middleware moved to the global stack.
- **Out-of-range pagination returned empty 200 pages**: now 404; listings with no content are `noindex`.
- **Search** passed raw `%`/`_` into `LIKE`: escaped. Search is rate-limited and `noindex`.
- **No branded error pages**: added DB-independent 403/404/410/419/429/500/503 pages.
- **Theme flash** on load: synchronous `theme-init.js` applies the saved theme before paint.
- Cross-database bugs found while testing: `FLOOR()` unavailable on SQLite (sitemap sharding); MariaDB refused a migration rollback (FK reused an index); boolean columns written as `NULL` from unrefreshed models. All fixed with tests.
- `composer.lock` generated and committed; `composer audit`: no advisories (2026-11-30).

### Phase 1 — newsroom
- Roles: owner, administrator, editor, author, fact-checker, analyst; ability matrix + `ArticlePolicy`; hierarchy rules for staff management.
- Invitation-only onboarding; mandatory TOTP MFA with recovery codes; per-account lockout; session revocation (password change, role change, deactivation, "sign out everywhere").
- Workflow: draft → review → approved (independent, bound to content hash) → scheduled/published → archived (410). Embargoes, fact-check sign-off, signed 48-hour preview links, bulk actions, editorial calendar.
- Revisions with field-level change summary; rollback as a new revision preserving publication time; atomic compare-and-swap concurrency.
- Structured-text editor (CommonMark subset, escaped HTML, toolbar, image picker, server preview).
- Media library: private staging, MIME sniffing, pixel limit, ClamAV hook, metadata-stripping re-encode, AVIF/WebP/JPEG derivatives, approval requiring alt text, credit, licence.
- Tags and topic pages; section management; author profiles (slug URLs, bio, links); corrections timeline and public corrections page; source records with verification; live coverage with timestamped updates; fact-check verdicts.
- Publisher settings (identity, contacts, policy pages) feeding About/Contact/Policy pages and Organization markup.
- Hash-chained, append-only audit log with verification command and JSONL export.
- Political database module: countries, parties, people, legislation with stage timeline, elections with results; provenance and named verification required before publication; no seeded data.

### Phase 2 — SEO and performance
- NewsArticle/Opinion/Analysis/Background/LiveBlogPosting + BreadcrumbList + NewsMediaOrganization + ClaimReview JSON-LD; ProfilePage for authors; WebSite on home.
- Sitemap index with id-range shards, image entries, pages and politics shards; news sitemap (48 h / 1,000); RSS with atom:self, creator, category.
- Managed redirects (301/302/410) with loop detection, resolved only on 404; archived articles 410.
- SEO audit page (titles, descriptions, duplicates, thin content, missing sources, images, orphans, broken internal links, site identity gaps).
- Versioned content cache with stale-while-revalidate; cached navigation; responsive `<picture>` with width/height; MySQL FULLTEXT search.

### Phase 3 — audience and analytics
- First-party per-article request counts with heuristic automated-traffic split; analytics page with date ranges, definitions, freshness, CSV export (formula-injection safe).
- Read-only Google Search Console + GA4 Data API integration (PKCE OAuth, encrypted token, queued idempotent ingestion, backfill, run log). **Built, tested against faked APIs only, not connected.**
- Consent manager; GA4 tag only after consent and only if configured.
- Newsletter double opt-in, signed unsubscribe, suppression list, no enumeration (mail transport = log until a provider is approved).
- Pre-moderated comments (off by default), first-party ad placements.

### Phase 4 — release preparation
- `docs/DEPLOYMENT.md`, `docs/SECURITY.md`, `docs/ARCHITECTURE.md`, updated `docs/ACCEPTANCE.md`, `docs/VERIFICATION.md`.
- Trusted hosts/proxies, HSTS switch, `.env.production.example`, scheduler, CI (PHP 8.3/8.4 × SQLite/MariaDB, Larastan, audit, rollback round-trip, Playwright + axe).

### Independent review
- NM-REV-1 reported 0 critical, 0 high, 4 medium (confirmed) and 6 low findings; fixed with regression tests (see docs/SECURITY.md). Three follow-up edges from an automated commit review also fixed.

### Open
See `docs/ACCEPTANCE.md`. Notably: CI never run (no remote), no deployment, Google/mail/ads not connected, manual accessibility audit, restore drill, legal texts, Larastan baseline (78 typing entries).
