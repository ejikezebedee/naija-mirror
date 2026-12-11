# Automated newsroom v2: deployment readiness

Written 2026-12-11 for branch `feature/newsroom-api`, commit `3d6d0c4` (base `main` = `c3a616e`).
**Deployed: NOT DEPLOYED.** Nothing in this file has been done on staging or production yet.
Test evidence: `TEST-EVIDENCE.md`. Risks: `SECURITY-ASSESSMENT.md`. Daily running: `OPERATIONS.md`.

Each item has three columns: is it built, how was it checked, and is it live.

## 1. What is built

| ID | Item | Implemented | Verified how | Deployed |
|---|---|---|---|---|
| NR-REL-01 | Newsroom API `/api/newsroom/v1` with three token roles | yes | PHP suite, SQLite and local MariaDB 13.0.2 (web answers simulated) | NOT DEPLOYED |
| NR-REL-02 | Server gates G1–G8, duplicate check, auto-pause, limits, kill switch | yes | PHP suite; local end-to-end trials with real sources (`TEST-EVIDENCE.md` §2) | NOT DEPLOYED |
| NR-REL-03 | Commons photo import (licence, size, scaled copies, scan) | yes | PHP suite (Commons simulated); local trials with real Commons. ClamAV path **not verified** | NOT DEPLOYED |
| NR-REL-04 | Owner screen Admin → Newsroom desk, reader AI notice | yes | PHP suite; one published page checked on the local site | NOT DEPLOYED |
| NR-REL-05 | Audit chain row lock, with a fallback until its migration runs | yes | two-session test on local MariaDB | NOT DEPLOYED |
| NR-REL-06 | `newsroom:before-rollback` command | yes | PHP suite | NOT DEPLOYED |
| NR-REL-07 | 3 migrations: `users.is_system`, `articles.ai_generated`, newsroom tables, `audit_chain_locks` | yes | PHP suite on SQLite and MariaDB 13.0.2. **Not run on MariaDB 11.4** (production's version) | NOT DEPLOYED |
| NR-REL-08 | PC plugin v2 (runner, guard, agents) | yes | 89/89 node tests (fake API: simulation); `claude plugin validate` passed with 3 warnings; 5 local trial runs, 2 stories published locally | not installed on the owner's task (task still runs v1) |

## 2. Release order

Do the steps in this order. Each step has an owner. Nothing here may be started by Claude without the owner's words for that step.

| Step | What | Who | Status |
|---|---|---|---|
| 1 | **Merge.** Merge the pull request only when the owner names it and says to merge. | owner (or Claude on the owner's words) | not done; no pull request named yet |
| 2 | **Staging.** After "Laravel checks" and "Production image" pass on GitHub: `ssh kvm4 /root/bin/naija-mirror-deploy staging sha-<12>`. The script backs up first and stops if the backup fails, waits until the six containers are healthy on the new image, **then** runs `php artisan migrate --force`, then checks `/up` (`docs/infrastructure/README.md` §6, "Releasing"). | Claude or owner | not done |
| 3 | **Production.** Same command with `production`, only after the owner's explicit yes for this release. | owner's yes | not done |
| 4 | **Server setup** (production, inside `app-hrqivekvguedt1qcbt9ykqey`; staging: `app-drtqdwmqqdam7nuregtbkpny`) | owner's yes | not done |
| 4a | Create the system account: `ssh kvm4 docker exec app-hrqivekvguedt1qcbt9ykqey php artisan newsroom:account` (creates "The Naija Mirror Newsroom", role `ai_desk`, cannot sign in; safe to run twice). Converting the old editor account instead (`--convert=2`, report first, then `--confirm`) also marks its old stories as written by AI; v1 currently acts as that account, so do it only after step 5. | owner's yes | not done |
| 4b | Switch the desk on: Admin → Newsroom desk → switch on. This sets the database setting `newsroom.ai_enabled`, which wins over `NEWSROOM_AI_ENABLED`. Note: `NEWSROOM_AI_ENABLED` is **not** listed in `deploy/docker-compose.yml`, so setting it in Coolify alone would probably not reach the app (compose changes are outside the release script). | owner | not done |
| 4c | Confirm `NEWSROOM_INDEPENDENT_APPROVAL` is `false`: the owner screen and `GET /status` show it, or `php artisan config:show newsroom` in the app container. `deploy/docker-compose.yml` defaults it to `true`, and that default has **not** been checked against Coolify. If it is `true`, every AI story stops at "review". Changing it affects the whole site (see open decision D6). | owner | not checked Checked 2026-12-11 (read-only `printenv` in the running containers): production `app-hrqivekvguedt1qcbt9ykqey` (image `sha-dd125820138a`) has `NEWSROOM_INDEPENDENT_APPROVAL=false`; staging `app-drtqdwmqqdam7nuregtbkpny` has `true`, so on staging AI stories stop at "review". |
| 5 | **Owner's PC.** | owner | not done |
| 5a | The owner runs `newsroom-plugin\runner\install-tokens.ps1` **himself**. Parameters: `-Server` (default `kvm4`), `-Container` (default `app-hrqivekvguedt1qcbt9ykqey`, production), `-TokenDir` (default `%USERPROFILE%\.naija-mirror\tokens`), `-Days` (1–3650, default 90). It makes three tokens on the server and saves them DPAPI-encrypted; the tokens are never shown. It prints the renewal date. | owner only | not done |
| 5b | Point the Windows task "Naija Mirror newsroom" at v2: `powershell.exe -NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File "<repo>\newsroom-plugin\runner\newsroom.ps1"`, time limit 23 hours (`OPERATIONS.md`). Until then the v1 task stays. On 2026-12-11 it still starts `naija-mirror-ai-desk\newsroom.ps1` (v1) daily at 07:00, time limit 72 hours. | owner | not done |
| 6 | **First-run watch.** Run the task once by hand. Read `newsroom-runs.log` and `NEWSROOM-LOG.md` in the desk folder; check Admin → Newsroom desk (packages, gate reports, refusals, pause state); open each published story and check headline, sources, the AI line and the photo credit. Watch the next scheduled run the same way. | owner with Claude | not done |

Notes on the release:
* Migrations run only after the new containers are healthy. In that short window the new code runs on the old database. The audit logger has a fallback for the missing `audit_chain_locks` table. Pages that read the new columns (`users.is_system`, `articles.ai_generated`) have no such fallback and may fail for those seconds. Not tested; watch it on staging.
* A trial run against staging: staging is behind a password (Traefik basic auth). The runner sends only its Bearer token, so the password check would probably stop it. Not tried. `install-tokens.ps1` for staging needs `-Container app-drtqdwmqqdam7nuregtbkpny` and its own `-TokenDir`, or it overwrites the production token files.

## 3. Rollback

| Step | What | Status |
|---|---|---|
| R1 | Find the previous tag in `/var/log/naija-mirror-deploy.log`. Per `docs/HANDOVER.md` it is **`sha-dd125820138a`**. | not needed yet |
| R2 | **First**, on the server: `php artisan newsroom:before-rollback` (shows what it would do), then `php artisan newsroom:before-rollback --confirm`. The older image does not know the role `ai_desk`. The command gives a converted account its former role back (from the audit record) and turns a created account into an inactive reader; each change is audited (`newsroom.account_released`). From then on the newsroom API answers `no_account`. | tested in the PHP suite only |
| R3 | Run the release script with the previous tag: `ssh kvm4 /root/bin/naija-mirror-deploy production sha-dd125820138a`. | not needed yet |
| R4 | Switch the PC task back to v1 (or switch it off). With the API gone, v2 runs would stop at `no_account`. | not needed yet |
| Undo R2 | If the rollback does not go ahead: `php artisan newsroom:account` (created account) or `php artisan newsroom:account --convert=<id> --confirm` (converted one). | — |

Caution: the older image has no AI notice. AI stories published by v2 would then show without "This story was written by AI…" (the notice is new in this branch, `c57fcf9`). Decide whether to unpublish them before rolling back. Not tested.

## 4. Open owner decisions

| ID | Decision | Facts |
|---|---|---|
| D1 | **Editorials and opinion.** Should the AI write house editorials? | Built: kind `opinion` is allowed only as a house editorial, headline starting "Editorial:", with the neutrality checklist (`ARCHITECTURE.md` §5.4, deviation 7). |
| D2 | **The unapproved-cover rule.** | Built: the editorial workflow now refuses an unapproved cover image on **any** story going public, also stories by people (`ARCHITECTURE.md` deviation 9). This changes how staff work. |
| D3 | **The strict G4 rule for vague words and number words.** | In the local trials G4 caused 13 check refusals; 12 of them were words such as "one", "two", "three", "several", "few", "majority", and at least two "one"s were not counts (`TEST-EVIDENCE.md` §2). Stricter means fewer stories; looser means more risk of unsupported numbers. |
| D4 | **Verifier strictness against daily yield.** | In the trials the verifier failed 7 of 10 valid verdicts; 2 stories were published in 5 runs. No standard has been lowered; one revision round per story was added (`0b62dcf`). |
| D5 | **`claude setup-token` before about 2027-01-09**, so the PC's Claude sign-in does not expire mid-run. | The date comes from the coordinating session; this file has no other source for it. `OPERATIONS.md` explains the sign-in problem. |
| D6 | **`NEWSROOM_INDEPENDENT_APPROVAL` for the whole site** (found while writing this file). | Automatic publishing needs `false`. The same switch decides the four-eyes rule for people's articles, ads, newsletters, datasets, videos and political records. Production value not checked (`SECURITY-ASSESSMENT.md` NR-R9). Checked 2026-12-11 (read-only `printenv` in the running containers): production `app-hrqivekvguedt1qcbt9ykqey` (image `sha-dd125820138a`) has `NEWSROOM_INDEPENDENT_APPROVAL=false`; staging `app-drtqdwmqqdam7nuregtbkpny` has `true`, so on staging AI stories stop at "review". |
| D7 | **Does v1 keep running until the release?** (found while writing this file) | The scheduled task still runs v1 (root SSH, `--dangerously-skip-permissions`), next run 2026-12-12 07:00 (`SECURITY-ASSESSMENT.md` NR-R7). |

## 5. Not verified (keep visible)

Production; staging; ClamAV scanning of Commons photos; a run started by Windows Task Scheduler with v2; the real `install-tokens.ps1` against the server; MariaDB 11.4; a correction or retraction filed end to end.
