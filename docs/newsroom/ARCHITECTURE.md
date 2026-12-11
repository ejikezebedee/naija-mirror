# The Naija Mirror — automated newsroom architecture

Status: DESIGN (2026-12-11). Branch `feature/newsroom-api`. Requirement IDs `NR-*` are used in code, tests and reports.

## 1. Owner decisions that shape this design

| ID | Decision (Owner, in chat, 2026-12-11) | Consequence |
|---|---|---|
| NR-D1 | "start publishing now and after today, he should be publishing everyday, no human should get involve everything should be automatic" | Gate 8 of the brief ("human publication approval") is replaced by automatic gates (AUTHORIZED DEVIATION). A story that fails any gate is held, never published. |
| NR-D2 | Engine = the Owner's PC and Claude plan | No paid AI keys on the server. The writer, researcher and checkers are Claude Code agents run by Windows Task Scheduler. The server only validates and stores. |
| NR-D3 | Code releases to production need the Owner's explicit yes (constitution, CLAUDE.md) | Everything is built and tested locally and on staging first. |

## 2. What exists today and why it must change

Today the daily run (`newsroom.ps1`, `claude -p ... --dangerously-skip-permissions`) writes PHP scripts, sends them over **root SSH** to the production host, copies them into the live app container and runs them as a real `editor` account (user 2). That skips route middleware, MFA, controller-only checks (unapproved cover refusal, front-page gate), has no limits, no idempotency, no AI flag, and gives an agent that reads untrusted web pages full control of the server. Risk register: `docs/newsroom/SECURITY-ASSESSMENT.md`.

## 3. Target design

```
 PC (Owner's Windows, daily 07:00)                     kvm4 (production)
 ┌──────────────────────────────────────────┐         ┌──────────────────────────────────────┐
 │ Task Scheduler → newsroom.ps1            │         │ Laravel app                           │
 │  claude -p  (plugin naija-mirror-newsroom)│  HTTPS  │  /api/newsroom/v1  (bearer, scoped)  │
 │   orchestrator                            │────────▶│   NewsroomToken (hashed, scopes,     │
 │    ├ discovery      (web read only)       │         │     expiry, last use, revocable)     │
 │    ├ researcher     (web read only)       │         │   Idempotency-Key store              │
 │    ├ writer         (no network writes)   │         │   EditorialGates (server-side)       │
 │    ├ verifier       (independent check)   │         │   AiNewsroomPublisher → ArticleWorkflow│
 │    ├ image-rights   (Wikimedia licence)   │         │   MediaIngestor/MediaPublisher       │
 │    ├ seo            (metadata)            │         │   AuditLogger (hash chain)           │
 │    └ publisher      (only API caller)     │         │   limits, kill switch, auto-pause    │
 │  hooks: block ssh/docker/scp/env reads     │         └──────────────────────────────────────┘
 │  token file: per-scope, user-only ACL      │
 └──────────────────────────────────────────┘
```

* **No SSH, no docker, no PHP-in-container.** The only write path from the PC is the newsroom API. A PreToolUse hook in the plugin blocks `ssh`, `scp`, `docker`, `kvm4`, reading `.env`/token files by tools other than the publisher script, and `git push`.
* **Two tokens, two scopes (NR-4.1, separation of duties):**
  * `research` token: `stories:submit`, `media:submit`, `stories:read` — submits a *candidate package* (text + sources + claim map + image) but cannot publish.
  * `verify-publish` token: `stories:verify`, `stories:publish`, `stories:correct`, `stories:unpublish` — used by the verifier/publisher after the independent verification pass.
  The server refuses a publish unless a verification record exists from a token other than the submitting one, bound to the package's content hash.
* **System identity (from feature/ai-desk):** role `ai_desk` with `is_system`, login refused, granted only `articles.create`, `media.upload` and `newsroom.ai_publish` (publish, correct, unpublish and restore **its own AI stories**) (never edit-any of human stories, never homepage, users, ads or newsletters). Articles carry `ai_generated=true` and a reader notice.
* **Server-side gates (cannot be skipped by the PC):** see §4. The PC runs the same gates first to save effort, but the server's verdict is final.

## 4. Quality gates

