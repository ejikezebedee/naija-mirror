# The Naija Mirror — Laravel editorial foundation

Authority newspaper design · light/dark/system themes · multi-category publishing · Politics hub.

**Status:** Source implementation and standalone visual preview; not deployed or production-certified. This archive does not contain Composer dependencies or a lockfile. PHP syntax checks were possible, but Laravel integration tests require installation in a proper PHP environment. See `CLAUDE.md` and `docs/ACCEPTANCE.md`.

## Local start

Requires PHP 8.3+ (8.4 recommended), Composer 2, Laravel-required PHP extensions including mbstring, DOM/XML, cURL, PDO SQLite or MySQL, and writable storage/bootstrap cache. No npm build is needed; CSS and JS are served directly.

```bash
cp .env.example .env
composer install
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan mirror:staff editor@example.com --role=owner
php artisan serve
```

On Windows PowerShell replace `cp` with `Copy-Item` and `touch` with `New-Item database/database.sqlite -ItemType File` (if absent). Open http://localhost:8000 and /admin. The staff creation command prompts for a name and password. No default admin credentials. The seed content is explicitly marked as illustrative and is created only in local/testing environments when indexing is disabled. Do not deploy the local SQLite database. Preview `design-preview.html` at any time without PHP.

Run tests after installing dependencies: `vendor/bin/phpunit` (Windows: `vendor\bin\phpunit`). Generate and commit `composer.lock` after successful dependency resolution. CI runs tests and dependency audit; check current action versions and pin them by commit before production.

## Implemented source
- Public homepage, Politics + 10 topics, 11 other main sections, article and author pages, search, static policy placeholders.
- Session-based staff authentication, login throttling, role guard, CSRF forms, escaped article text, security headers, draft preview.
- Create/edit, draft/review/scheduled/published/archived states, feature flags, immutable slug, publication time in UTC, edit revision number, history snapshots and article-change audit.
- Request-time visibility: scheduled articles become public when due without a cron process. No separate promotion job; stored status remains scheduled. Both editors and owners currently have publication permissions. Review is a state, not enforced dual approval.
- Metadata, canonicals, article JSON-LD, Open Graph, XML sitemap/news sitemap, RSS, indexability flag and development-wide noindex. The main sitemap currently caps articles at 45,000 and news at 1,000; scale using a sitemap index and paginated generation.
- Aggregate article request counts by UTC date (not unique users, no bot filtering, no cookies for analytics). No connected Search Console/GA4 data. No external traffic sent by preview.

## Deployment blockers

Do not expose this edition as a production newsroom until acceptance gates are met: TLS, secret management, secure cookies, MFA and recovery, separate roles/publishing permissions, trusted hosts/proxies, cache and queue scaling, backups/restore, monitoring, legal pages, production media storage and scanning, security review, full tests, real content and SEO validation. `SITE_INDEXABLE=false` is deliberate. Robots/noindex do not constitute access control: protect staging with authentication at the server or network edge. When approved, use a fresh production database, production APP_URL, APP_ENV=production, APP_DEBUG=false, SESSION_SECURE_COOKIE=true and approved content; only then enable indexing. Document root must be `/public`, never the project root.

## Choices
Custom Blade administration (not Filament), lightweight CSS/JS (not Tailwind or Livewire), no external CDN or tracking by default. Local assets are original geometric illustrations, not news photographs. All content samples and preview metrics are fictional/illustrative. Brand colors and tagline are proposed defaults. See handover for deferred modules.

## Validation performed in the generation environment

See `docs/PHP-LINT.txt` and `docs/PREVIEW-TESTS.txt`. All 28 non-Blade PHP files passed `php -l`; preview JavaScript syntax and static page-link checks passed. Browser runtime validation was blocked by the browser environment's navigation policy. Composer was absent, network DNS resolution for Composer failed, and required PHP extensions/database drivers were missing. Therefore no Laravel runtime, migration, Blade compilation, database, or PHPUnit result is claimed. The first Claude Code milestone is to establish that baseline.
