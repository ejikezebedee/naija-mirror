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
* **Separate tokens (NR-4.1, separation of duties):** as built there are three, one per duty (research, verify, publish; §5.1), and no agent holds any of them: a fixed runner makes every API call (§5.5). The server refuses a publish unless a verification record exists from a token other than the submitting one, bound to the package's content hash, and the publishing token is a third one. (The first design had two tokens and a "publisher" agent; both were replaced.)
* **System identity (from feature/ai-desk):** role `ai_desk` with `is_system`, login refused, granted only `articles.create`, `media.upload` and `newsroom.ai_publish` (publish, correct, unpublish and restore **its own AI stories**) (never edit-any of human stories, never homepage, users, ads or newsletters). Articles carry `ai_generated=true` and a reader notice.
* **Server-side gates (cannot be skipped by the PC):** see §4. The PC runs the same gates first to save effort, but the server's verdict is final.

## 4. Quality gates

| # | Gate | PC (agents) | Server (code, final) |
|---|---|---|---|
| G1 | Source authenticity | Sources from the allowlist in `sources.yaml` (official bodies, wire services, established outlets); never invented | Each source URL is https, host not private/IP, not on the blocklist or a copy host (archive, cache, translation, AMP), carries no other address; at least 2 registrable domains; each page fetched (SafeFetcher, GET, size- and time-capped) and the excerpt, title and outlet must be on it; a redirect to another website is refused (§5.4) |
| G2 | Event and publication dates | Event date ≤ now, ≥ now−72 h for news (older = analysis/feature only) | `event_date` required (ISO 8601); refused if future, or older than 72 h for kind `news` (365 days for other kinds); a news story needs one source published within 72 h; `published` timestamps server-set |
| G3 | Corroboration | Consequential claims (deaths, money, accusations, election results, court rulings, health) need 2 independent sources | Claim map: every claim flagged `consequential` needs ≥2 sources from different registrable domains |
| G4 | Evidence-to-claim traceability | Every sentence with a fact maps to a claim id → source id + short supporting excerpt | At least one claim; every claim has ≥1 source id and every cited id exists in the package; excerpts 1–25 words; figures, dates and vague quantities in the headline, summary, body and cover caption must appear in some excerpt (TextChecks, ported from StoryChecks) |
| G5 | Copyright and image rights | Own words; ≤1 quote <15 words per source; images only Wikimedia Commons free licences or the site's own | Copy-run check: no run of ≥12 consecutive words shared with any submitted excerpt; quote length cap; image licence allowlist (CC0, PD, CC BY, CC BY-SA; reject NC/ND/unknown); licence re-read from the Wikimedia API by the server; credit and alt required |
| G6 | Accuracy and neutrality | Verifier agent (separate context, different instructions) re-reads sources, lists unsupported statements; neutrality checklist for politics | Verification record required (from the other token), verdict `pass`, zero unsupported statements, bound to content hash; a third token publishes; politics/accountability (and their sub-sections) and every opinion piece require the neutrality checklist, every item true |
| G7 | SEO and metadata | Headline 30–110 chars complete sentence, summary 70–200 chars, section by subject, slug ≤ 60 | Headline 30–110 and summary 70–200 characters, body 150–2000 words; section must exist; kind valid; slug unique incl. history; no embedded media; links only to the sources or this site; source titles, outlets and cover text plain text |
| G8 | Publication approval | Replaced per NR-D1 | Automatic: publish only if G1–G7 pass, limits allow, desk not paused. Every decision audited |

Plus: daily limit (default 30), minimum gap between publishes (default 2 min), kill switch (`newsroom.ai_enabled`), auto-pause after 5 consecutive server refusals at submission or publication, or 25 consecutive failed verifications (`refusals_to_pause_verification`), or any retraction of an AI story, duplicate detection (headline similarity or shared source addresses, against stories of the last 14 days and open packages of the last 48 h).

## 5. API (`/api/newsroom/v1`), as built

Built on `feature/newsroom-api`. The routes are in `routes/api.php`, the controller is `App\Http\Controllers\Api\Newsroom\NewsroomController`, the gates are in `App\Services\Newsroom\EditorialGates` and `TextChecks`, and the settings are in `config/newsroom_api.php`.

### 5.1 Tokens and roles

Each story passes through three tokens with separate duties. On the PC no agent holds a token: a fixed runner makes every call. A token has exactly one role:

| Role (`--role`) | Scopes | Duty |
|---|---|---|
| `research` | `stories:read`, `stories:submit`, `media:submit` | submits packages (and checks them), imports images, proposes a missing cover photo for a live story |
| `verify` | `stories:read`, `stories:verify` | records the independent verification of a package or a proposed cover |
| `publish` | `stories:read`, `stories:publish`, `stories:correct`, `stories:unpublish`, `stories:cover` | publishes, corrects, unpublishes, restores, attaches a checked cover photo to a live story |

A cover for a live story that has none takes the same three duties as a package, enforced by the server: the research token proposes it, a different token records the check bound to the proposal's content hash, and a third token (neither of the other two) attaches it. A publish token alone cannot put any photo in front of readers.

* **Creating tokens.** Only the owner creates them, on the server: `php artisan newsroom:token create <name> --role=research|verify|publish [--days=90] [--plain]`.
  * `--plain` prints the secret alone on standard output and nothing else.
  * `--days` must be a whole number from 0 (never expires) to 3650. Anything else (`ninety`, `9O`, `90d`, `-1`) is refused, so a typo cannot make a token that never expires.
  * The secret is never logged. The audit records name, role, scopes and days. Token creation and revocation (`newsroom.token_created`, `newsroom.token_revoked`) are the owner's console actions: they are recorded with no user as actor and `by: console`, never as actions of the system account. The same holds for `newsroom.account_created`, `newsroom.account_converted` and `newsroom.account_released`.
  * `--scopes=` is still accepted instead of `--role`, but scopes that mix duties are refused.
  * `list` shows each token's role; `revoke <name>` revokes a token.
* **Mixed tokens are refused.** A token whose scopes combine two duties (submit, verify, publish) is refused at every request with 401 `unauthenticated`, which matters for tokens created before roles existed. The owner screen shows each token's role.
* **Three different tokens per story.** The token that verifies must differ from the one that submitted, and it is recorded on the package as `verified_by_token_id`. The token that publishes must differ from both. The checks:
  * at verification: 403 `same_token`;
  * at publication: 403 `same_token`;
  * again inside gate G6.
* **Checking a token.** It is looked up by its sha256 and confirmed with `hash_equals`. Its scopes, expiry and revocation are checked on every call. The request then acts as the system account (role `ai_desk`, `is_system`; the permission `newsroom.ai_publish` covers only its own `ai_generated` stories).

### 5.2 Common behaviour

* **Errors** look like `{"error": {"code": "…", "message": "…"}}`. The exception is a body that fails validation, which gets Laravel's 422 `{"message": "…", "errors": {"field": ["…"]}}`.
* **Authentication.**
  * 401 `unauthenticated`: the token is missing, unknown, expired, revoked or mixes duties.
    * A known token that is revoked, expired or mixes duties is audited as `newsroom.auth_refused` (token id and name, reason, address; never the secret), at most once per token every 10 minutes, so the owner learns that a withdrawn credential is still in use and from where.
    * An unknown secret writes the security-log line `security.newsroom.auth_unknown_token` with the address only, at most once per address per minute (not the audit chain, which a flood could otherwise fill).
    * `newsroom.auth_refused`, `newsroom.scope_refused`, `newsroom.token_created` and `newsroom.token_revoked` also go to the security log channel for alerting, like `auth.failed`.
  * 403 `forbidden`: wrong scope, audited as `newsroom.scope_refused`.
  * 503 `no_account`: the system account is missing or switched off.
* **Rate limits.**
  * 60 requests a minute per token.
  * Failed authentications: 20 a minute per IP address. Only requests with an invalid token are counted and blocked; a valid token is never stopped by this limit.
  * Both limits answer 429 `rate_limited` with `Retry-After`.
