# The Naija Mirror

Independent news publishing platform: an Authority Press newspaper design (light, dark and system themes), multi-section publishing with Politics as the flagship hub, a political reference database, and a newsroom with editorial workflow, media library, SEO tooling and audience analytics.

**Status:** feature-complete foundation, tested locally on SQLite and MariaDB. **Not deployed and not production-certified.** See `docs/ACCEPTANCE.md` for what is evidenced and what remains, and `CHANGELOG.md` for what changed.

## Requirements
PHP 8.3+ (8.4 recommended) with mbstring, dom, xml, curl, gd (WebP/AVIF), exif, fileinfo, intl, pdo_sqlite and/or pdo_mysql, sodium, zip; Composer 2. Node 20+ only for the optional browser tests. No front-end build step: CSS/JS in `public/assets` are served as-is.

## Local start
```bash
cp .env.example .env
composer install
php artisan key:generate
touch database/database.sqlite
php artisan migrate --seed
php artisan storage:link
php artisan mirror:staff you@example.com --role=owner   # prompts for name and password
php artisan serve
```
Windows PowerShell: use `Copy-Item` for `cp` and `New-Item database/database.sqlite -ItemType File` for `touch`.

Open http://localhost:8000 and http://localhost:8000/login. On first sign-in you must enrol an authenticator app (TOTP). There are no default credentials. The seeder creates sections and, in local/testing only, clearly-labelled illustrative articles.

## Tests
```bash
vendor/bin/phpunit                          # SQLite in memory
vendor/bin/phpunit -c phpunit.mariadb.xml   # MariaDB on 127.0.0.1:3417 (edit to match your server)
vendor/bin/phpstan analyse                  # Larastan level 5 with baseline
cd tests/e2e && npm ci && npx playwright install chromium && E2E_BASE_URL=http://127.0.0.1:8000 npx playwright test
```

## Newsroom roles
Owner · Administrator · Editor · Author · Fact-checker · Analyst. Authors write and submit; a different editor approves the exact version; an editor publishes or schedules. See `docs/SECURITY.md` and the Staff page in the newsroom.

## Documentation
- `docs/DEPLOYMENT.md` — production architecture, release/rollback, backups, launch gates, integrations
- `docs/SECURITY.md` — threat model and controls
- `docs/ARCHITECTURE.md` — layout and design decisions
- `docs/ACCEPTANCE.md` — release checklist with evidence status
- `docs/VERIFICATION.md` — commands run and their results
- `docs/modules/POLITICS.md` — political database module
- `CLAUDE.md` — engineering handover

## Ground rules
Indexing (`SITE_INDEXABLE`) stays off, and no external service (Google, mail provider, ad networks) is activated, until the owner approves. No sample metrics or political data are fabricated: empty sources say "not connected" or "none".
