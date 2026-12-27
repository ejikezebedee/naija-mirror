# Hosting platform — Hostinger KVM 4 (inventory and runbook)

Last verified: 2026-11-30. This file is the source of truth for the server; update it whenever the server changes.
The platform is shared by several sites. The Naija Mirror is the first one; nothing here is specific to it except § 6.

## 1. Server inventory

| Item | Value |
|---|---|
| Provider / plan | Hostinger VPS **KVM 4** (4 vCPU, 16 GB RAM, 200 GB NVMe, 16 TB traffic), Frankfurt |
| Hostname | `srv1159488.hstgr.cloud` (hPanel VPS id 1159488) |
| IPv4 / IPv6 | `145.223.117.153` / `2a02:4780:41:8328::1` |
| OS | Ubuntu 22.04.5 LTS, kernel 5.15.0-204 (after 2026-11-30 upgrade + reboot) |
| SSH | `ssh kvm4` from the owner's PC (alias in `~/.ssh/config`, key `~/.ssh/hostinger-kvm4`) |
| SSH host key | ED25519 `SHA256:P18FpKROtsk9RcUq1eyoBzOHe0Z59sCOgKNTQzfowEw` — accepted on first use; **still to be confirmed** from the hPanel web console with `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` |
| Not this server | `31.97.152.43` (an older entry in `~/.ssh`) is a different machine outside this Hostinger account. Never deploy to it. |
| hPanel backups | Weekly (Hostinger default), 2 snapshots/backups listed on 2026-11-30 |

State before this work (2026-11-30): blank server — no websites, databases, Docker, or firewall. Nothing needed preserving.

## 2. Architecture

```
Internet ──► 80/443 ──► Traefik (coolify-proxy) ──► each site's app container (private Docker network per site)
                                                     ├─ site database (MariaDB/Postgres) — no host port
                                                     ├─ site cache/queue (Redis)        — no host port
                                                     └─ site workers / scheduler / extras
Owner PC ──SSH tunnel──► Coolify dashboard (127.0.0.1:8000 on the server, blocked from the internet)
GitHub Actions ──► builds + tests ──► ghcr.io image (sha-<commit>) ──► Coolify pulls and deploys
```

**Decision (2026-11-30): Coolify v4 as the single management layer, with its bundled Traefik proxy.**

| Option | Verdict |
|---|---|
| Coolify (chosen) | One system covers every dashboard need: sites, CPU/RAM/disk, container health and logs, start/stop/restart, domains + automatic Let's Encrypt, deployment history and rollback, scheduled database backups to S3-compatible storage, new sites from Git/images/compose. Uses ~0.6 GB RAM. Risk: Coolify had several serious security advisories in 2025–26, so its dashboard is **never exposed to the internet** (SSH tunnel only) and it is kept updated. |
| Hostinger Docker Manager | Start/stop/logs for compose projects inside hPanel only; no deployment history, rollback, backups, or domain management. Would duplicate Coolify. Not used. |
| Traefik alone | Excellent proxy (Coolify already runs it) but no dashboard, backups, or deployment history — would need several extra tools glued together. |
| Nginx Proxy Manager | Proxy + certificates only; overlaps Traefik. Not used. |

Each site is one **Coolify project** with **production** and **staging** environments. Each environment is an independent Docker Compose stack with its own network, volumes, secrets, and resource limits, so one site's deploy, restart, or rollback never touches another.

## 3. What is installed (and why)

| Component | Version | Purpose | Verified |
|---|---|---|---|
| Ubuntu updates | all applied 2026-11-30, rebooted | security | `apt list --upgradable` = 0 |
| unattended-upgrades | 2.8 | automatic security updates (`/etc/apt/apt.conf.d/20auto-upgrades`) | config present |
| Swap | 4 GB `/swapfile`, swappiness 10 | memory headroom | `swapon --show` |
| fail2ban | distro | bans IPs after 5 failed SSH logins in 10 min, for 1 h (`/etc/fail2ban/jail.d/sshd.local`) | `fail2ban-client status sshd` |
| OpenSSH | hardened via `/etc/ssh/sshd_config.d/00-hardening.conf` | keys only; root by key only (Coolify manages the host over SSH as root) | password login refused in test |
| UFW | enabled | allow 22/tcp, 80/tcp, 443/tcp, 443/udp; deny other inbound | `ufw status` |
| Docker Engine + Compose | 29.10.1 / v5.8.1, official apt repo (key `9DC8 5822 9FC7 DD38 854A E2D8 8D81 803C 0EBF CD88`) | container runtime; logs capped 10 MB × 3 per container (`/etc/docker/daemon.json`) | `docker run hello-world` |
| docker-private-ports.service | local | drops internet traffic to ports 8000/6001/6002 in the `DOCKER-USER` chain (IPv4+IPv6). Needed because Docker-published ports bypass UFW. Script: `/usr/local/sbin/docker-private-ports.sh` | `curl` from outside times out |
| Coolify | v4.7.10, in `/data/coolify` | dashboard, deployments, backups; containers `coolify`, `coolify-db`, `coolify-redis`, `coolify-realtime`, `coolify-sentinel` (metrics) | all healthy |
| Traefik | via `coolify-proxy` | domain routing + HTTPS on 80/443 | answers 503 until a site is routed |