* **Idempotency.** Every POST needs an `Idempotency-Key` header: 1–128 characters from `[A-Za-z0-9._:-]`, otherwise 400 `idempotency_key_required`. Keys are kept per token for 7 days; `newsroom:prune` runs daily at 03:35.
  * Same key, same route and same body: the stored answer is replayed with `Idempotent-Replayed: true`.
  * Same key, different body: 409 `idempotency_key_reused`.
  * Same key while the first request is still running: 409 `idempotency_in_progress`. A key left in progress for more than 5 minutes (a crashed request) is taken over by the next request with the same route and body. The runner waits about 5 s and retries the same key, at most 6 tries.
  * Only deterministic answers are stored: every 2xx, and a 422 that is a package gate refusal (a package refused at submission, a fail verdict at verification, a refusal at publication). Other 422s (validation errors, a revision conflict in the editorial workflow) and 400, 401, 403, 404, 409, 423 and 429 release the key, so the same call can be retried and gets a fresh answer.
  * A 5xx may come after the handler already wrote data (for example a correction saved, then the cache bump failed). The key is then kept without an answer: for 24 hours (config `idempotency_unknown_hours`) every request with it answers 409 `idempotency_outcome_unknown`, and the handler never runs twice. The runner does not retry that item in the run, logs it, and never re-sends it under another key. A 5xx answered before anything was written (`commons_unavailable`, `no_account`, `busy`) releases the key instead.
  * `POST /packages/check` is a dry run: the header is required, but nothing is claimed or stored, so every call runs the gates again (a source that was down a minute ago is fetched again).

### 5.3 Endpoints

| Method | Path | Scope | Success | Other answers |
|---|---|---|---|---|
| GET | `/status` | any valid token | 200 | — |
| GET | `/stories?since=&ai=` | `stories:read` | 200 | 422 for a bad `since` or `ai` |
| POST | `/media` | `media:submit` | 201 new, 200 already imported | 422 `refused`, `licence` or `text_refused`, 409 `duplicate`, `previously_rejected` or `image_in_use`, 502 `commons_unavailable` |
| POST | `/media/cover` (`headline`, `desk`) | `media:submit` | 201 new, 200 already drawn | 422 `text_refused` or `not_drawable`, 409 `previously_rejected` |
| POST | `/packages/check` | `stories:submit` | 200 (`ok` true or false), never stored | 422 `too_many_sources`, 422 validation |
| POST | `/packages` | `stories:submit` | 201 `submitted` | 422 `refused` (stored), 422 `too_many_sources`, 422 validation |
| POST | `/packages/{id}/withdraw` | `stories:submit` (the submitting token only) | 200 `{"id", "status": "withdrawn"}` | 403 `not_submitter`, 409 `not_withdrawable`, 404 `not_found`, 422 validation, 503 `busy` |
| POST | `/packages/{id}/verification` | `stories:verify` | 200 `verified` | 422 `verification_failed` (package `refused`, stored), 403 `same_token`, 409 `wrong_status`, 409 `hash_mismatch`, 404 `not_found` |
| POST | `/packages/{id}/publish` | `stories:publish` | 200 `published`, 202 `review` | 422 refused, 423 `desk_disabled` or `desk_paused`, 429 `daily_limit` or `min_gap` (package `held`), 403 `same_token`, 409 `wrong_status`, 404, 503 `no_account` or `busy` (another publication holds the lock) |
| POST | `/stories/{id}/corrections` | `stories:correct` | 201 | 403 `forbidden`, 404, 409 `conflict` (story changed since the given `revision`), 422 validation, 423 `desk_disabled` or `desk_paused`, 429 `correction_daily_limit` or `retraction_daily_limit`, 503 `busy` |
| POST | `/stories/{id}/unpublish` | `stories:unpublish` | 200 (with `retraction_filed: false` when the retraction note was not filed) | 403 `forbidden` or `staff_edited`, 404, 422 validation, 503 `busy` (story down, desk paused, note not filed yet; retry with the same key) |
| POST | `/stories/{id}/restore` | `stories:correct` | 200 | 403 `forbidden` or `staff_edited`, 404 (story or revision), 409 `restore_before_correction`, 422 (validation or a revision conflict), 423 `desk_disabled` or `desk_paused`, 429 `restore_daily_limit`, 503 `busy` |
| GET | `/stories/uncovered?days=&limit=` | `stories:read` | 200: this desk's live stories with no image that no person has edited (at most 50, last 60 days), with text and sources | 422 validation |
| POST | `/stories/{id}/cover-proposals` (`file_url`, `alt`, optional `caption` and `revision`) | `media:submit` | 201: the Commons photo is imported (licence, author, scan, reuse and text rules), the cover passes G4, G5 and G7 against the story's package, and is stored as a proposal with a `content_hash` (story revision, image file, alt text, caption, source address); readers see nothing; audited `newsroom.cover_proposed` | 403 `forbidden` or `staff_edited`, 404, 409 `has_cover`, `not_published`, `conflict`, `image_not_approved`, `duplicate`, `previously_rejected` or `image_in_use`, 422 `cover_refused` (gates; counted at the desk's "cover" stage toward the automatic pause), `licence`, `text_refused`, `refused` or validation, 423 `desk_off`, 502 `commons_unavailable` (nothing stored, key released); refusals audited `newsroom.cover_refused` |
| POST | `/cover-proposals/{id}/verification` (`verdict`, `problems`, `content_hash`) | `stories:verify` | 200: `verified` (pass with no problems) or `refused` (final); audited `newsroom.cover_verified` / `newsroom.cover_check_failed` | 403 `same_token` (the proposing token), 404, 409 `wrong_status` or `hash_mismatch`, 422 validation |
| POST | `/stories/{id}/cover` (`proposal_id`) | `stories:cover` | 200: inside the publication lock and a transaction that locks the image row, the story must still be live, without an image and at the checked revision, and the image's hash must still match; the cover is added as a new revision through ArticleWorkflow, publication time kept, audited `newsroom.cover_added` (with the proposing and checking tokens) | 403 `forbidden`, `staff_edited` or `same_token`, 404, 409 `not_verified`, `wrong_story`, `expired` (48 hours), `has_cover`, `not_published`, `conflict` or `cover_changed`, 423 `desk_off`, 429 `cover_daily_limit` (`cover_daily_limit`, default 12 a day, with Retry-After), 503 `busy`; refusals audited `newsroom.cover_refused` |

**GET /status** returns:
```json
{"desk": {"enabled": true, "paused": false, "paused_reason": null, "refusals_in_a_row": 0, "daily_limit": 30,
          "published_today": 2, "remaining_today": 28, "min_gap_seconds": 120,
          "next_publish_after": "2026-12-11T12:02:00+01:00", "independent_approval": false, "publish_block": null},
 "token": {"name": "research-pc", "scopes": ["stories:read", "stories:submit", "media:submit"], "expires_at": "2027-03-11T10:00:00+01:00"},
 "server_time": "2026-12-11T12:00:00+01:00"}
```

**GET /stories** lists public stories, plus the desk's own stories of any status, created since `since`. The default is 14 days back, the limit 60 days back and 500 stories. `ai=1` lists only AI stories and `ai=0` only the others. People's drafts are never listed.
```json
{"since": "2026-11-27T12:00:00+01:00",
 "stories": [{"id": 42, "title": "…", "slug": "…", "status": "published", "ai_generated": true,
              "url": "https://thenaijamirror.com/…", "created_at": "…", "source_urls": ["https://…"]}]}
```

**POST /media/cover**
* Request: `{"headline": "10–160 characters", "desk": "nigeria|igbo|movements|africa|world"}`. The server draws the cover itself (`StoryCover`, 1600x900 PNG); it never takes a picture from the caller.
* The drawing goes through MediaIngestor (scan and re-encoding) and is approved only when the scan allows. The same headline and desk give the same image, stored once. One that an editor rejected is not offered again.
* The gates accept its licence word only for an image without a source address, so it opens no way around the Commons rules. Audited as `newsroom.cover_drawn`. The answer has the shape of `POST /media`.

**POST /media**
* Request: `{"file_url": "https://commons.wikimedia.org/wiki/File:…", "alt": "5–300 characters", "caption": "optional, up to 500"}`.
* The alt text and caption are shown to readers with the photo, so they are checked first, before any network call (422 `text_refused`; the story then goes without this photo, never without its text):
  * both are plain text: no HTML markup, no web address, no Markdown link or image;
  * neither quotes anyone (no quotation marks around words, as G5 reads them);
  * the caption describes the photo (who or what it shows, where, the year it was taken), so it states no figure or quantity except that year. A number from 1900 to 2100 is read as the year only where its form says so: after "in", "during", "since" or a capitalised month name, with the end of a clause or a preposition after it ("taken in 2021 at the gate", "Abuja, May 2023"); alone in parentheses ("(2018)"); or after a comma at the very end ("File photo, 2019"). Any other such number is a count and is refused ("2000 protesters", "Police killed 1999 in Lagos", "the crowd reached 2000."). The alt text may count what the photo shows ("two men").