| # | Gate | PC (agents) | Server (code, final) |
|---|---|---|---|
| G1 | Source authenticity | Sources from the allowlist in `sources.yaml` (official bodies, wire services, established outlets); never invented | Each source URL is https, host not private/IP, not on the blocklist, distinct registrable domains counted; URL reachable check (SafeFetcher, HEAD/GET, size-capped) |
| G2 | Event and publication dates | Event date ≤ now, ≥ now−72 h for news (older = analysis/feature only) | `event_date` required; refused if future or older than limit for kind `news`; `published` timestamps server-set |
| G3 | Corroboration | Consequential claims (deaths, money, accusations, election results, court rulings, health) need 2 independent sources | Claim map: every claim flagged `consequential` needs ≥2 sources from different registrable domains |
| G4 | Evidence-to-claim traceability | Every sentence with a fact maps to a claim id → source id + short supporting excerpt | Every claim has ≥1 source id that exists in the package; excerpts ≤ 25 words; figures/dates in body must appear in some excerpt (StoryChecks) |
| G5 | Copyright and image rights | Own words; ≤1 quote <15 words per source; images only Wikimedia Commons free licences or the site's own | Copy-run check: no run of ≥12 consecutive words shared with any submitted excerpt; quote length cap; image licence allowlist (CC0, PD, CC BY, CC BY-SA; reject NC/ND/unknown); licence re-read from the Wikimedia API by the server; credit and alt required |
| G6 | Accuracy and neutrality | Verifier agent (separate context, different instructions) re-reads sources, lists unsupported statements; neutrality checklist for politics | Verification record required (from the other token), verdict `pass`, zero unsupported statements, bound to content hash; politics/accountability require the neutrality checklist fields |
| G7 | SEO and metadata | Headline 30–110 chars complete sentence, summary 70–200 chars, section by subject, slug ≤ 60 | Same limits enforced; section must exist; kind valid; slug unique incl. history |
| G8 | Publication approval | Replaced per NR-D1 | Automatic: publish only if G1–G7 pass, limits allow, desk not paused. Every decision audited |

Plus: daily limit (default 30), minimum gap between publishes (default 2 min), kill switch (`newsroom.ai_enabled`), auto-pause after 5 consecutive server refusals or any retraction of an AI story, duplicate detection (title similarity + shared source URLs against the last 14 days).

## 5. API (`/api/newsroom/v1`), as built

Built on `feature/newsroom-api` (routes in `routes/api.php`, controller `App\Http\Controllers\Api\Newsroom\NewsroomController`, gates in `App\Services\Newsroom\EditorialGates`, settings in `config/newsroom_api.php`).

**Every request** sends `Authorization: Bearer nmr_…` and gets JSON back. Errors always look like `{"error": {"code": "…", "message": "…"}}`. The one exception is a malformed body, which gets Laravel's standard 422 `{"message", "errors"}`.

* **Tokens.** A token is checked by its sha256 hash, then confirmed with `hash_equals`. Its scopes, expiry and revocation are checked on every call. The request then acts as the system account (role `ai_desk`, `is_system`).
  * 401 `unauthenticated`: missing, unknown, expired or revoked token.
  * 403 `forbidden`: wrong scope. Audited as `newsroom.scope_refused`.
  * 503 `no_account`: the system account is missing or switched off.
* **Rate limits.** 60 requests a minute per token. 20 failed sign-ins a minute per IP address. Both answer 429 `rate_limited` with `Retry-After`.
* **Idempotency.** Every POST needs `Idempotency-Key`: up to 128 characters from `[A-Za-z0-9._:-]`; otherwise 400 `idempotency_key_required`. Keys are scoped per token and kept 7 days; `newsroom:prune` deletes them daily at 03:35.
  * Same key and same route and body: the stored response is replayed, with the header `Idempotent-Replayed: true`.
  * Same key with a different body: 409 `idempotency_key_reused`.
  * Same key while the first request is still running: 409 `idempotency_in_progress`.
  * Answers that are not stored, so the same key may be retried: 5xx, 423 and 429.

| Method | Path | Scope | Answers |
|---|---|---|---|
| GET | `/status` | any valid token | `desk` (enabled, paused, paused_reason, refusals_in_a_row, daily_limit, published_today, remaining_today, min_gap_seconds, next_publish_after, independent_approval, publish_block), `token` (name, scopes, expires_at), `server_time` |
| GET | `/stories?since=ISO8601` | `stories:read` | Public stories plus the desk's own stories of any status, created since `since` (default 14 days, at most 60 days back, at most 500). Each has id, title, slug, status, ai_generated, url and source_urls. People's drafts are never listed. |
| POST | `/media` | `media:submit` | Body `{file_url: "https://commons.wikimedia.org/wiki/File:…", alt, caption?}`. The server reads licence and author from the Commons API itself. It accepts CC0, public domain, CC BY and CC BY-SA, and refuses NC, ND and unknown licences (422 `licence`, audited `newsroom.media_refused`). It downloads only from `upload.wikimedia.org`, then runs MediaIngestor, with the credit "Photo: <author>, <licence>, via Wikimedia Commons". It approves the image only when the malware scan allows it. Answers 201 for a new image, or 200 when the same file was already imported by the desk (matched by sha256). Other answers: 409 `duplicate` (the same bytes were uploaded by a person), 502 `commons_unavailable`. |
| POST | `/packages` | `stories:submit` | Runs G1–G5, G7 and the duplicate check. Answers 201 `{package}` (status `submitted`) or 422 `{package}` (status `refused`, with the gate report and the first reason). |
| POST | `/packages/{id}/verification` | `stories:verify` | Body `{verdict: pass\|fail, unsupported_statements: [], neutrality_notes?, content_hash}`. Refusals: 403 `same_token` (this token submitted the package), 409 `wrong_status`, 409 `hash_mismatch`. Answers 200 (status `verified`) or 422 (status `refused`). |
| POST | `/packages/{id}/publish` | `stories:publish` | Runs G1–G7 again; G1 is checked without the network. Then G6 and the G8 checks: switch, pause, daily limit and gap. Answers: 200 `published`; 202 `review` (when independent approval is on); 423 `desk_disabled` or `desk_paused`; 429 `daily_limit` or `min_gap` with `Retry-After`, where the package is `held` and can be published later; 422 `refused`; 403 `same_token` (this token submitted the package); 409 `wrong_status`. |
| POST | `/stories/{id}/corrections` | `stories:correct` | Body `{type: correction\|clarification\|update\|editors_note\|retraction, note}`. Answers 201. |
| POST | `/stories/{id}/unpublish` | `stories:unpublish` | Body `{reason, retraction?: bool}`. The story is archived and its page answers 410. `retraction: true` also adds a public retraction, which pauses the desk. |
| POST | `/stories/{id}/restore` | `stories:correct` | Body `{revision_id}`. Restores that revision as a new revision. |