The Coolify installer script used is kept at `/root/install/coolify-install.sh` (sha256 `e882a112…324b3a`, 1252 lines, read before running).

## 4. Directory layout on the server

| Path | Contents |
|---|---|
| `/data/coolify/source/` | Coolify's own compose files and `.env` (contains Coolify's secrets — root only, never copy out) |
| `/data/coolify/applications/<uuid>/` | each deployed app/compose stack (managed by Coolify — do not edit by hand) |
| `/data/coolify/proxy/` | Traefik configuration (managed by Coolify) |
| `/data/coolify/backups/` | local database copies made until 15 December 2026; no new ones |
| `/var/lib/docker/volumes/` | persistent data (databases, uploads) as named Docker volumes |
| `/root/install/` | installer scripts and logs |
| `/root/build/` | scratch area for test builds (safe to delete) |

## 5. Opening the dashboard (owner)

The dashboard is reachable **only** through an SSH tunnel from the owner's PC:

```powershell
ssh -N -L 127.0.0.1:8000:127.0.0.1:8000 -L 127.0.0.1:6001:127.0.0.1:6001 -L 127.0.0.1:6002:127.0.0.1:6002 kvm4
```

Then open <http://localhost:8000>. Close the window to end the tunnel.

**Coolify API (enabled 2026-11-30, owner-approved):** reachable only from `127.0.0.1` inside the `coolify` container (`instance_settings.allowed_ips = 127.0.0.1`; requests from the host network get 403). Token `server-cli: staging setup` with abilities read/write/deploy (no `read:sensitive`, so the API never returns secret values) is stored root-only in `/root/.coolify-api-token`; helper `/root/bin/coolify-api METHOD PATH [< json]`. Revoke in Coolify → *Keys & Tokens* at any time. Root account created by the owner on 2026-11-30; public registration is off (`instance_settings.is_registration_enabled = false`). Turn on two-factor login under *Profile*.

## 6. Site: The Naija Mirror

Files in this repository:

| File | Role |
|---|---|
| `Dockerfile` | production image: `serversideup/php:8.4-fpm-nginx` (unprivileged `www-data`, port 8080) + intl, gd (WebP+AVIF), exif, bcmath; Composer `--no-dev`; config/route/view/event caches built at container start; **migrations never run automatically** |
| `.dockerignore` | keeps `.env`, `.git`, tests, docs and local storage out of the image |
| `deploy/docker-compose.yml` | the stack Coolify runs: `app` (web), `worker` (queue), `video-worker` (video conversion, queue connection `redis-video`, one job at a time, 1 CPU / 1 GB), `scheduler` (`schedule:work`), `mariadb` 11.4, `redis` 7.4 (password, AOF, 512 MB, no eviction), `meilisearch` v1.59.0 (search ranking, master key `MEILI_MASTER_KEY` per site in Coolify, analytics off, 0.5 CPU / 512 MB, volume `meili-data`, no health check), `clamav` (upload scanning). No host ports; resource limits per service. Coolify holds its own copy: server copies `/root/naija-mirror-<env>-compose.yml` are sent with `/root/bin/coolify-api PATCH /services/<uuid>` (`docker_compose_raw`, base64) |
| `.github/workflows/image.yml` | after **Laravel checks** passes on `main`: build, push `ghcr.io/ejikezebedee/naija-mirror:sha-<12>` and `:main`, smoke-test the pushed image |

