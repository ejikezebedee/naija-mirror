# Automated newsroom: operations (v2)

How the daily AI newsroom runs, how to switch it on and off, and what to do when something goes wrong.
Owner decision (2026-12-11): stories are published automatically, without a person approving each one.

## How a daily run works

The Windows scheduled task "Naija Mirror newsroom" runs `newsroom-plugin\runner\newsroom.ps1` every day at 07:00 on the owner's PC.

| Step | Who | Can do | Cannot do |
|---|---|---|---|
| preflight | runner program (`nm-run.mjs`), research key | read desk status and recent stories | — |
| research | Claude (separate process) | search and read the web, write files in `run\<date>\work` | use a shell, hold any key, reach the website, write anywhere else |
| prepare | runner program, research key | import Commons photos, ask the site to check each story (`/packages/check`) | — |
| revise | Claude (separate process) | fix stories the check refused, in `run\<date>\work` | as for research |
| submit | runner program, research key | submit stories that passed the check, up to today's limit; keep a frozen copy | — |
| verify | Claude (separate process, fresh agent per story) | read the frozen story and its sources, write a verdict in `run\<date>\verify` | as for research; it never sees the research notes |
| publish | runner program, verify key then publish key | send the verdict, then publish | publish a story without a passing verdict from the verify key |
| corrections | Claude (separate process) | propose corrections for the desk's own stories of the last 7 days | as for research |
| corrections | runner program, publish key | file at most 5 corrections and 1 retraction a day | touch stories written by people |
| report | runner program | append the day's results to `NEWSROOM-LOG.md` | — |

The website re-checks everything (gates G1–G8 in `ARCHITECTURE.md`). The three keys are separate: the research key cannot verify or publish, the verify key cannot publish, and the publish key cannot submit.

## One-time setup (at release, by the owner)

1. Release the newsroom API to production (owner approval) and switch the desk on in **Admin → Newsroom desk** (or `NEWSROOM_AI_ENABLED=true`).
2. Create the newsroom's system account on the server: `php artisan newsroom:account` (or convert the existing account with `--convert=2 --confirm`, owner approval).
3. On the PC, run `newsroom-plugin\runner\install-tokens.ps1` in PowerShell. It creates the three keys on the server and saves them encrypted (Windows DPAPI) in `%USERPROFILE%\.naija-mirror\tokens`. The keys are never shown.
4. Create the desk folder `%USERPROFILE%\NaijaMirrorNewsroom` containing `NEWSROOM.md` (standing instructions) and `NEWSROOM-LOG.md`. It must not contain code, `.env` files or anything secret.
5. Point the scheduled task at the v2 runner:
   `powershell.exe -NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File "<repo>\newsroom-plugin\runner\newsroom.ps1"`
6. Run the task once by hand and read `newsroom-runs.log` and `NEWSROOM-LOG.md` in the desk folder.

## Stopping and resuming

* **Stop at once:** Admin → Newsroom desk → switch off. Every publish is then refused (423) until switched on.
* **Automatic pause:** after 5 refused packages in a row, or any retraction. Resume in Admin → Newsroom desk, or `php artisan newsroom:resume`.
* **Take a story down:** Admin → Newsroom desk → unpublish (the page answers 410 and the takedown is audited).
* **Revoke the keys:** `php artisan newsroom:token revoke <name>`; then run `install-tokens.ps1` again for new ones.

## When something goes wrong

| Symptom in `newsroom-runs.log` | Meaning | Action |
|---|---|---|
| `SIGN-IN PROBLEM` | the Claude sign-in on the PC expired | run `claude auth login` (or set up a long-lived token with `claude setup-token`) |
| `token is not installed` | the encrypted key files are missing | run `install-tokens.ps1` |
| `desk is switched off or paused` | the desk is off or paused | read the reason in Admin → Newsroom desk; resume if appropriate |
| `held: daily_limit` | today's limit was reached | nothing; the rest wait for tomorrow |
| many `REFUSED BY CHECK` lines | stories failed the site's checks | read the reasons in `NEWSROOM-LOG.md`; if one rule refuses good stories, adjust it in a reviewed change |

## Where things are

* Desk folder: `%USERPROFILE%\NaijaMirrorNewsroom` (`run\<date>\...` holds each day's files).
* Plugin: `newsroom-plugin\` (agents, skills, guard, runner).
* Server: `/api/newsroom/v1`, owner screen `/admin/newsroom-desk`, settings `config/newsroom_api.php`.