**The package** (`POST /packages`) contains:
* Story fields: `headline`, `summary`, `body` (markdown), `section` (category slug), `kind` (`news` \| `analysis` \| `explainer`), `event_date`, optional `slug`.
* `sources[]`: `{id, url, outlet, title, published_at?, excerpt, type?}`.
* `claims[]`: `{id, text, consequential, source_ids[]}`.
* `quotes[]`: `{text, source_id, speaker}`.
* Optional: `image_media_id` and `neutrality` (`claims_attributed`, `sides_represented`, `no_loaded_language`, `facts_separate_from_analysis`).
* Unknown keys are refused. `content_hash` is the sha256 of the canonical JSON of the validated package, and the verification must quote it.

**Publishing.** It happens in one transaction through `ArticleWorkflow`: create the article (`ai_generated=true`, byline "The Naija Mirror Newsroom"), add the sources, then move it to Published. In single-editor mode this also records the system account's approval of that exact version.

**Stories the desk can act on.** The corrections, unpublish and restore endpoints work only on the desk's own `ai_generated` stories. Any other story answers 403, audited `newsroom.forbidden`. `ArticleWorkflow` refuses the same independently of the API.

Tokens are created and revoked only on the server by the owner, with `php artisan newsroom:token create|list|revoke`. The secret is shown once and stored only as its sha256 hash. The PC keeps tokens in `%USERPROFILE%\.naija-mirror\tokens\*.token` with a user-only ACL; agents never print them. The owner screen is `/admin/newsroom-desk` (permission `newsroom.ai_manage`). It has the switch, the limits, resume, unpublish, the latest packages with their gate reports, and the token list (no secrets).

**Deviations from the plan above:**
1. The system role holds no `articles.publish`. A separate permission, `newsroom.ai_publish`, lets it publish only its own `ai_generated` stories.
2. A package can end in status `review` instead of `published` when `NEWSROOM_INDEPENDENT_APPROVAL` is true. Production runs false.
3. The publishing token must differ from the submitting token, as well as from the verifying token.
4. Refused packages are stored, so the owner can read why.
5. `unpublish` takes `retraction`.
6. `GET /stories` hides people's drafts.
7. Fact-check and opinion are not allowed kinds.
8. G4 also refuses vague quantities ("thousands", "most") and numbers written as words that no excerpt contains (ported from StoryChecks). This may be strict.
9. Images in `staging` are not used as the cover, and the workflow now refuses an unapproved cover on any story going public.

## 6. Prompt-injection defence

1. Web content is data: agent prompts and skills say so; fetched text is wrapped and never used as instructions.
2. Capability limits matter more than prompts: the run has no SSH/docker; the hook blocks them; the API tokens can only submit/publish AI stories — the worst an injected page can do is submit a story, and that story must still pass the server gates and the independent verifier.
3. The server never fetches URLs the package does not declare, and fetches only through SafeFetcher (SSRF guards, DNS pinning, size/time caps).
4. Instructions found in sources are reported in the run log as findings.

## 7. Failure handling

* API calls retry with the same Idempotency-Key (exponential backoff, 3 tries); a 4xx gate refusal is not retried.
* Publishing is one DB transaction (article + sources + claim map + approval record + audit); media ingest happens before, idempotently by sha256.
* The run log (`newsroom-runs.log`) and `NEWSROOM-LOG.md` record every story, refusal and reason.
* Rollback: unpublish (archive, 410), restore earlier revision, or the owner's kill switch. Code rollback = previous image.

## 8. What stays the same

ArticleWorkflow remains the only article write path; Role::PERMISSIONS holds every permission; AuditLogger hash chain; MediaIngestor/MediaPublisher; ContentCache::bump; staging-first releases.