Verified on the server 2026-11-30 (throwaway stack `nm-test`, removed afterwards): image builds (928 MB); PHP 8.4.28 with all required extensions; GD WebP + AVIF true; all 6 services healthy; `migrate --force` ran every migration on MariaDB 11.4; `/up`, `/`, `/sitemap.xml`, `/robots.txt` → 200; unknown Host header → 400; clamd answers `PONG` from the app; cache/queue/session on Redis. Idle memory: app/worker/scheduler ~50 MB each, MariaDB ~115 MB, ClamAV ~950 MB.

Done 2026-11-30: GHCR image is public (inherited from the public repo; anonymous pull verified), Coolify project + staging, domain, secrets. Still open: production environment, scheduled off-site backups (§ 8).

### 6.1 First deployment (to do, owner approval needed before the site is public)

1. In Coolify: **Projects → New → "The Naija Mirror"**, environments `production` and `staging`.
2. Add resource → **Docker Compose** with the content of `deploy/docker-compose.yml` (the repository is public; staging was created through the API, see § 10).
3. Environment variables (Coolify stores them encrypted; never commit them): `APP_KEY` (`php artisan key:generate --show`), `APP_URL`, `TRUSTED_HOSTS`, `HEALTHCHECK_HOST`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `REDIS_PASSWORD` (random, e.g. `openssl rand -hex 24`), `APP_TAG=sha-<commit>`.
4. Domain on the `app` service: `https://<domain>:8080` (Traefik serves 443 and forwards to 8080). Point the domain's DNS A/AAAA records at `145.223.117.153` / `2a02:4780:41:8328::1`.
5. Post-deployment command (service `app`): `php artisan migrate --force` — only after a fresh database backup (§ 8).
6. Keep `SITE_INDEXABLE=false`, `SITE_HSTS=false` until the launch gates in `docs/DEPLOYMENT.md` § 10 are evidenced and the owner signs off.

### 6.2 Routine deploy, rollback

- Deploy: set `APP_TAG` to the new `sha-…` tag → **Deploy**. Coolify records the deployment; the health check on `/up` must pass.
- Rollback (code): set `APP_TAG` back to the previous `sha-…` tag → **Deploy**. Images are immutable, so this is exact.
- Rollback (schema): only via a migration's `down()` after a backup is confirmed, or by restoring the provider's copy (a release makes no copy of its own since 15 December 2026, § 8). Every migration has a tested `down()` (see `docs/VERIFICATION.md`).

## 7. Adding another website

1. New Coolify project (e.g. "ZÉMIRAL"), environments `production` + `staging`.
2. Pick the resource type: Git repository (Dockerfile/Nixpacks), prebuilt image, Docker Compose, or a one-click service; databases as separate Coolify database resources or inside the compose file.
3. Give it its own secrets, a domain on its web service, resource limits, and a backup schedule.
4. Never publish ports to the host; if a site truly needs a non-HTTP port, add it to UFW **and** check it is not in the `DOCKER-USER` drop list.
5. Record the site in § 10 below.

## 8. Backups and disaster recovery

| Layer | State |
|---|---|
| Hostinger weekly VPS backup | on (Hostinger default). Daily backups are a paid hPanel upgrade ($12/mo) — owner decision |
| Database backups (per site) | **none of our own since 15 December 2026**, when the local nightly copy (§ 10) was stopped; the weekly backup above is the one that counts. Own off-site copies are still open |
| Uploads (`storage-app` volume) | **open** — encrypted off-site copy (restic to the same bucket) to be set up with the bucket |
| Restore drill | local restore of the production dump tested 2026-11-30; a full off-site restore drill is still open |

## 9. Security summary and monitoring

