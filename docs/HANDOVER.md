# Handover — start here

Last updated: **2026-11-30, 20:45 UTC**. Read this first in a new session, then `docs/infrastructure/README.md`
(server runbook) and `CHANGELOG.md`. Secrets are never in this file: it only says where they are.

## 1. Where things stand

| Area | State |
|---|---|
| Live site | https://thenaijamirror.com, image **`sha-5087ba334621`** (released 2026-11-30 20:35 UTC). Rollback: `sha-567ab9db4f3c`, before that `sha-127a560e5f89` |
| Staging | https://staging.thenaijamirror.com (password-protected, `noindex`), same image |
| Code | `main` = `5087ba3` (PR #9). PRs #7, #8, #9 merged and released. Nothing waiting to deploy |
| Content | No articles published yet (front page shows the "getting ready to publish" panel, which is correct). One test enquiry `NM-KJFSBDAT` in Reader enquiries (can be closed) |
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

## 6. Working rules for this project

- The owner merges, or tells Claude in plain words to merge ("Yes, you merge it"); the app's safety check blocks merges otherwise.
- Production releases, public changes, DNS, indexing, paid services and anything legal need the owner's explicit yes.
- All article writes go through `App\Services\Editorial\ArticleWorkflow`; new permissions go into `App\Enums\Role::PERMISSIONS`; no new Larastan baseline entries.
- Never print secrets. Where they live: Coolify (encrypted envs), `/root/mailserver/secrets/` and `/root/*.txt` on the server (root-only), `../.toolchain` locally.
- Explain things to the owner in plain language, step by step; the owner is not a server specialist.
