# Deployment runbook — The Naija Mirror

Status: **not deployed**. This runbook prepares a production deployment; nothing here has been executed against a real server. Container deployment on the shared Hostinger KVM 4 (Docker + Coolify) is documented in `docs/infrastructure/README.md`; it replaces the bare-metal layout in §§ 2–3 and 8. Every step marked **[Owner]** needs the owner's explicit approval before it happens (publishing the site, activating external services, spending money, DNS/TLS changes).

## 1. Target architecture

```
Internet ─▶ CDN / edge (optional) ─▶ Reverse proxy (nginx or Caddy, TLS) ─▶ PHP-FPM 8.4 (Laravel)
                                                                     ├─ MariaDB 11.4+ / MySQL 8.4 (primary data)
                                                                     ├─ Redis 7 (cache, sessions, queues)
                                                                     ├─ Queue worker (supervisor/systemd)
                                                                     ├─ Scheduler (cron every minute)
                                                                     └─ ClamAV clamd (upload scanning, localhost:3310)
```

- Document root is **`public/`** only. Never serve the project root.
- One server is enough to launch; the app is stateless apart from `storage/` (shared between releases) and the database.
- Staging is a separate host with its own database, secrets and `SITE_INDEXABLE=false`, protected by HTTP auth or IP allow-listing at the proxy (robots/noindex is **not** access control).

## 2. Server prerequisites

| Component | Version / setting |
|---|---|
| PHP | 8.4 (8.3 minimum) with extensions: mbstring, dom, xml, curl, gd (with WebP + AVIF), exif, fileinfo, intl, pdo_mysql, sodium, zip, redis (phpredis), opcache |
| Database | MariaDB 11.4 LTS or MySQL 8.4; `utf8mb4` / `utf8mb4_unicode_ci`; InnoDB |
| Redis | 7.x, password set, bound to localhost |
| ClamAV | clamd listening on 127.0.0.1:3310, signatures updated by freshclam |
| Web server | nginx ≥ 1.24 or Caddy 2 |
| OS user | dedicated `naija` user; PHP-FPM pool runs as it; `storage/` and `bootstrap/cache/` writable by it only |

Verified in this repository: PHP 8.3.33 locally; MariaDB **13.0.2** locally (tests and migrations); CI matrix runs PHP 8.3 and 8.4 against SQLite and MariaDB 11.4 (CI has not yet been run — see §10).

## 3. Directory layout (zero-downtime releases)

```
/srv/naija-mirror/
  releases/<release-id>/       # each deploy, git checkout of a tagged commit
  shared/.env                  # production secrets, chmod 600
  shared/storage/              # logs, private uploads, public media derivatives
  current -> releases/<id>     # atomic symlink switch
```

`releases/<id>/storage` is a symlink to `shared/storage`; `releases/<id>/.env` symlinks to `shared/.env`.

## 4. First-time setup

1. Create the database and user (least privilege: the app user needs DML + DDL on its own schema only).
2. Copy `.env.production.example` to `shared/.env`, fill every `CHANGE_ME`. Generate the key with `php artisan key:generate --show` and paste it. Keep `SITE_INDEXABLE=false`, `SITE_HSTS=false`.
3. Deploy the first release (section 5) with `--seed` on the migrate step **only if** you want the default section list; the seeder never creates sample articles outside local/testing.
4. Create the first owner: `php artisan mirror:staff you@example.com --role=owner`. Sign in at `/login` and enrol the authenticator. Invite everyone else from **Staff & access**.
5. Complete **Publisher settings**: legal name, address, contacts, logo, About, Editorial policy, Corrections policy, Privacy notice. The SEO audit lists what is missing.

## 5. Release procedure

```bash
set -euo pipefail
REL=/srv/naija-mirror/releases/$(date -u +%Y%m%d%H%M%S)-$(git rev-parse --short HEAD)
git clone --depth 1 --branch <tag> <repo> "$REL"
cd "$REL"
ln -s /srv/naija-mirror/shared/.env .env
rm -rf storage && ln -s /srv/naija-mirror/shared/storage storage
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
php artisan migrate --force            # take a database backup immediately before (section 7)
php artisan storage:link
php artisan optimize                    # config, routes, views, events cached
ln -sfn "$REL" /srv/naija-mirror/current
sudo systemctl reload php8.4-fpm
php artisan queue:restart
curl -fsS https://<host>/up            # health check must return 200
```

Set `ASSET_VERSION` in `.env` to the release id so browsers fetch new CSS/JS.

### Rollback

1. Point `current` back to the previous release and reload PHP-FPM; `php artisan queue:restart`.
2. Migrations are additive in this release. If a later release must undo a migration, run `php artisan migrate:rollback --step=N` **only after** restoring confidence from a backup; every migration in `database/migrations` has a tested `down()` (round-trip verified on MariaDB 13.0.2 and SQLite).
3. Never roll back by restoring an old database over new content without the editor-in-chief's sign-off: it erases published corrections.

## 6. Web server configuration (nginx example)

