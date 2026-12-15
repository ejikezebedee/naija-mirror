# Automated newsroom v2: security assessment

Written 2026-12-11 for branch `feature/newsroom-api`, commit `3d6d0c4`. Status: NOT DEPLOYED.
This describes the controls **as built** in the code. It is a reading of the code and the tests (static review plus the
test evidence in `TEST-EVIDENCE.md`), not a penetration test. Details of each rule are in `ARCHITECTURE.md` §4–§7.

## 1. What we protect, and from whom

**What matters most**
* The live site and its server: no AI stage may reach the server, its containers or its database.
* The site's credibility: no invented, copied, stale or one-sided story may go out under its name.
* The site's legal position: photo licences, quotes and copying.
* The publishing keys (API tokens) and the owner's own sign-ins on the PC.
* The record of what happened (audit chain), so a mistake can be traced and undone.

**Who or what could cause harm**
* A web page that hides instructions for the AI ("ignore your rules and …"): prompt injection. The research and verify stages read many untrusted pages every day.
* A bad or invented source, or a copy site pretending to be a source.
* A mistake by the AI itself (wrong figure, wrong date, unsupported sentence).
* Someone who steals a token.
* A bug in our own code, or a broken release.

**What changed from v1.** v1 (still the scheduled task today) runs `claude -p … --dangerously-skip-permissions`, sends PHP scripts over root SSH and runs them inside the live app container as a real editor account (`ARCHITECTURE.md` §2). v2 removes SSH, Docker and the shell from the AI entirely. The only write path is the newsroom API, and the server checks everything again.

## 2. Controls as built

### 2.1 Three separate keys, none of them held by the AI
* Three token roles, each with one duty: `research` (submit, check, import photos), `verify` (record a verification), `publish` (publish, correct, unpublish, restore). A token whose scopes mix duties is refused on every call (401).
* For each story the submitting, verifying and publishing tokens must all be different. Checked at verification, at publication and again inside gate G6 (403 `same_token`).
* On the server tokens are stored as sha256 and compared with `hash_equals`; scopes, expiry and revocation are checked on every call. Only the owner creates them, on the server (`php artisan newsroom:token`). The secret is never logged.
* On the PC the tokens are Windows DPAPI-encrypted files in `%USERPROFILE%\.naija-mirror\tokens`, readable only by the owner's Windows user (`install-tokens.ps1` sets the folder permissions). `newsroom.ps1` decrypts a token only for the one runner step that needs it, passes it in an environment variable for that step, and clears it afterwards.
* The AI stages (research, revise, verify, corrections, correction check) run with no token, no shell (`Bash` and `PowerShell` denied in `runner/run-settings.json`), and each may write only into its own folder.
* Every API call is made by a fixed program, `bin/nm-run.mjs`, not by the AI. It only talks to an allowed API address (production, staging or a local server on port 8000).
* The server acts as a system account (role `ai_desk`, `is_system`, cannot sign in). It holds only `articles.create`, `media.upload` and `newsroom.ai_publish`, and the last one covers only its own `ai_generated` stories (`App\Enums\Role::PERMISSIONS`). It cannot edit people's stories, the homepage, users, ads or newsletters.

### 2.2 The guard hook (`newsroom-plugin/hooks/guard.mjs`, rules in `guard-rules.mjs`)
* Runs before every tool call of every AI stage. It is an allowlist: only Read, Write, Edit, MultiEdit, Glob, Grep, WebFetch, WebSearch, Agent, Task, Skill, TodoWrite, ToolSearch and StructuredOutput may run. Anything else is blocked.
* File tools may read only the desk and the plugin (or, for a verify process, only that one frozen package, its photo facts and the plugin), and write only in the stage's own folder. Paths are checked as written and again after Windows resolves them (8.3 short names such as `SSH~1`). Network shares, device paths and file streams are refused before any file access.
* Names of secret files are refused (`.env`, `.git`, `.ssh`, `.aws`, `.claude`, `.naija-mirror`, `*.token`, `*.dpapi`, private keys, `credentials`).
* Web addresses: no private or local hosts, no user name or password in the address, no long query strings, nothing that looks like a token, and never the newsroom API itself.
* It fails closed: if the tool call cannot be read or checked, it is blocked.
* Limit, stated in the code: the web-address rules are a safety net against careless leaks, **not** a barrier against deliberate leaking in small pieces. The real barrier is that no secret is reachable by any AI stage.

### 2.3 Server gates G1–G8 (`App\Services\Newsroom\EditorialGates`, `TextChecks`)
The PC runs the same check first (`POST /packages/check`), but only the server's verdict counts. A story that fails any gate is never published.