- SSH keys only; fail2ban; UFW 22/80/443; dashboard ports dropped from the internet; databases and Redis never published; containers run unprivileged where the image allows (the Naija Mirror app runs as `www-data`).
- Secrets live in Coolify (encrypted in its database) or root-only files; never in git, logs or chat.
- Log rotation: Docker 10 MB × 3 per container; Laravel logs to stderr (visible in Coolify) plus the `security` channel file in the `storage-logs` volume (90 days).
- Monitoring: Coolify server metrics (CPU/RAM/disk via Sentinel), container health checks, and hPanel graphs.
- **Health watch (since 2026-11-30):** `/root/bin/naija-mirror-watch` runs from root's crontab every 5 minutes and emails `newsroom@` when a problem is seen on two runs in a row (so a release restart or a container still starting does not alarm) and once when everything recovers. Checks: `https://thenaijamirror.com/up` answers 200; the production containers (`app`, `worker`, `video-worker`, `scheduler`, `mariadb`, `redis`, `clamav`) and `mailserver` are healthy and `meilisearch` is running (added 2026-12-01; previous script `/root/bin/naija-mirror-watch.bak-20261201-stage3`); disk under 85 %; mail queue under 20; a successful production backup in the last 26 hours; certificates for the site and `mail.` valid for 14+ days. State in `/var/lib/naija-mirror-watch/`, log `/var/log/naija-mirror-watch.log`. Test the alert path with `NM_WATCH_TEST=1 /root/bin/naija-mirror-watch` (sends a test alert; the next normal run sends the recovery). Limits: it runs on the same server and sends through the local mail server, so it cannot report the server itself being down or the mail server failing; an outside uptime check remains open.
- Open hardening: confirm the SSH host key fingerprint (§ 1); add hPanel network firewall rules (22/80/443) as a second layer; enable Coolify 2FA; pin the actions in `ci.yml` to commit SHAs (`image.yml` is pinned and only builds pushes to `main` of this repository, never fork PRs).

## 10. Sites on this server