```nginx
server {
    listen 443 ssl http2;
    server_name CHANGE_ME.example;
    root /srv/naija-mirror/current/public;
    index index.php;
    client_max_body_size 16m;            # matches MEDIA_MAX_UPLOAD_KB
    ssl_certificate     /etc/letsencrypt/live/CHANGE_ME/fullchain.pem;
    ssl_certificate_key /etc/letsencrypt/live/CHANGE_ME/privkey.pem;

    location / { try_files $uri $uri/ /index.php?$query_string; }
    location ~ \.php$ {
        fastcgi_pass unix:/run/php/php8.4-fpm-naija.sock;
        fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
        include fastcgi_params;
        fastcgi_hide_header X-Powered-By;
    }
    location ~* ^/(assets|storage)/ { expires 30d; add_header Cache-Control "public, immutable"; try_files $uri =404; }
    location ~ /\.(?!well-known) { deny all; }
}
server { listen 80; server_name CHANGE_ME.example; return 301 https://$host$request_uri; }
```

The application already sends CSP, X-Frame-Options, nosniff, Referrer-Policy, Permissions-Policy and COOP. **HSTS**: enable `SITE_HSTS=true` only after HTTPS works for every host name, including `www`. Set `TRUSTED_PROXIES` to the proxy/CDN addresses so client IPs and HTTPS detection are correct.

## 7. Backups and restore drill

This is the plan, not what runs today: the live site has only the hosting provider's copies of the whole server (docs/infrastructure/README.md § 8).

- Database: nightly `mariadb-dump --single-transaction --routines --events naija_mirror | gzip | age -r <recipient>` to off-server storage; keep 30 daily + 12 monthly. Also run before every migration.
- Files: `shared/storage/app/private` (originals) and `shared/storage/app/public` (derivatives), synced nightly to off-server storage.
- Audit log: `php artisan audit:export` (JSON Lines with hashes) to an independent bucket weekly; configure `audit_exports` disk (S3-compatible requires `league/flysystem-aws-s3-v3`).
- **Restore drill (before launch, then quarterly)**: restore the latest dump into a scratch database, point a staging copy at it, run `php artisan audit:verify` and open three articles and the newsroom. Record date, duration and result in `docs/OPERATIONS-LOG.md`. **Not yet performed.**

## 8. Processes

```
# crontab for user naija
* * * * * cd /srv/naija-mirror/current && php artisan schedule:run >> /dev/null 2>&1
```

Scheduled: `articles:publish-due` (every minute), `audit:verify` (02:30 UTC daily; failure logs a critical security event), `analytics:sync` (06:15 UTC, no-op until Google is connected), `queue:prune-failed`.

Queue worker (systemd): `php artisan queue:work redis --sleep=3 --tries=3 --max-time=3600`, `Restart=always`.

## 9. Monitoring

- Uptime check on `/up` and on the homepage (expect 200, < 2 s).
- Alert on: `storage/logs/security-*.log` entries `security.auth.locked`, `security.audit_chain_broken`, `security.staff.role_changed`; failed jobs > 0; disk > 80 %; backup job failures.
- Core Web Vitals: targets LCP ≤ 2.5 s, INP ≤ 200 ms, CLS ≤ 0.1 at p75. **No field data exists yet**; measure with Search Console CrUX once live and with Lighthouse on staging. These are targets, not measured results.

## 10. Launch gates (all must be evidenced; see docs/ACCEPTANCE.md)

1. CI green on the release commit (has not run yet: the repository has no remote).
2. Owner approval of: hosting provider and cost, domain/DNS, TLS, mail provider, any analytics/ads activation, legal texts.
3. Restore drill done; monitoring alerts tested.
4. Staging soak with real staff accounts and MFA; penetration test or independent security review of the deployed stack.
5. Real content with licensed images; publisher identity complete; SEO audit has no `error` items.
6. Only then: `SITE_INDEXABLE=true`, `SITE_HSTS=true` → submit sitemap in Search Console.

## 11. Integrations (disabled until approved) **[Owner]**

- **Google Search Console + GA4 Data API (read-only)**: create an OAuth client (Web) in the owner's Google Cloud project; authorised redirect `https://<host>/admin/integrations/google/callback`; set `GOOGLE_CLIENT_ID/SECRET`, `GOOGLE_SEARCH_CONSOLE_PROPERTY` (e.g. `sc-domain:example.com`), `GOOGLE_GA4_PROPERTY_ID`. Owner connects from **Integrations**; the refresh token is stored encrypted with `APP_KEY`. Rotating `APP_KEY` requires reconnecting.
- **GA4 measurement tag** (`GA4_MEASUREMENT_ID`): loads only after a visitor accepts analytics cookies. Enabling it also requires adding `https://www.googletagmanager.com` to `script-src` and `https://*.google-analytics.com` to `connect-src` in `App\Http\Middleware\ResponseHeaders`, and updating the privacy notice.
- **Email provider** for newsletters and invitations: choose an approved provider, set `MAIL_MAILER=smtp` and credentials; configure SPF, DKIM, DMARC. Campaign sending is not built yet.
- **Ad networks**: not integrated. First-party placements only.

## 12. Supply chain

- `composer.lock` and `tests/e2e/package-lock.json` are committed; `composer audit` runs in CI.
- Every GitHub Action in `.github/workflows/` is pinned to a full commit SHA with its release in a comment (SEC-M3);
  `tests/Feature/WorkflowPinningTest.php` fails on a moving tag. To update one, look up the release's commit
  (`git ls-remote --tags https://github.com/<owner>/<action>`) and change SHA and comment together. Dependabot or
  Renovate could propose these updates; not enabled.
- The production image build (`image.yml`) uses its own build-cache scope, `production-image`, which no other
  workflow reads or writes (SEC-M3).