* The server reads the licence and author from the Commons API itself.
  * It accepts CC0, public domain, CC BY and CC BY-SA.
  * NC, ND and unknown licences: 422 `licence`, audited as `newsroom.media_refused`.
* It downloads only from `upload.wikimedia.org`, and the image then goes through MediaIngestor (scan and re-encoding). The image is approved only when the scan allows.
* The credit reads "Photo: <author>, <licence>, via Wikimedia Commons". Credit, licence, alt, caption and address are cut, multibyte-safe, to their column lengths (200, 200, 300, 500, 2048).
* A file an editor rejected is refused with 409 `previously_rejected`, matched by:
  * its Commons title, before any network call. Titles are compared as MediaWiki reads them: percent-decoded, Unicode NFC, every run of spaces, underscores, no-break and other Unicode spaces as one space, no space at either end or after `File:`, first letter upper-case (so `commons.m.`, `%20`, `__`, `File:_X` and `%C2%A0` spellings count as the same file);
  * again with the canonical title the Commons API answers, before the download;
  * or its sha256, after the download.
* The same bytes uploaded by a person answer 409 `duplicate`.
* The same bytes imported earlier by the desk return that image (200, `created: false`).
  * With other alt text or another caption, the image takes the new text while no story shows it (as cover or in its body) no open package (submitted, verified or held) has it as cover, and its text was set (imported or last changed) more than 24 hours ago, audited as `newsroom.media_retexted`. Otherwise 409 `image_in_use`. The 24-hour hold covers the stories of a run that are still being prepared: the runner imports every story's photo before it submits any, so another story of the same run must not change the text under them. the image's text is what readers see with every story that shows it, so a second story never silently gets the first story's caption, and the first story's caption is never changed under it.
  * If it is still in staging because its malware scan did not come back clean (the scanner was down or failed), the downloaded bytes (same sha256) are scanned again, the result is recorded (`media.rescanned`), and the image is approved when the scan now allows; an `infected` result answers 422.
* Response:
```json
{"media": {"id": 7, "status": "approved", "approved": true, "licence": "CC BY-SA 4.0",
           "credit": "Photo: Jane Example, CC BY-SA 4.0, via Wikimedia Commons", "alt": "…",
           "source_url": "https://commons.wikimedia.org/wiki/File:…", "scan_status": "clean"},
 "created": true}
```

**The package** (body of `POST /packages` and `POST /packages/check`). Unknown keys inside `sources`, `claims`, `quotes` and `neutrality` are refused; unknown top-level keys are dropped (they are not stored, hashed or checked).
```json
{"headline": "…", "summary": "…", "body": "markdown", "section": "business", "kind": "news",
 "event_date": "2026-12-11T09:00:00+01:00", "slug": "optional-slug",
 "sources": [{"id": "S1", "url": "https://…", "outlet": "…", "title": "…", "published_at": "2026-12-11T08:00:00+01:00",
              "excerpt": "words copied exactly from the page", "type": "optional"}],
 "claims": [{"id": "C1", "text": "…", "consequential": true, "source_ids": ["S1", "S2"]}],
 "quotes": [{"text": "…", "source_id": "S1", "speaker": "…"}],
 "image_media_id": 7,
 "neutrality": {"claims_attributed": true, "sides_represented": true, "no_loaded_language": true, "facts_separate_from_analysis": true}}
```
* `kind` is one of `news`, `analysis`, `explainer` or `opinion`. Fact-check, live, sponsored and podcast are refused.
* `sources` may list at most 8 entries. A package with more is refused with 422 `too_many_sources` before validation and before any fetch; it is not stored and does not count as a refusal.
* `neutrality` may hold only the four keys above, and every value must be a JSON boolean. Anything else gets a 422 validation error whose message lists the four keys.
* When `image_media_id` names an existing image, the server records that image's alt text and caption in the package as `"cover": {"alt": "…", "caption": "…" | null}` (a `cover` sent by the caller is dropped). The gates read it (G4, G5, G7), it is part of the content hash, and G5 refuses the package at publication if the image's text was changed after submission.
* `content_hash` is the sha256 of the canonical JSON of the validated package, `cover` included. The verification must quote it.

**POST /packages/check** is a dry run. It runs exactly the submission gates and answers 200:
```json
{"ok": false,
 "gates": {"G1": {"pass": true, "reasons": [], "grounding": {"S1": "found", "S2": "found"}}, "G2": {"pass": true, "reasons": []},
           "G3": {…}, "G4": {…}, "G5": {…}, "G7": {"pass": false, "reasons": ["the headline has 9 characters; 30 to 110 are required"]},
           "duplicate": {"pass": true, "reasons": []}},
 "reasons": ["G7: the headline has 9 characters; 30 to 110 are required"],
 "content_hash": "…64 hex…"}
```
Nothing is stored (not even for Idempotency-Key replay: every call runs the gates again) and nothing is audited. A failing check does not count toward the refusals that pause the desk.

**POST /packages** stores the package and runs G1–G5, G7 and the duplicate check. A passing package answers 201 with status `submitted`. A failing one answers 422 with status `refused`; it is stored with its report, audited, and counted toward the refusal pause.
```json
{"package": {"id": 12, "status": "submitted", "content_hash": "…", "reason": null,
             "gates": {"submission": {"passed": true, "gates": {"G1": {"pass": true, "reasons": [], "grounding": {"S1": "found", "S2": "found"}}, "…": {}}}},
             "article_id": null, "created_at": "…", "published_at": null}}
```

**POST /packages/{id}/verification** must come from a token other than the submitter's.
* Request: `{"verdict": "pass|fail", "unsupported_statements": [], "neutrality_notes": "optional", "content_hash": "…"}`.
* It answers 200 `{package}` with status `verified`, or 422 `{"error": {"code": "verification_failed", "message": "…"}, "package": {…}}` with status `refused` when the verdict is fail or unsupported statements are listed. A refused package is final and no longer counts as an open duplicate, so the story can be researched again. The 422 is stored for replay and counted toward the refusal pause.
* The package leaves `submitted` through one conditional update (`… WHERE status = 'submitted'`): of two verifications racing for the same package only one is recorded; the other answers 409 `wrong_status`. A recorded fail can never become `verified`.
* The refusals `same_token`, `wrong_status` and `hash_mismatch` are audited as `newsroom.verification_refused`.

**POST /packages/{id}/withdraw** takes back a package that is not published.
* Request: `{"reason": "3–500 characters"}`; the Idempotency-Key is required.
* Only the token that submitted the package may withdraw it; any other research token answers 403 `not_submitter` (tokens without `stories:submit` get 403 `forbidden`).
* A `submitted`, `verified` or `held` package becomes `withdrawn`: 200 `{"id": 12, "status": "withdrawn"}`, audited as `newsroom.withdrawn` with the reason. It is final: it can no longer be verified or published, and it never counts as a duplicate.
* A `published`, `review` (the story already exists and waits for editors), `refused` or already `withdrawn` package answers 409 `not_withdrawable`.
* It takes the publish lock and changes the status conditionally, so a withdrawal and a publication of the same package cannot both succeed.
* The runner withdraws every package it submitted in the run that is not published by the end of the run (held by the pause, the switch or the limits, refused at publication, or never reached), so the next day's research can pick the story again instead of finding "a duplicate of package #N, which is still open".

**POST /packages/{id}/publish** has an empty body and must come from a token that neither submitted nor verified the package.
* It runs every gate again, plus G6 and the G8 checks (switch, pause, daily limit, gap). G1 does not fetch again at this stage: it requires the grounding recorded at submission and repeats it in the report.
* Response:
```json
{"outcome": "published", "package": {…, "status": "published", "gates": {"submission": {…}, "verification": {…}, "publication": {…}}},
 "article": {"id": 42, "slug": "…", "status": "published", "revision": 3, "url": "…", "ai_generated": true, "lead_media_id": 7}}
```
* Outcome `review` answers 202 (only when independent approval is switched on).
* Outcome `held` answers 423 or 429, with the package and `{"error": {"code": "desk_paused|desk_disabled|daily_limit|min_gap", "message": "…"}}`, plus `Retry-After` for 429. A held package can be published later in the same run (for example after the minimum gap); the runner withdraws what is still unpublished at the end of its run.
* A gate failure answers 422 `{"outcome": "refused", "package": {…}}`.
* The 403 `same_token` and the other refusals under 500 are audited as `newsroom.publish_refused`.

