# Changelog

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
