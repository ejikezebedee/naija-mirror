# Claude Code engineering handover — The Naija Mirror

## Status (2026-11-30)
Phases 0–3 are implemented on branch `upgrade/production-foundation` and Phase 4 is documented; nothing is deployed. Read `CHANGELOG.md` (what changed), `docs/ACCEPTANCE.md` (what is evidenced vs open), `docs/VERIFICATION.md` (commands and results), `docs/ARCHITECTURE.md` (decisions). Rules that still apply: all article writes go through `App\Services\Editorial\ArticleWorkflow`; every new permission goes into `App\Enums\Role::PERMISSIONS`; no new Larastan baseline entries; no external service or indexing without owner approval. Local toolchain notes: PHP extensions and Composer for this machine live in `../.toolchain` (outside the repo).

The original phase plan follows for reference.

You are continuing an existing Laravel 13 application, not creating a replacement. Preserve Authority Press visual design, light/dark/system modes, brand name, multi-category taxonomy and Politics as a flagship hub. Do not claim any test is passing until executed. No deployment or external service activation without the project owner's approval. Do not store production secrets in source or logs.

## Phase 0 — establish runnable baseline (first)
1. Inspect README, composer.json, routes, migrations, views and acceptance document. Install PHP dependencies and extensions, resolve Composer, commit lockfile. Run `composer audit`, `vendor/bin/phpunit`, `php artisan route:list`, `php artisan view:cache`, and browser journeys. Fix actual defects; test both SQLite and intended production database. Record command outputs and failures. Check Blade XML templates, middleware behavior on errors, date handling, concurrency and escaping. No broad architecture rewrite.
2. Test responsive and keyboard layouts, dark mode persistence, rendering, contrast and screen reader flow. Compare public and admin UI with `design-preview.html`. Add E2E tests and CI for real browser. No analytics claims from sample data.

## Phase 1 — newsroom completeness
- Introduce fine-grained authorization policies for owner, administrator, editor, author, fact-checker, analyst. Enforce review approvals, draft ownership and embargo. Add MFA/recovery, secure session revocation and staff invitation. Auth and permission audit, alerting, retention and append-only offsite audit. Use revision-based concurrency with atomic compare-and-swap and tests for both databases. Provide rollback as new revision; preserve original publication time.
- Add rich text structured editor (sanitized allowlist, no unsafe HTML), headings, links, inline images, captions, media credits, real alt text, media uploads to private staging then public approved assets (MIME verification, size limits, malware scanning, EXIF removal, derivatives WebP/AVIF). Add tagging, category CRUD, editorial calendar, bulk operations, scheduled publication events and preview permissions. Implement author bios, editorial contacts, corrections timeline, publisher profile, source links with verification records.
- Politics: country hubs, political profiles, parties, legislation tracker, election data and official source provenance; live reporting and fact-check workflows. Keep reported facts, analysis and opinion distinct. No invented election data; no automated claims presented as verified. No personalized political persuasion.

## Phase 2 — technical SEO and performance
- Google Search Essentials and Article schema: https://developers.google.com/search/docs/essentials and https://developers.google.com/search/docs/appearance/structured-data/article . Add BreadcrumbList, publisher identity and real author URL/profile; ensure content/schema match. Validate rich results on staging with indexing protected. No guarantee of top ranking.
- Sitemap index with incremental shards, news sitemap limits, canonical pagination, redirects with cycle detection, meaningful 404/410, duplicate detection, noindex for empty pages, image sitemap where appropriate, hreflang only after translated routes exist, RSS validation. Add SEO audit UI, internal linking and topic clusters without automated keyword stuffing. Ensure accurate timestamps and content freshness.
- Redis queues/cache, scheduled aggregation, CDN, cache invalidation and stampede prevention, eager loading, DB indexes/full text or Scout. Audit Core Web Vitals with real user and lab data: LCP <=2.5s, INP <=200ms, CLS <=0.1 at p75 as targets (not measured results). Make third-party scripts consent-aware; no fingerprinting. Monitor DB writes and cache interactions with analytics.

## Phase 3 — analytics and business modules
- Search Console API read-only OAuth; verify property and encrypt credentials, queue ingestion, rate limits, backfill, show date ranges, clicks/impressions/CTR/average position and source freshness. GA4 Data API with consent/privacy review and clear attribution. Do not send account or visitor data without authorization. Integrate revenue only with approved providers and age-appropriate inventory. Implement aggregate analytics dashboards, export and audit retention; prevent fake or placeholder metrics in production.
- Add newsletters with double opt-in, unsubscribe and suppression, compliant mail provider; moderated reader engagement with abuse protections and youth-safe privacy defaults; ads with placement controls and no tracking before consent; subscriptions only if separately approved. Accessibility WCAG 2.2 AA verification.

## Phase 4 — release
- Deployment architecture: public root, TLS/HSTS after HTTPS verified, reverse proxy/trusted hosts, production DB, backups with tested restore, encrypted secrets, MFA, dependency pinning, migration rollback strategy, rate limiting, observability, CSP and security tests. Staging authenticated and separate. Complete actual legal/publisher identity notices before launch. No launch before owner approval and acceptance evidence.

## Reporting
Maintain a short CHANGELOG with implemented vs planned modules, tests run, failures, open risks and next step. Treat the existing code as an initial implementation, not production certification. Prioritize a working secure publishing path over adding mock features.