**Changing a live story.** A package may carry `change`: `{"story": 42, "revision": 3, "type": "update|correction", "note": "10–1000 characters"}`. It then takes the same road as a new story (check, submit, verify, publish; three different tokens; every gate twice) and, at publication, replaces the headline, summary, text and sources of that story in one transaction, as a new revision, together with the public note. The address and the time of publication stay. A photo stays; a drawn cover that carries the old headline is removed unless the package brings a new `image_media_id`.
* `slug` is refused: the address stays. Places (`countries`, `also_in`) follow the new package; topics given by anybody else stay.
* A note written by a person (a correction in Admin) counts like an edit (`staff_edited`), also when it lands between the gates and the change (409 `conflict`).
* It must stay the same story: a shared source, or at least three main words shared by headline and summary (`other_story`). A story neither becomes a movement story nor stops being one (`section`).
* The replaced sources are kept in the audit entry `newsroom.story_changed` and in the earlier package, and still count in the duplicate check. After restoring an older revision by hand, check the source list: a restore brings back the text, not the sources.
* A refusal only because the story has moved on does not count toward the automatic pause.
* Known limit: the caption of a photo that stays is not checked against the new text.
* The extra gate `change` requires that the story is this desk's own, on the site, published at most 72 hours ago (`change_max_age_hours`), not retracted, in the same section, not edited by a person and still at `revision`; that the text really changes; and that the note is plain text with no figure, quotation or movement address of its own (what the story said until now may be quoted). Each reason begins with a code: `not_found`, `not_ours`, `needs_person`, `not_live`, `too_old`, `retracted`, `staff_edited`, `revision_changed`, `section`, `slug`, `nothing_changed`, `other_story`.
* While an editor must approve texts (independent approval), a live story is not changed by the desk (`needs_person`).
* A correction may leave a story of 80 words or more (`change_body_words`); an update must keep 80% of a story that is short.
* Changes have their own limit, `NEWSROOM_AI_CHANGE_DAILY_LIMIT` (30 a day; 429 `change_daily_limit`), and do not count as new stories. `/status` gives `desk.changes_remaining_today`. The switch and the pause hold them (423).
* `GET /stories` gives each story's `package_id`: the last package whose text it carries, so a caller that lost an answer can find out how it ended. Audit: `newsroom.story_changed`.

**The story endpoints** (corrections, unpublish, restore) work only on the desk's own `ai_generated` stories. Any other story answers 403 `forbidden`, audited as `newsroom.forbidden`.

**POST /stories/{id}/corrections**
* Request: `{"type": "correction|clarification|update|editors_note|retraction", "note": "10–3000 characters", "revision": 7}`. `revision` (optional; the runner always sends it) is the story revision the correction's check read: 409 `conflict` if the story has changed since (PR 79 review, PR79-2). `GET /stories` lists each story's `revision`.
* Response, 201: `{"correction": {"id": 3, "type": "correction", "published_at": "…"}, "desk_paused": false}`.
* Corrections stay possible after a person has edited the story.
* 423 `desk_disabled` / `desk_paused` while the desk is switched off or paused (also for restore); 429 `correction_daily_limit` / `retraction_daily_limit` (with `Retry-After`) once the day's limit is reached, counted by the server across both routes (a retraction through unpublish counts too). Security audit 2026-12, NM-SEC-01.

**POST /stories/{id}/unpublish**
* Request: `{"reason": "10–1000 characters", "retraction": false}`.
* The story is archived and its page answers 410.
* `retraction: true` also publishes a retraction, which pauses the desk.
* A take-down is never refused by the desk state or a limit. Past the day's retraction limit the story still goes down, the note is not filed, the desk is paused and the answer carries `retraction_filed: false`. If another correction holds the lock, the story goes down and the desk pauses at once, and the answer is 503 `busy` with the Idempotency-Key freed: the same request again files the note (PR 79 review, PR79-1 and PR79-5).
* Response, 200: `{"article": {…}, "desk_paused": false}`.

**POST /stories/{id}/restore**
* Request: `{"revision_id": 5}`.
* That revision's content is restored as a new revision.
* 423 while the desk is switched off or paused; 409 `restore_before_correction` for a revision older than the story's latest correction (it would bring back corrected text); 429 `restore_daily_limit` past the day's limit (`NEWSROOM_AI_RESTORE_DAILY_LIMIT`, default 5); 503 `busy` when another restore holds the lock (PR 79 review, PR79-4).
* Response, 200: `{"article": {…}}`.

**Staff edits.** Once a person has saved a content revision of an AI story, unpublish and restore answer 403 `staff_edited`, audited as `newsroom.forbidden` with reason `staff_edited`. A content revision means one of these, made by an account that is not a system account:
* a revision that changed the content hash;
* adding or removing a source;
* posting a live update.

Status-only changes do not count. `ArticleWorkflow` refuses the system account the same way, independently of the API. The reader notice "later edited by our staff" follows the same rule.

### 5.4 What the gates check at submission (and again at publication)

