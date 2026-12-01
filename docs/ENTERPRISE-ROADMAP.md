# Enterprise roadmap — from news blog to news organisation

Source: the owner's "Master" plan (`../Master.pdf`, 7 pages, received 2026-12-01) and the owner's instruction of the same day:
"Turn the entire platform to enterprise-grade news platform, no longer a blog."

## Ground rules

- **Build on the live site, no rewrite.** The plan lists Vue/Inertia/Tailwind/PostgreSQL/Fortify. The site already runs Laravel 13 +
  Blade + MariaDB + Redis in Docker/Coolify and is live. Rebuilding it on another stack would stop publishing for weeks and throw away
  tested security work (MFA, approvals, audit chain, media scanning). The plan itself says "retain the existing suitable database",
  "subject to existing application compatibility". Every module below is added to the current application. Interactive admin screens
  may use small Vue islands where they clearly help (homepage builder drag-and-drop).
- One stage = one branch and pull request, with tests on SQLite and MariaDB, Larastan clean and a real browser check. Every release
  needs the owner's approval.
- Anything that **spends money, needs an outside account, or carries legal duties** (payments, AdSense, AI providers, offsite storage,
  push providers) waits for the owner's decision. It is listed under "Owner decisions" and never switched on silently.
- Truthful data only: no invented election results, budgets or metrics. Accountability and election data carry official sources.

## The 30 modules: where each stands

| # | Module | Status today | Stage |
|---|--------|--------------|-------|
| 01 | Executive Dashboard | Overview page exists; no KPIs/finance | 1 |
| 02 | Editorial CMS | **Built**: articles, revisions, approvals, scheduling, embargo, one-page publishing | (templates: 2) |
| 03 | Newsroom Management | Staff + invitations; no desks/assignments | 1 |
| 04 | Breaking News | Live updates on stories; no breaking-alert manager | 1 |
| 05 | Homepage Builder | Automatic front page only | 1 |
| 06 | Investigation Centre | — | 3 |
| 07 | Fact-Checking | **Built**: verdicts, sources, corrections | — |
| 08 | Editorial Calendar | **Built**: calendar; assignments missing | 1 |
| 09 | Media Asset Management | **Built**: images + audio, scanning, licences/credits | (video: 3) |
| 10 | Podcast Studio | **Built**: episodes, RSS, player; series/transcripts missing | 2 |
| 11 | Video Studio | YouTube embeds only | 3 |
| 12 | SEO Intelligence | **Built**: audit, sitemaps, schema, redirects, Search Console import | — |
| 13 | AI Newsroom | — | Owner decision |
| 14 | Advertising Manager | Ad placements (house ads) only | 2 |
| 15 | Subscription Manager | — | Owner decision → 4 |
| 16 | Finance Centre | — | Owner decision → 4 |
| 17 | Newsletter Centre | Double opt-in subscribers; no campaign sending | 2 |
| 18 | Audience Analytics | **Built 2026-12-01**: first-party readers, sources, countries, devices, clicks, topics | — |
| 19 | Reader Management | Reader role exists; no reader accounts | 4 |
| 20 | Moderation Centre | Comments moderation; no complaints/appeals | 2 |
| 21 | Election Intelligence | **Built**: political database, elections, results with sources | — |
| 22 | Government Accountability | — | 1 |
| 23 | Data Journalism | — (dashboard SVG charts as a base) | 3 |
| 24 | Notification Centre | Email alerts to newsroom only | 2 |
| 25 | Localization | — | Owner decision |
| 26 | Distribution Centre | RSS, podcast feed, share links | 2 |
| 27 | Legal and Compliance | Privacy/cookies/corrections pages, retention jobs | 2 |
| 28 | Security Operations | **Built**: MFA, session revocation, hash-chained audit log | (passkeys: 3) |
| 29 | Infrastructure | Backups (local), health watch, queues | Owner decision (offsite) |
| 30 | System Configuration | **Built**: publisher settings, feature switches | — |

## Stages

**Stage 1 — Newsroom core (no outside services).**
Newsroom roles from the plan (Editor-in-Chief, Managing Editor, Section Editor scoped to sections, Journalist, Correspondent,
Contributor, Legal Reviewer, Multimedia Producer, Commercial Manager, Finance Manager, Moderator, Technical Administrator) mapped
onto `Role::PERMISSIONS`; desks and assignments with deadlines on the calendar; **Homepage Builder** (editors choose the lead,
top stories and section order, with drag-and-drop); **Breaking News** manager (site-wide breaking bar, live-blog flag, expiry);
**Government Accountability Centre** (public projects, budgets vs spending, promises, documents/evidence, moderated community reports,
accountability reports — every figure with an official source); **Executive Dashboard** (publishing output, audience KPIs, top
stories, newsroom workload).

**Stage 2 — Commercial and distribution (own systems).**
Advertising Manager for direct-sold campaigns (advertisers, campaigns, creatives with approval, the plan's standard sizes, scheduling,
budgets/impression caps, frequency caps, contextual targeting by section/tag, click tracking, reporting, invoices as records);
newsletter campaigns (templates, sending through our own mail server, sponsorship slots); podcast series, guests, transcripts and
sponsorship reads; moderation centre (complaints, appeals); notification centre (in-app + email); distribution (syndication feeds,
social post queue); legal/compliance register (rights, takedowns, retention); public read-only API v1 with documentation.

**Stage 3 — Depth.** Investigation centre (restricted, encrypted evidence store), data journalism (datasets + charts in stories),
video studio (uploads, captions, transcoding with FFmpeg), passkeys, search with Meilisearch (self-hosted container).

**Stage 4 — Money from readers (after owner decisions).** Reader accounts (bookmarks, preferences, reading history with consent),
memberships and entitlements (ad-free, exclusive reporting), payments (Paystack first), finance ledger with integer minor units,
signed webhooks, idempotency, refunds with approval, reconciliation and reports.

## Owner decisions (nothing here is switched on without them)

1. **Payments**: is the publishing company registered, and in which country? Paystack/Flutterwave need a registered business
   and the owner's merchant account; Stripe availability depends on the company's country. Card details are never stored by us.
2. **Google AdSense / Ad Manager**: needs the owner's Google account, a certified consent banner (CMP) for EU/UK readers and a
   privacy-notice update.
3. **AI newsroom**: which provider (for example Claude via the Anthropic API) and a monthly spending limit. AI output is always
   marked and reviewed by an editor; never published automatically.
4. **Offsite backups**: where (an S3-compatible bucket) and budget.
5. **Languages** for localization (for example Hausa, Yoruba, Igbo, Pidgin) and who translates.
6. **Push notifications** to phones: self-hosted web push (no outside provider) is the default proposal.
7. **Cloudflare in front of the site** (DNS proxy): free plan; changes how visitor addresses arrive (the app must then trust
   Cloudflare's header). Proposed for Stage 3.