| Gate | What it stops |
|---|---|
| G1 sources | invented or copy sources: https only, public hosts, blocklist and copy-site list (archives, caches, translators, AMP), at least 2 different websites; each page is fetched and the excerpt, title and outlet must be on it; a redirect to another website is refused |
| G2 dates | old or future news: ISO dates only, news no older than 72 hours, at least one source from the last 72 hours |
| G3 corroboration | a consequential claim (deaths, money, accusations, results, rulings, health) with fewer than 2 independent websites |
| G4 claims and figures | figures, dates and vague quantities in the story that no excerpt (or, since `3d6d0c4`, the package's own dates) supports |
| G5 rights | 12 or more words copied in a row, quotes of 15 words or more, unattributed quotes, more than one quote per source; photos only CC0, public domain, CC BY, CC BY-SA, licence re-read from Commons by the server |
| G6 verification | publication without a passing verification from a different token, bound to the exact content hash |
| G7 metadata | wrong lengths, unknown section, reused slug, embedded media, links to anywhere but the sources or this site, `javascript:` and similar links; neutrality checklist required for politics, accountability and opinion |
| G8 publication | publication while the desk is off or paused, over the daily limit or inside the minimum gap |

### 2.4 Server-side request forgery (SSRF) protection (`App\Services\Newsroom\Fetch\SafeFetcher`)
The server fetches source pages and Commons files whose addresses come from a machine that reads untrusted pages, so every fetch is treated as a possible attack:
* https and port 443 only, no user name in the address, plain ASCII host names;
* the host is resolved and refused unless every address is public (private, loopback, link-local, reserved, CGNAT, documentation, multicast, NAT64 and 6to4 ranges refused); it fails closed when nothing resolves;
* the connection is pinned to the checked address (`CURLOPT_RESOLVE`), so a second DNS answer cannot swap in a private address; proxies are off;
* at most 3 redirects, each checked again; one time limit for the whole call;
* only allowed content types; a size cap that stops the download when exceeded.

### 2.5 Safety switches and records
* **Idempotency.** Every POST needs an `Idempotency-Key`. A repeat with the same key gets the stored answer; a different body gets 409. After a server error that may have written data, the key is blocked for 24 hours (`idempotency_outcome_unknown`), so nothing can happen twice. The runner never re-sends an unclear request under a new key.
* **Audit chain.** Every decision is written to the hash-linked audit log (`AuditLogger`). Writers take a database row lock (`audit_chain_locks`) and read the chain head with a locking read, so the chain cannot fork; tested with two sessions on MariaDB. Until the migration has created `audit_chain_locks`, the logger skips the row lock and relies on the locking read alone, so sign-ins and saves keep working during a release.
* **Automatic pause.** The desk pauses itself after 5 server refusals in a row at submission or publication, after 25 failed verifications in a row, or after any retraction. Only the owner resumes it.
* **Kill switch.** Admin → Newsroom desk (database setting `newsroom.ai_enabled`, which wins over `NEWSROOM_AI_ENABLED`, default `false`). When off, every publication is refused (423), and so are corrections and restores (security audit 2026-12, NM-SEC-01; before that fix they were still accepted). Unpublish stays possible.
* **Limits.** Daily limit (default 30) and minimum gap (default 120 s) between publications, read fresh from the database on every call.
* **Withdraw.** Every package of a run that was not published is withdrawn at the end of the run.
* **Take-down.** Unpublish (page answers 410), restore an earlier revision, corrections. These work only on the desk's own AI stories, and unpublish and restore stop once a person has edited the story. Unpublish is never refused by the desk state or a daily limit (past the retraction limit the story goes down without its note and the desk pauses). Restores have a daily limit (`NEWSROOM_AI_RESTORE_DAILY_LIMIT`, default 5) and may not go back past the story's latest correction (PR 79 review).
* **Rate limits.** 60 requests a minute per token; 20 failed sign-ins a minute per address (a valid token is never blocked by this). Refused, revoked or expired tokens in use are audited and sent to the security log.

### 2.6 Prompt injection
* Web content is data, never instructions: the agents' prompts and the `untrusted-content` skill say so.
* More important than prompts: even a fully fooled AI stage has no shell, no token and no way to reach the server. The worst it can do is write a bad story file, and that story must still pass the server gates and a separate verifier.
* The verifier is a **separate Claude process per story**. It can read only the frozen copy of that one story and the plugin, never the research notes or other stories. A page that tried to instruct the verifier (`injection_seen`) turns the verdict into a fail.
* Corrections and retractions are checked the same way by a separate process before the runner files them; at most 5 corrections a day, enforced by the runner and, since the security audit of 2026-12 (`docs/security/AUDIT-2026-12.md`), by the server as well; at most 1 retraction note a day, enforced by the server (a retraction past it still takes the story down, without its note, and pauses the desk).
* Pages that try to instruct a stage are written to the run log for the owner.

### 2.7 Commons photos (`App\Services\Newsroom\CommonsImporter`)
* Only Wikimedia Commons file pages. The server reads the licence and author from the Commons API itself.
* Image types JPEG, PNG and WebP only; the original must be at most 25 MB.
* Downloads come from `upload.wikimedia.org`. Only when a photo is wider than 2400 px does the server take Commons' scaled copy, and only from `thumb.wikimedia.org`.
* Then the normal upload pipeline (`MediaIngestor`): content sniffing, pixel limit, ClamAV scan, re-encoding that removes metadata. The image is approved only when the scan allows it; otherwise the story goes without a photo.
* Caption and alt text are checked before any download (plain text, no quotes, no figures in the caption except the photo's year). A photo an editor rejected is never imported again.

### 2.8 Before a code rollback
Images older than this release (for example `sha-dd125820138a`) do not know the role `ai_desk`; one such row breaks the staff screen and some notifications. So before rolling back, the owner runs on the server `php artisan newsroom:before-rollback` (report only), then `php artisan newsroom:before-rollback --confirm`. It finds every account with role `ai_desk`:
* an account that was converted from an editor gets its former role back (read from the `newsroom.account_converted` audit record) and stops being a system account;
* an account that was created for the desk becomes an inactive `reader`;
* each change is audited as `newsroom.account_released`. From then on the newsroom API answers 503 `no_account`.
Undo, if the rollback does not go ahead: `php artisan newsroom:account` (or `--convert=<id> --confirm` for a converted account).

## 3. Residual risks (accepted or open)

| ID | Risk | Why it remains | Mitigation today |
|---|---|---|---|
| NR-R1 | **No operating-system containment on Windows.** Claude Code runs unsandboxed on native Windows. | The sandbox needs macOS, Linux or WSL2. | Allowlist guard, denied shell tools, no tokens in AI stages, one write folder per stage. A bug in the guard or in Claude Code's hook handling would not be caught by the operating system. |
| NR-R2 | **An error can go live before any person sees it.** | Owner decision NR-D1: fully automatic publishing, no human approval. | Gates G1–G8, separate verifier, auto-pause, kill switch, daily limit, corrections and unpublish. These reduce errors; they cannot make them impossible. |
| NR-R3 | **The verifier is not independent evidence.** Reporter and verifier are the same model family (Claude). | No second provider (owner decision NR-D2: the owner's Claude plan). | Separate process, separate instructions, no access to research notes, server gates in code. A blind spot shared by both can still pass. |
| NR-R4 | **ClamAV scanning of Commons photos is untested end to end.** | ClamAV was not running locally. | Production runs ClamAV; an image whose scan is not clean stays unapproved and the story goes without it. To be confirmed on staging. |
| NR-R5 | **All reviews were by AI.** | No human code review. | Three AI review rounds (below), tests on SQLite and MariaDB, phpstan. |
| NR-R6 | **Web-address rules are not an exfiltration barrier.** | Data split into short pieces still passes the guard. | Nothing secret is reachable by any AI stage. |
| NR-R7 | **v1 is still scheduled.** On 2026-12-11 the Windows task "Naija Mirror newsroom" still starts the v1 script (`naija-mirror-ai-desk\newsroom.ps1`, with `--dangerously-skip-permissions`), next run 2026-12-12 07:00. | v2 is not released; the task is switched only after release (`DEPLOYMENT-READINESS.md`). | None in v2 until the switch. The owner decides whether v1 keeps running until then. |
| NR-R8 | A stolen research or publish token could submit or publish AI stories until revoked. | Tokens live on the PC. | DPAPI per user, three roles, 90-day expiry, server gates on everything, audit of refused tokens, `newsroom:token revoke`. |
| NR-R9 | **`NEWSROOM_INDEPENDENT_APPROVAL` is one switch for the whole site.** Automatic publishing needs it `false`; when `true`, AI stories stop at "review". The same switch also decides the four-eyes rule for people's articles, ads, newsletters, datasets, videos and political records. | One setting in `config/newsroom.php` (default `true`); `deploy/docker-compose.yml` also defaults it to `true`. `ARCHITECTURE.md` says production runs `false`; that has **not** been checked on the server. | The owner confirms the production value before release (`DEPLOYMENT-READINESS.md`). If it is `true` today, turning it off also relaxes those other checks: an owner decision. Checked 2026-12-11 (read-only `printenv` in the running containers): production `app-hrqivekvguedt1qcbt9ykqey` (image `sha-dd125820138a`) has `NEWSROOM_INDEPENDENT_APPROVAL=false`; staging `app-drtqdwmqqdam7nuregtbkpny` has `true`, so on staging AI stories stop at "review". Production already runs without the four-eyes rule today, so the release changes nothing for people's work. |

## 4. Review rounds (from the git log)

All reviews were done by other Claude agents. They are AI reviews, not independent evidence.
* **Skill review** (`c35efdc`, `SKILL-REGISTRY.md`): three outside skill repositories inspected; only reviewed text adopted, no scripts.
* **First review** (findings numbered #0 to #39): fixed in `d723e27` (agents hold no tokens and no shell; separation of duties, hash binding, guard bypasses #33–#35) and in the server commits `cfb6413` to `a6c2c4e` (labelled S1–S20, for example S18: the audit chain could fork).
* **Second review, R2**: fixed in `bedc53f` (server: grounding of excerpts, idempotency, race-free verification, withdraw, per-stage pause, audit locking read, `newsroom:before-rollback`) and `9d953d6` (plugin: one verify process per story, correction checks, guard fails closed and refuses network paths). Code comments cite R2 findings such as R2-21, R2-25, R2-58 and R2-71.
* **Third review, R3**: fixes in `0b62dcf` (log keeps the revision note, packages without a valid verdict do not take the round's room, late runs skip the round).