* **G1 sources.**
  * Source ids are unique. Every source address:
    * is a valid https address on the standard port, with no user name or password;
    * is on a public host name: no IP address (dotted, decimal or hex forms included), a name with a dot, not `localhost`, not ending in `.local`, `.localhost`, `.internal`, `.intranet`, `.lan`, `.home`, `.corp`, `.test`, `.invalid`, `.example`, `.onion` or `.arpa`, and with a registrable domain;
    * is not on the blocklist (config `gates.blocklist`; by default example.com/.org/.net, localhost, the shorteners bit.ly, tinyurl.com, t.co and goo.gl, and pastebin.com, medium.com, blogspot.com, wordpress.com and substack.com; `NEWSROOM_SOURCE_BLOCKLIST` replaces this list);
    * is not on a host that serves copies of other websites' pages, or a subdomain of one (config `gates.copy_hosts`, kept apart from the blocklist so `NEWSROOM_SOURCE_BLOCKLIST` cannot drop it): archive.org, archive.today, archive.ph, archive.is, archive.li, archive.md, archive.vn, archive.fo, ghostarchive.org, cachedview.nl, webcitation.org, perma.cc, translate.goog, ampproject.org, ampproject.net, googleusercontent.com, bingj.com, 12ft.io and r.jina.ai. Cite the original address;
    * does not carry another address: any address whose path or query holds `http:/` or `https:/` (percent-decoded up to three times, so `?u=https%3A%2F%2F…` counts) serves a copy of another page (a reader, translation or archive service) and is refused.
  * The sources span at least 2 registrable domains.
  * When any address fails these rules, or there are fewer than 2 domains, nothing is fetched.
  * At submission each page is fetched one after another through SafeFetcher (SSRF-safe), with these limits:
    * at most 2 MB per page;
    * 15 s per source, every redirect hop and DNS lookup included;
    * 45 s for all the fetches of one package (`deadline_exceeded`);
    * HTML, feeds and plain text only.
  * A source whose final address (after redirects) is on another registrable domain (a shortener, an open redirect, an archive copy), or fails any of the address rules above, fails with `redirected_elsewhere`: cite the page on its own website.
  * Each `excerpt` must appear in the page's visible text as a contiguous run of words. Before comparing, the server:
    * reads the page as UTF-8 when it is valid UTF-8, or when its charset, its own declaration or most of its bytes say UTF-8 (bad bytes dropped); otherwise as Windows-1252;
    * removes comments and inline tags without adding a space (`<span>T</span>he` reads "The", `1<sup>st</sup>` reads "1st"), and other tags with a space. A `<` starts a tag only before a letter, `/`, `!` or `?`; any other `<` is text ("< 30%", "N<5,000");
    * removes scripts, styles, templates, SVG and the `<title>`, closed or not (an unclosed one runs to the end of the page);
    * decodes entities as HTML5 does (`&#128;`–`&#159;` as Windows-1252, so `&#146;` is ’; the unused codes in that range are dropped);
    * reads a feed (RSS, Atom, XML) as text: CDATA is read as the text it holds, comments and scripts, styles, templates and SVG are removed (a feed's own `<title>` is text), XML tags become spaces and XML entities are decoded; the HTML the feed carries (in CDATA or entity-escaped) is then read like a page. A `<` the feed escaped once ("Inflation &lt; 30%") stays text;
    * applies NFKC, removes invisible characters (zero-width characters, direction marks, word joiner, byte-order mark, soft hyphen) and writes every digit as an ASCII digit;
    * lower-cases the text and ignores punctuation, but keeps a `.` or `,` between two digits inside the number ("3.5", "3,5" and "3 5" are different).
  * Each source's `title` must appear the same way on the page: in its visible text (the headline) or in one of the names an HTML page gives itself in its head (`<title>`, `og:title`, `twitter:title`, `og:site_name`, `application-name`, `apple-mobile-web-app-title`, read from the first 256 KB). A feed or plain-text page has only its text. Copy the page's own headline; the title is shown to readers in the source list as the outlet's words.
  * Each source's `outlet` must be named the same way by the page (its text or those head names) or by its address:
    * the letters of the name inside the first label of the registrable domain ("Premium Times" for premiumtimesng.com, "The Punch" for punchng.com; a leading "The" is ignored and at least 3 letters are needed); or
    * that label, or the label without such words at its end ("punch" for punchng.com), of at least 4 letters, followed only by words outlets add to their name: news, newspaper(s), tv, television, radio, online, live, media, ng, ngr, nigeria, africa, daily, com ("Arise News" for arise.tv, "Punch Newspapers" for punchng.com). A free word after the name ("Arise Liar") is refused.
  * A miss is reported per source as `source S2: excerpt_not_found: …` (or `title_not_found`, `outlet_not_found`); every miss is listed.
  * The result per source (`found`, `excerpt_not_found`, `title_not_found`, `outlet_not_found`, `redirected_elsewhere`, `unreachable`, `deadline_exceeded`) is stored as `gates.G1.grounding`. `found` means the excerpt, the title and the outlet were all found; when several are missing, the first of excerpt, title, outlet is recorded. A page that cannot be fetched (error, too large, wrong type) is `unreachable`.
  * At publication nothing is fetched: the address rules and the domain count run again, and every source must have `found` recorded at submission (a source with no record fails: submit the package again).
  * With `NEWSROOM_CHECK_SOURCES=false` nothing is fetched, so excerpts, titles and outlets are not compared with the pages (the address rules still apply, and G7 still checks titles and outlets as plain text).
* **G2 dates.**
  * `event_date` and every `published_at` are ISO 8601: `YYYY-MM-DD` is midnight UTC; a date and time needs `Z` or an offset (`2026-12-11T09:00:00+01:00`, `2026-12-11 08:00Z`; seconds and fractions optional). Anything else (relative words, `12/11/2026`, a date-time without an offset) is "not a date".
  * The event and the sources are not dated in the future (5 minutes' clock tolerance).
  * News is no older than 72 h; other kinds no older than 365 days.
  * A news package needs at least one source with `published_at` within the last 72 h (sources without `published_at` do not count).
* **G3 corroboration.** Every consequential claim cites sources on two different registrable domains (cited ids that are not in the package do not count).
* **G4 claims and figures.**
  * The package lists at least one claim; claim ids are unique; every claim cites at least one source, and every cited id is a source of the package.
  * Every excerpt has 1 to 25 words.
  * Every figure, date and vague quantity in the headline, summary and body must appear in one excerpt, with the same value and unit. A figure with a unit needs the same unit in the excerpt; a currency or unit the checks do not know matches only itself; a date in an excerpt (a day next to a month, or a year from 1900 to 2100) supports only a date in the story. Vague quantities ("dozens", "several", "most", "doubled" …) need the same word in an excerpt.
  * The body is read as rendered (the site's own Markdown renderer), as readers see it: link addresses and reference definitions are not shown, so they are not read; bare URLs are left out; only a closing `Sources:` line made of links and the exact AI disclosure sentence are left out. Any other line, a `Source:` sentence with facts in it included, is checked.
  * A source may say `"english": false` when its page is in another language. The figure checks then read the numbers of its excerpt the way such pages write them: `14.000`, `14 000` and `9,5` support 14,000 and 9.5 in the story, and neither the foreign form nor half of it. A number before a word such as "millones", or its short form ("1.500 mi", "mill.", "MM", "Mds"), supports nothing; "120 mm" is millimetres and stays. Grounding, quotations and copying still use the words of the page.
  * Each excerpt is read on its own: a number at the end of one excerpt and a unit at the start of the next never make a figure.
  * Scales of the Nigerian and wire press keep their value: `trn`/`tn`, `bln`/`bn`/`b`, `mln`/`mn`/`m`, `k` ("N5trn", "$3 bln").
  * "5-billion" reads like "5 billion"; unicode hyphens and the minus sign fold to `-`.
  * "May" and "March" count as months only when capitalised ("20 May") or after an ordinal or "of" ("20th of may"); "20 may have died" is a figure. The pronoun "one" ("no one", "one of the") and ordinals ("twenty-first") are not figures.
  * The cover caption is held to the same rule, except a year that dates the photo: after "in", "during", "since" or a capitalised month name where the caption or a clause ends or a preposition follows ("taken in 2019 at the rally", "May 2023"), alone in parentheses ("(2018)"), or after a comma at the very end ("File photo, 2019"). The alt text, which describes what the photo shows, is not read for figures.
  * Texts are compared after NFKC, removal of invisible characters (zero-width, direction marks, soft hyphen) and conversion of non-ASCII digits.
* **G5 rights.**
  * No 12-word run is copied from any excerpt outside attributed quotations.
  * Every declared quote is under 15 words, is in its source's excerpt and names a speaker.
  * Declared quotes must match whole words of the excerpt ("willing to resign" is not in "unwilling to resign"). A contraction or possessive counts as one word ("don't", "Nigeria's").
  * Every quoted span in the headline, summary, body, cover caption and alt text is under 15 words and is part of a declared quote or found in a source's excerpt (it then counts as a quote of that source). Quoted spans are those in every double-quote style (`"…"`, `“…”`, `”…”`, mixed pairs, `„…“`, `‟…”`, `«…»`, `»…«`, `‹…›`, `›…‹`, `「…」`, `『…』`, `〝…〞`), entity-encoded quotes as rendered, or single quotes around 3 or more words; apostrophes are not quotes. A quotation stays inside one paragraph.
  * A Markdown block quote without quote marks counts as one quotation (a closing "— speaker" line left out). In a block quote with quote marks, the quotations are checked, and so is every other sentence of 3 or more words in it that does not attribute (has no speech word such as "said" or "according to").
  * The copy check exempts exactly those quoted spans when attributed: a speech word (said, told, added, warned, insisted, according to, in a statement …) in the same sentence, just before or after the quotation; the point of a title or initial ("Gov.", "Dr.", "U.S.") does not end the sentence.
  * At most one quote per source.
  * The image (if any) was imported by this desk through `POST /media`, is not rejected, carries an allowed licence, a credit and alt text, and still shows the alt text and caption recorded in the package at submission (`cover`), so readers get the text the verification was bound to.
* **G7 metadata and links.**
  * The headline has 30–110 characters, the summary 70–200 characters and the body 150–2000 words.
  * The section exists and the kind is allowed.
  * A slug, when given, is lower-case letters, numbers and dashes, at most 60 characters, and not used now or earlier by any story.
  * An `opinion` headline starts with "Editorial:".
  * The neutrality checklist is complete and all true for politics and accountability (with their sub-sections) and for every opinion piece.
  * The body embeds no media (no `![…]`, `[chart:N]`, `[video:N]` or `media:N`).
  * The body is rendered with the site's own Markdown renderer, and every `<a href>` must be one of:
    * a source address (normalised);
    * `https://` on this site's host, with or without `www.`;
    * a path on this site.
  * `javascript:`, `data:` and `vbscript:` addresses (named in the reason), empty, protocol-relative, `http:` and `mailto:` links, and links with a user name or port, are refused.
  * Each source's `title` and `outlet` and the cover's caption and alt text are shown as plain text: no HTML markup, web address or Markdown link or image. An outlet has at most 10 words (config `gates.outlet_max_words`).
* **Duplicates.**
  * A package is a duplicate when its headline is similar to another's (Jaccard index of the two word sets at least 0.6) or when it shares two source addresses with it (one, when the package has a single source).
  * A story counts when it is published or scheduled with a publication time in the last 14 days (drafts, stories in review and archived stories do not).
  * A package counts when it is submitted, verified, held or in review and was created in the last 48 h.
  * Refused packages (including a fail verdict at verification), withdrawn packages and published packages (their story counts instead) are ignored.
  * Addresses are compared with lower-case scheme and host, no `www.`, no fragment, no trailing slash and the remaining parameters sorted. These parameters are dropped: `utm_*`, `fbclid`, `gclid`, `mc_cid`, `mc_eid`, `ref`, `ref_src`, `amp` and `outputType=amp`.
* **G6 (publication only).** A verification with verdict `pass` and no unsupported statement, from a token other than the submitter's, bound to the current content hash (the stored hash and the hash of the stored package must both match it); the publishing token is neither the submitting nor the verifying one; neutrality is checked as in G7.

**Publishing.** Everything happens in one transaction through `ArticleWorkflow`:
1. The article is created (`ai_generated=true`, byline "The Naija Mirror Newsroom").
2. The sources are added.
3. The article moves to Published. In single-editor mode this step also records the system account's approval of that exact version.

**Audit chain.** Every audit record takes a row lock (`audit_chain_locks`, SELECT … FOR UPDATE) that lasts until its transaction commits. Writers therefore append one after another, and the hash chain cannot fork. This was tested with two sessions on MariaDB.
* The head of the chain is read with a locking read (SELECT … FOR UPDATE) too. Under InnoDB's default REPEATABLE READ a plain read returns the snapshot the transaction took at its first read, which is older than the lock when the caller's transaction read anything first (ArticleWorkflow's snapshot, the slug checks); a locking read sees the latest committed row. A MariaDB test with a writer whose snapshot is older than the other writer's commit was added; it runs only with `phpunit.mariadb.xml`.
* Release order: run `php artisan migrate --force` before the new image takes traffic when a release adds a table that running code needs. For this release only, if the new code runs before `migrate` has created `audit_chain_locks`, the row lock is skipped and the locking read of the head alone orders the writers, so audited actions (sign-in failures, story saves) keep working in that window instead of failing with 500.

**Auto-pause and settings.** The pause counts server refusals in a row, separately for each stage: submission (gate refusals), verification (fail verdicts) and publication (G8 refusals). Only a success at the same stage sets that stage's count back to 0 (an accepted submission, a passing verification, a publication), so the passing verification that comes just before each publish can never clear the count of publication refusals, and the next run's accepted submissions can never clear the count of failed verifications. `refusals_in_a_row` shows the highest of the three counts; resuming the desk clears all three. The switch, pause, refusal count, daily limit and gap are read from the database on every call (`Setting::uncached`), never from the shared settings cache, so a stale cached copy written by a page request can never hide a pause.

**Reader notices.**
* Owner decision of 2026-12-13: readers see no AI wording. Stories by the newsroom (published through the API, or marked `ai_generated` by `newsroom:account --convert`) show no AI notice; the internal `ai_generated` flag stays. The fixed closing sentence "This report was prepared with AI assistance and checked against the sources listed." of older bodies is left out when a story is shown and in search (`TextChecks::withoutAiNote`); the stored body is unchanged.
* A newsroom story that our staff later edited shows "This story was later edited by our staff."
* The editorial policy describes The Naija Mirror Newsroom in general terms (automated research from the cited sources, automatic checks against them, the byline).
* An AI opinion piece is a house editorial (headline starting "Editorial:"): its note reads "Editorial: the view of The Naija Mirror." instead of "Opinion: the views of the author, not those of The Naija Mirror." A person's opinion piece keeps the author note.

**Owner screen.** It lives at `/admin/newsroom-desk` and needs the permission `newsroom.ai_manage`. It shows:
* the switch, the limits and resume;
* unpublish;
* the latest packages with their gate reports;
* the token list with each token's role (no secrets).

**Deviations from the plan above:**
1. The system role holds no `articles.publish`. A separate permission, `newsroom.ai_publish`, lets it publish only its own `ai_generated` stories.
2. A package can end in `review` instead of `published` when `NEWSROOM_INDEPENDENT_APPROVAL` is true. Production runs false.
3. Three tokens per story (submit, verify, publish), enforced at authentication, at each endpoint and in G6.
4. Refused packages are stored, so the owner can read why. Checks (`/packages/check`) are not stored, not even for Idempotency-Key replay.
5. `unpublish` takes `retraction`.
6. `GET /stories` hides people's drafts.
7. Fact-check, live, sponsored and podcast are not allowed kinds. Opinion is allowed only as a labelled house editorial.
8. G4 also refuses vague quantities ("thousands", "most") and numbers written as words that no excerpt contains, ported from StoryChecks. This may be strict.
9. Images in `staging` are not used as the cover, and the workflow now refuses an unapproved cover on any story going public.

### 5.4a Movements desk (owner decisions of 2026-12-12; details and risks in `COVERAGE-DECISIONS.md`)

* **Switch.** `DeskSections::movementsDeskOn()` reads the setting `newsroom.ai_movements_desk` (owner screen, audited as `newsroom.settings_updated`, permission `newsroom.ai_manage`); `NEWSROOM_MOVEMENTS_DESK` is only its default while no setting exists. Off: every movement story is refused in every section (unchanged detection: section, `movement: true`, or a watched name). `GET /status` reports `sections.movements_desk`, `sections.movements_open`, `sections.movement_human_review`, and `desk.movement_daily_limit`, `desk.movements_published_today`, `desk.movements_remaining_today` (review round 2: `0` while movement stories are closed, `null` when the movement limit is 0, "no separate cap").
* **Statement sources (G1).** A source `{"type": "movement_statement", "movement": "<name>"}` is allowed only in a movement story while the switch is on, and `movement` may be any movement (MV-10; `DeskSections::isStateBody()` refuses only a state body: army, police, government and the like, unless the name is a watched movement or reads as a movement's own body); there a page on a known movement host (`config/autonomist_movements.php` `movement_domains`) must be so marked. It is fetched and grounded like any source. Everywhere else movement hosts are refused as before. `movement` on another source type is refused. A source of another type whose `outlet` names a watched movement (`DeskSections::outletNamesMovement`, whole words) is refused (review round 2, finding 1).
* **Movement domains of a package** (`DeskSections::movementDomainsOf`, review round 1): the configured domains plus the registrable domain of every statement on a movement's own site (`statementOnMovementSite`: configured host, or an `outlet` that is the movement or names a watched movement) and of every source whose outlet names a watched movement (round 2). Sources on those domains are movement sources in G1 (must be statements), G3 counting, `allowedLink()` and on the article page (`ArticleSource::isShownUnlinked`, using the new nullable `article_sources.on_movement_site`: only `true` counts since round 2, set at publication for statements on a movement's site and for outlets that name a movement, and by the admin source form only for a statement on a configured host; a publisher naming a watched movement is also shown unlinked); the reader-text address ban (`MovementChecks::namedAddress`: subdomains, entities, Markdown escapes, and since round 2 NFKD with combining marks and default-ignorable code points removed, U+3002/U+FF61/U+FE52 as dots, and `[.]`, `(.)`, `{.}`, " dot " as dots; raw and rendered body, headline, summary, cover texts, every source title, outlet and movement) uses the same list, so an independent outlet that republished a statement is not banned. Correction notes and retraction reasons from the API get the same address check.
* **Single statement (F0).** The minimum of two distinct domains is waived in an open movement story when `singleStatementStory()` holds: a statement source, the disclosure line in the body, every claim citing a statement `attributed_to` a movement, and an attributed headline.
* **Never linked (G7 and rendering).** The body may not link to a movement statement or host, and the headline, summary, body and cover text may not name a known movement domain. `ArticleSource` stores the statement (type `movement_statement`, publisher = the movement, new nullable column `published_on`); `article.blade.php` renders it as "Statement by <movement> (not linked), <date>: <title>" without the URL. The URL stays in the database only; RSS, JSON-LD, sitemaps and the public API never carried source URLs, and a test asserts the host appears in none of them.
* **Attribution (G3, `MovementChecks`).** A claim with `attributed_to` is allowed only in a movement story, must cite a statement by that movement, and its text must attribute it to the movement (`attributesTo`, rewritten in review round 2 and documented in the `MovementChecks` class comment: the movement, by any name in `config/autonomist_movements.php` `aliases` or a demonym with a group word, or a back-reference after a sentence naming it, must be the speaker of an attribution verb: speaker first and opening its clause, with at most a possessive, a role, one aside and a few adverbs before the verb; verb first after punctuation with the clause ending at the movement; "according to <movement>"; "<Movement>: ..." at the start; bare "it"/"they" only right before the verb; no negation or opposing role near the name). `sameMovement()` treats names of one aliases entry as the same movement (statement, `attributed_to`). Every sentence of the headline, summary and body that carries most of the claim's key words must do the same (the key words come from the claim's core assertion, `coreAssertion()`, without framing words such as statement, signed, spokesman, weekdays; the disclosure sentence is exempt; a movement named in the headline may be referred back to at the start of the summary and body); the headline must attribute in its main clause (start, or a closing ", <movement> says") to a movement whose claim or statement the story carries; the story must name the movement. A quotation found in a statement's excerpt is accepted on it only when declared with that movement as speaker (`speakerIsMovement`: a name of the movement, or the name with spokesman, spokesperson, leader, secretary, publicity secretary or statement; no negation or opposing role) and attributed to it where quoted. Other claims need 2 domains not run by a movement. When all sources are movement statements or an attributed claim has no other source, the body needs "The Naija Mirror could not independently confirm/verify ...". Loaded or celebratory words (`loaded_terms`) are refused in sentences that do not attribute them and outside quotations.
* **Publication.** `movement_human_review` defaults to false (automatic, like other news); `true` sends accepted movement stories to Review. `NewsroomDesk::publishBlock()` holds a movement story with `movement_daily_limit` (429) once the owner's movement cap (`newsroom.ai_movement_daily_limit`, default 15 since MV-10, 0 = none) is reached; other stories are unaffected.
* **Public pages (MV-9).** `/autonomist-movements` and `/autonomist-movements/<country>` list only the section's stories (country filter over places that have stories, "No stories yet." when empty); the reference list, descriptions, rules box and credit are no longer rendered. The sitemap lists the hub only when it has an indexable story.
* **PC side.** Runner command `movements-desk` prints `movements` when the saved status shows the switch on; `newsroom.ps1` then runs the `movements` stage (agent `movements-editor`, reporter, image-rights) after research, writing `work/pkg-m*.json`. `nm-run.mjs` keeps `sources[].movement` and `claims[].attributed_to`, submits at most `movements_remaining_today` movement packages (review round 2: only while the switch is on and the movement limit is above 0, movement packages are checked within a reserved share and submitted first, then general packages take the room left, so a refused or twin movement package keeps no slot; with limit 0 they take turns in candidate order), and treats a `movement_daily_limit` hold as holding that story only.

### 5.5 The PC side as built (plugin `newsroom-plugin/`, runner `runner/newsroom.ps1` and `bin/nm-run.mjs`)

* **Who holds what.** The three tokens are DPAPI-encrypted files readable only by the Owner's Windows user. `newsroom.ps1` decrypts them and hands them only to the fixed runner program `nm-run.mjs`, through environment variables that exist while one runner step runs, and each step gets only the tokens it needs: `preflight`, `prepare`, `submit`, `post-verify-prepare`, `prepare-revised`, `submit-revised` and `withdraw` the research token, `publish` the verify and publish tokens, `corrections` the publish token, the lists and `report` none. The runner talks only to an allowed API address (production, staging, or a local server on port 8000). The AI stages (`claude -p --permission-mode dontAsk --strict-mcp-config`) run with no token and no shell, behind an allowlist guard (`hooks/guard.mjs`), and each writes only inside its own stage folder. Every stage may read and search the plugin's own files (`NM_PLUGIN_ROOT`), also with an absolute Glob pattern whose fixed folder part lies inside the plugin; everything outside its allowed folders stays refused. A runner step that fails is logged loudly and the run goes on; a Claude sign-in problem stops the run. `withdraw` (once the run has a state file) and `report` always run at the end, even after a failure or when preflight stops the run.
* **Stages of one run** (`run/<date>/`):
  1. `preflight` (runner): reads `/status` and saves the stories of the last 14 days and the AI stories of the last 7 days for the later stages. When the desk is switched off or paused the run stops there (exit 10). On a second run the same day, the earlier run's folders are moved to `runner/earlier/run-<n>/` first, so new stories with the same ids are not mistaken for old ones.
  2. `research` (Claude, writes `work/`): `pkg-<id>.json` per story, `img-<id>.json` when there is a free photo (Commons file page, alt text, caption), `dropped-<id>.json` for a story it gave up (never submitted), and `candidates.json`, which only sets the order. Discovery lists only stories whose event happened within the last 48 hours and that have at least one source published within the last 72 hours, both checked on the source pages (G2 refuses older news). Skills are loaded with the Skill tool, not searched for on disk.
  3. `prepare` (runner): for each package not yet submitted, at most today's remaining room + 5 per run (the rest are "not checked"):
     * keys the server does not keep are dropped, so the check, the submission and the frozen copy are the same package;
     * the photo is imported (`POST /media`, at most 40 imports per run date). It is attached as `image_media_id` only when the site answers that it approved it; a refused photo, or one imported but not approved (for example its malware scan was not clean), is left out and the story goes on without a cover, with the reason in the log and in `checks/check-<id>.json`. If another story of the run gets the same photo with other text, the first story loses the photo and is prepared again;
     * `POST /packages/check` runs, and its report goes to `checks/check-<id>.json` for the revise stage. The runner keeps the `content_hash` the check gave;
     * a package whose files are unchanged since its check passed is not checked or imported again.
  4. `revise` (Claude, writes `work/`): one revision round for packages the check refused, then `prepare` again.
  5. `submit` (runner): `POST /packages` for packages whose latest check passed, at most today's remaining room minus this run's packages still pending, and only when the prepared copy is unchanged since its check.
     * A package about the same story as one this run already submitted (similar headline or shared source addresses, the server's duplicate rules) is not sent: the site would refuse it as a duplicate, and that refusal would count toward the pause.
     * The content hash the site records is compared with the one the check gave. If they differ (the cover photo's alt text or caption changed in between), the package is not verified or published, and it is withdrawn at the end of the run.
     * Otherwise the submitted copy is frozen as `submitted/pkg-<id>.json` and, when it has a cover, the photo facts as `submitted/img-<id>.json`, each with its hash kept.
     * A 503 `busy` or `no_account` means nothing was stored: not submitted. An unclear answer is never sent again with another key; the withdraw step asks once more with the same key and takes the package back if the site did store it.
  6. `verify` (Claude): **one Claude process per package**, one after another. It can read only `submitted/pkg-<id>.json`, `submitted/img-<id>.json` and the plugin, and writes only `verify/<id>/ver-<id>.json` (in the post-verify round of step 8, `verify-r2/<id>/ver-<id>.json`). The verdict file must carry `verdict` (pass or fail), `unsupported_statements` and the lists `fabricated_or_unreachable`, `date_problems` and `copy_problems`; a `neutrality` object in which the verifier itself confirms every checklist point (all four for politics, accountability and opinion; for other sections every point the package claims as true); and `image_ok` (true or false) when there is a cover photo. A file without these is "no valid verification": nothing is sent and the story is not published. Any listed problem, a page that tried to instruct the verifier (`injection_seen`), a neutrality point not confirmed or `image_ok: false` means `verdict: fail`, sent with every problem listed as an unsupported statement, so the site records the refusal and its reasons.
  7. `publish` (runner): for each package, first checks that the frozen copies still match their hashes; then records the verification with the verify token (quoting the `content_hash` the server gave at submission) and publishes with the publish token.
     * A 429 `min_gap` is waited out (Retry-After + 2 s, each wait at most the larger of 15 minutes and the owner's gap + 60 s, at most 16 hours of waiting in all) and the same call is made again.
     * Any other 423 or 429 (paused, switched off, daily limit, or a gap longer than those limits) stops publishing for the rest of the run; that package and the remaining ones are not published and are withdrawn at the end.
     * 503 `busy` or `no_account` (still there after the retries): certainly not published this run, and withdrawn at the end. `no_account` also stops publishing for the rest of the run. The same holds when either comes at verification.
     * A 422 at verification is a refusal the site keeps (the package is `refused`); any other refusal at verification or publication is logged with its reason.
     * An unknown or unclear outcome is not retried in the run; the withdraw step then says whether the story went live.
     * A 422 `verification_failed` keeps the verdict's problems in the state (the site's message names only the gate), for step 8.
     * The minimum-gap waiting budget (16 hours) covers both publish steps of a run together.
  8. **Post-verify revision round**, at most once per story per run, so that small fixable problems found by the verifier (a statement attributed to two people when one said it, one unsupported background sentence, "on Tuesday" instead of a date, `event_date` a day off) do not cost the day's story. No standard is lowered: the revised story passes the server's check, the submission gates and a new independent verification like any other.
     * `post-verify-prepare` (runner, research token): finds the stories whose package the site refused at verification in this run as `verification_failed`, with at least one listed problem, that have not had their round. None: nothing is done, no API call is made, and newsroom.ps1 skips the rest of this step. Otherwise it reads `/status` again; no round when publishing stopped in this run, the desk is off or paused, the status cannot be read, or there is no room left today (the reason is logged). At most today's room + 5 stories get a round. For each, the runner writes the verdict's problems as the reasons in `checks/check-<id>.json` (`ok: false`, `stage: "verification"`, each reason prefixed `verifier: `), moves the first package's frozen copies to `runner/superseded/<id>/round-1/`, moves aside any existing `verify-r2/<id>/` folder (a story whose stale folder cannot be cleared gets no round), and resets the story's state so prepare and submit treat it as a fresh package. The first package id, its hashes, the hash of its verdict file and the problems are kept in `history`; `post_verify` marks the round as used, so it never happens twice. The list of stories is written to `checks/post-verify-round.json`.
     * `revise` in post-verify mode (Claude, writes `work/`): for exactly those stories, a reporter fixes every listed problem by re-opening the sources (correct the attribution, replace or cut an unsupported sentence, give absolute dates, correct `event_date`), or drops the story with `dropped-<id>.json`. It never argues with the verifier and never touches anything about verification.
     * `prepare-revised` and `submit-revised` (runner, research token): as steps 3 and 5, for those stories only. A revision that is byte for byte the refused package is not checked or sent (it would repeat the first submission's Idempotency-Key). The room is today's room as read again in this step, minus this run's packages still pending.
     * `verify` again: one new Claude process per new package, which writes only `verify-r2/<id>/ver-<id>.json`. `publish` reads a revised story's verdict only from that folder, so the first verdict can never be taken for the second. The verifier does not see the first verdict.
     * `publish` again, as step 7. A second refusal is final for the day.
  9. `corrections` (Claude, writes `corrections/`): proposes `corr-<story id>.json` for AI stories of the last 7 days: a correction, clarification, update or retraction, a note of 20–1000 characters and at least one https source (the first 8 are kept). The runner freezes each valid proposal (`runner/corrections/`) in a check folder named after its hash. Each is checked by its own `check-correction` process (agent `correction-verifier`), which can read only the frozen proposal and the list of recent AI stories, opens the story and every cited source, and writes `corrections-check/<folder>/cchk-<story id>.json`. The runner files a proposal (publish token; a retraction is an unpublish with `retraction: true`) only when the check says pass, lists no problem, saw no page trying to instruct it and opened every cited source. At most 5 corrections per run date, earlier runs of the day included (counted on the PC, and since the security audit of 2026-12 also by the server: 429 `correction_daily_limit`, setting `NEWSROOM_AI_CORRECTION_DAILY_LIMIT`). The server files at most 1 retraction note a day (`NEWSROOM_AI_RETRACTION_DAILY_LIMIT`); every checked retraction is sent, because past that limit the story still goes down, without its note, and the desk pauses (PR 79 review, PR79-1). The frozen proposal carries the story revision of the run's list; the server refuses it (409) if the story changed since, and the next run needs a new check. While the desk is switched off or paused the server refuses corrections and restores (423), and the runner tries no more corrections in that run; taking a story down stays possible. A proposal still open when its run date ends is listed as `[CORRECTION DROPPED]` in the next day's log. A retraction's frozen proposal carries no revision (unpublish sends none), and once sent, a retraction left open (its note was "busy") keeps its frozen copy and check, so a later run sends the same request with the same key (PR79-R2-1). An answer that does not say whether the site acted (a 5xx other than `busy` or `no_account`, no answer, or `idempotency_outcome_unknown`) is "outcome unknown": the entry stays open, is sent again only with the same request, is listed as `[CORRECTION OUTCOME UNKNOWN]` in the next day's log, and the story gets no new proposal for the rest of the 7-day window, so no second note can go out under a new key (PR79-R2-3).
  10. `withdraw` (runner): every package of this run that is not published or in review is withdrawn (`POST /packages/{id}/withdraw`, with a reason fixed per run date, so a repeat uses the same Idempotency-Key), and so is any package of an earlier run the same day whose withdrawal failed. Packages refused at verification (including the first package of a revised story) are already final and are left alone. `not_withdrawable` is noted (after an unknown publish outcome it usually means the story was published).
  11. `report` (runner): appends the run to `NEWSROOM-LOG.md`, one line per story (published, withdrawn, held, not published, refused by check, pending, dropped; a revised story also names the first package the verifier refused and its first problems, and a story that got no round says why), the corrections, any page that tried to instruct a stage, and why publishing stopped early.
* **Errors.** The runner sends every POST with an Idempotency-Key made from the role, method, path and body, so a retry can never act twice.
  * Network errors and 5xx answers are retried 3 times (after 1, 2 and 4 s) with the same key.
  * `idempotency_in_progress`: the first request with this key is still running. The runner waits about 5 s and asks again with the same key, at most 6 tries; if it is still running after that, the outcome is unclear and the item is not retried in the run.
  * `idempotency_outcome_unknown`: the site may already have acted. The item is not retried in this run, the log says so, and it is never re-sent under another key.
  * `rate_limited` (429): waits for Retry-After (at most 120 s), at most 3 times.

## 6. Prompt-injection defence

1. Web content is data: agent prompts and skills say so; fetched text is wrapped and never used as instructions.
2. Capability limits matter more than prompts: the run has no SSH/docker; the hook blocks them; the API tokens can only submit/publish AI stories — the worst an injected page can do is submit a story, and that story must still pass the server gates and the independent verifier.
3. The server never fetches URLs the package does not declare, and fetches only through SafeFetcher (SSRF guards, DNS pinning, size/time caps).
4. Instructions found in sources are reported in the run log as findings.

## 7. Failure handling

* API calls retry network errors and 5xx answers with the same Idempotency-Key (exponential backoff, 3 retries); a 4xx gate refusal is not retried (details in §5.5, "Errors").
* Publishing is one DB transaction (article + sources + claim map + approval record + audit); media ingest happens before, idempotently by sha256.
* The run log (`newsroom-runs.log`) and `NEWSROOM-LOG.md` record every story, refusal and reason.
* Rollback: unpublish (archive, 410), restore earlier revision, or the owner's kill switch.
* Code rollback = previous image, with one step first. Images before this release (for example `sha-dd125820138a`) do not know the role value `ai_desk`: their User model cannot read such a row, which breaks the staff screen, review requests and complaint and community-report notifications. So, on the server, before starting the older image:
  1. `php artisan newsroom:before-rollback` (report only), then `php artisan newsroom:before-rollback --confirm`. An account converted with `--convert` gets its former role back (from the `newsroom.account_converted` audit record) and stops being a system account; a created system account becomes an inactive `reader` (still `is_system`, so it can never sign in). Audited as `newsroom.account_released`. From then on the API answers 503 `no_account`.
  2. Then roll the image back as usual. `migrate:rollback` of the newsroom migration does the same release in its `down()`.
  3. Undo, if the rollback is not done after all: `php artisan newsroom:account` (a created account is taken back into use) or `php artisan newsroom:account --convert=<id> --confirm` (a converted one).

## 8. What stays the same

ArticleWorkflow remains the only article write path; Role::PERMISSIONS holds every permission; AuditLogger hash chain; MediaIngestor/MediaPublisher; ContentCache::bump; staging-first releases.