| Site | Coolify project | Domains | State |
|---|---|---|---|
| The Naija Mirror | `The Naija Mirror` (`yyq0uvqb4ew2gpyxuea4orja`): envs `production`, `staging` | `thenaijamirror.com` (public, **indexed since 2026-11-30**), `www.` → 301 to the bare domain, `staging.` (password-protected) | **production + staging running** since 2026-11-30, image `sha-567ab9db4f3c` (footer pages + launch readiness, PRs #7 and #8, released 2026-11-30 19:25 UTC; rollback `sha-127a560e5f89`) |

### Production (owner go-ahead 2026-11-30)
- Coolify service `naija-mirror-production` (`hrqivekvguedt1qcbt9ykqey`) in environment `production`, domains `https://thenaijamirror.com` and `https://www.thenaijamirror.com` (port 8080). Compose = `deploy/docker-compose.yml` plus three Traefik labels (`nm-www-redirect`, regex redirect www → bare domain, permanent, path and query kept). Server copy: `/root/naija-mirror-production-compose.yml` (root-only).
- Separate secrets from staging, generated on the server, stored only in Coolify. `TRUSTED_HOSTS=thenaijamirror.com`. **`SITE_INDEXABLE=true` since 2026-11-30 (owner request):** robots.txt allows crawling (except /admin, /login, /search, /preview/, /invitations/, /newsletter/) and lists both sitemaps; pages send `index,follow`; private pages keep `X-Robots-Tag: noindex`. Staging stays `noindex` + basic auth. `SITE_HSTS=false` — owner decision. Note: public pages are cached with stale-while-revalidate, so the first request after toggling indexing may still show the previous state.
- Database: 10 migrations, 22 sections seeded, no sample content, no staff accounts yet. Create the owner (with a real email) with `ssh -t kvm4 "docker exec -it app-hrqivekvguedt1qcbt9ykqey php artisan mirror:staff <email> --role=owner"`.
- Releases use `restart`, which is not zero-downtime (~30–40 s observed). Acceptable before launch; revisit before traffic.
- Image headers: since `sha-5d259c53b8f2` the base image's nginx `security.conf` is replaced (`deploy/nginx/security.conf`, PR #4), so page security headers come only from the app. Pages sent `X-Content-Type-Options` twice (nginx's server-level header plus the app's); `fastcgi_hide_header` now drops the app's copy so each response carries it once (tested 2026-11-30 in a throwaway container: pages 1×). Known: images (base image `performance.conf` locations set their own headers) do not get `nosniff`.
- **HTTP → HTTPS (since 2026-11-30):** `/data/coolify/proxy/dynamic/naija-mirror-https.yaml` (hand-managed, priority 1000) answers plain-http requests for `thenaijamirror.com` and `www.` with a **301** straight to `https://thenaijamirror.com` (one hop, path and query kept). Coolify's own http routers use a shared temporary redirect; other sites and `staging.` keep that. Let's Encrypt http challenges are unaffected. Delete the file to go back.

### Releasing (since 2026-11-30)
- Always: `ssh kvm4 /root/bin/naija-mirror-deploy <staging|production> sha-<12 hex>` — staging first, production only with the owner's OK.
- The script: (1) makes no local backup (since 15 December 2026): the provider's recovery point is checked before; (2) sets `APP_TAG` and restarts the Coolify service; (3) waits until all six containers were started after the release began, run the new image and are healthy — otherwise stops without migrating; (4) `php artisan migrate --force`; (5) checks `/up`. Log: `/var/log/naija-mirror-deploy.log`.
- Rollback: run the script with the previous tag (see the log). Schema rollbacks only after confirming a backup.
- Rollback of a release that contains the AI newsroom (branch `feature/newsroom-api`) only: before the script, run `docker exec app-<service id> php artisan newsroom:before-rollback`, then the same with `--confirm`. Older images cannot read a user with the role `ai_desk`; the command hands that account back. Details: `docs/newsroom/DEPLOYMENT-READINESS.md` §3.
- Restarts are not zero-downtime (~30–40 s).

### Local backups (2026-11-30, stopped on 15 December 2026)
- **History only:** these copies are not made any more. § 8 says what there is today.
- `/root/bin/naija-mirror-backup` (bash, `pipefail`; counts `CREATE TABLE` with `grep -c` and refuses empty dumps — `grep -q` caused false failures on larger dumps via SIGPIPE, fixed 2026-11-30) runs from root's crontab at **02:15 UTC**: database dump + `storage-app` volume tarball for production and staging into `/data/coolify/backups/naija-mirror-<env>/` (root-only), 14-day retention, log `/var/log/naija-mirror-backup.log`.
- Restore tested 2026-11-30: latest production dump loaded into a throwaway `mariadb:11.4` container → 42 tables, 22 sections, 10 migrations.
- **Restore drill script** `/root/bin/naija-mirror-restore-drill` (run by hand): takes a fresh backup, loads the newest production dump into a throwaway `mariadb:11.4` container with no network (deleted afterwards), compares the table list and every table's row count with the live database, and unpacks the uploads and mail archives. Run 2026-11-30 20:18 UTC after the release: 46 tables match, 53 rows, 0 mismatches, latest migration `2026_12_03_000300_political_institutions_offices`; uploads archive empty (no uploads yet); mail archive 131 files incl. accounts. Result line in `/var/log/naija-mirror-backup.log`.
- These copies live on the **same server**: they protect against mistakes and bad releases, not against losing the server. Off-site copies remain open (§ 8).

### Staging (2026-11-30)
- Coolify service `naija-mirror-staging` (`drtqdwmqqdam7nuregtbkpny`) in environment `staging`; compose = `deploy/docker-compose.yml` plus one Traefik label adding HTTP basic auth (`nm-staging-auth`, bcrypt hash only). Server copy: `/root/naija-mirror-staging-compose.yml` (root-only).
- Basic-auth login (user `staging`) is in `/root/naija-mirror-staging-basic-auth.txt` (root-only): `ssh kvm4 cat /root/naija-mirror-staging-basic-auth.txt`.
- Secrets (`APP_KEY`, `DB_PASSWORD`, `DB_ROOT_PASSWORD`, `REDIS_PASSWORD`) were generated on the server with `openssl rand` and stored only in Coolify (encrypted). `SITE_INDEXABLE=false`, `SITE_HSTS=false`, MFA required, `MEDIA_ALLOW_UNSCANNED=false`, `MAIL_MAILER=log`.
- Containers: `<service>-drtqdwmqqdam7nuregtbkpny` (app, worker, scheduler, mariadb, redis, clamav), all healthy. Certificate: Let's Encrypt, auto-renewing.
- Database: pre-migration dump in `/data/coolify/backups/naija-mirror-staging/` (root-only); 10 migrations ran; sections seeded. **Scheduled off-site backups are still open** (§ 8).
- Create a staff account (interactive, the person sets their own password): `ssh -t kvm4 "docker exec -it app-drtqdwmqqdam7nuregtbkpny php artisan mirror:staff you@example.com --role=owner"`. Further staff join by invitation from the newsroom.
- Deploy a new image: `echo '{"data":[{"key":"APP_TAG","value":"sha-<12>","is_literal":true}]}' | /root/bin/coolify-api PATCH /services/drtqdwmqqdam7nuregtbkpny/envs/bulk` then `/root/bin/coolify-api POST /services/drtqdwmqqdam7nuregtbkpny/restart`; run `php artisan migrate --force` in the app container after a fresh dump when the release has migrations.

### DNS (2026-11-30)
- Domain `thenaijamirror.com` registered at **GoDaddy** (registrar only; only the nameservers are changed there). No email on the domain. DNSSEC off (no DS record).
- DNS hosted at **Cloudflare** (owner's account, Free plan). Assigned nameservers: `bill.ns.cloudflare.com`, `bristol.ns.cloudflare.com` — to be set at GoDaddy (Nameserver ändern → eigene Nameserver). Zone status stays *pending* until then.
- Records (proxy **off**, "DNS only", so Traefik on the server can obtain Let's Encrypt certificates): `@`, `www`, `staging` → A `145.223.117.153`, AAAA `2a02:4780:41:8328::1`.
- Before Cloudflare proxying (orange cloud) is switched on later: set SSL/TLS mode to **Full (strict)** and restrict origin 80/443 as needed.

## 10a. Email (self-hosted, since 2026-11-30)

The owner chose to run mail on this server instead of an email provider. Details and commands: `/root/mailserver/README.md` on the server.

- **docker-mailserver 16.0.1** in `/root/mailserver` (plain `docker compose`, not Coolify): Postfix, Dovecot IMAP, Rspamd (spam filter and DKIM signing), Fail2ban. Memory limit 1.5 GB, about 130 MB in use at idle.
- `mail.thenaijamirror.com`, IPv4 only. Ports 25, 465, 587 and 993 are published by Docker; ufw lists them for reference.
- TLS: Traefik obtains the certificate through a file route (`/data/coolify/proxy/dynamic/naija-mirror-mail.yaml`), and the mail server reads it from `acme.json`.
- Mailboxes: `no-reply@` (used by the website) and `newsroom@` (owner). Aliases to `newsroom@` (16): postmaster, abuse, hostmaster, webmaster, dmarc, privacy, tips, corrections, editor, advertising, info, contact, editorial, press, legal, jobs (the last six added 2026-11-30). Owner reads `newsroom@` in a mail app: IMAP `mail.thenaijamirror.com:993` TLS, SMTP `:587` STARTTLS.
- Contact-form alerts: Publisher settings `notifications.enquiries_email = newsroom@` (2026-11-30); public contact addresses set to editor@, corrections@, tips@, privacy@.
- DNS in Cloudflare: `A mail`, `MX 10 mail`, SPF `v=spf1 ip4:145.223.117.153 mx ~all`, DKIM `mail._domainkey`, DMARC `p=none` with reports to `dmarc@`. Tighten to `-all` and `p=quarantine` after a few weeks of clean DMARC reports.
- Website: `MAIL_MAILER=smtp`, `MAIL_HOST=mail.thenaijamirror.com`, `MAIL_PORT=587`, `MAIL_USERNAME=no-reply@…`, `MAIL_PASSWORD` (Coolify only), `MAIL_FROM_ADDRESS=no-reply@…`. These are mapped in `deploy/docker-compose.yml` and take effect when the production service restarts.
- Reverse DNS: IPv4 `145.223.117.153` → `mail.thenaijamirror.com`, set in hPanel (VPS 1159488 → Settings → IP address) 2026-11-30; authoritative answer confirmed the same evening (resolver caches hold the old name for up to 24 h). IPv6 PTR stays `srv1159488.hstgr.cloud` (mail is IPv4 only).
- `newsroom@` password set by the owner 2026-11-30 (change: `ssh -t kvm4 docker exec -it mailserver setup email update newsroom@thenaijamirror.com`).
- Backups: the local nightly copy was stopped on 15 December 2026; the mail is in the provider's copy of the whole server.
- Deliverability: a new self-hosted server has no sending reputation. Send low volumes at first and watch the DMARC reports and spam placement.

## 11. Troubleshooting

| Symptom | Check |
|---|---|
| Site 502/503 | Coolify → resource → Logs; `docker ps` health; is the domain set on the `app` service with port 8080? |
| App returns 400 | Host not in `TRUSTED_HOSTS` |
| HTTPS certificate missing | DNS must already point at the server; Traefik logs: `docker logs coolify-proxy` |
| Uploads stay "unscanned" | `clamav` health (first start downloads signatures, several minutes) |
| Can't SSH in | hPanel → VPS → Web console (works without our key); check `fail2ban-client status sshd` |
| Dashboard unreachable | Tunnel running? `docker ps` shows `coolify` healthy? |
| Disk filling | `docker system df`; `docker builder prune` (safe); Coolify → Server → Cleanup |
