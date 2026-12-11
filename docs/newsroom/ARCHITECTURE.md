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

Built on `feature/newsroom-api`. The routes are in `routes/api.php`, the controller is `App\Http\Controllers\Api\Newsroom\NewsroomController`, the gates are in `App\Services\Newsroom\EditorialGates` and `TextChecks`, and the settings are in `config/newsroom_api.php`.

### 5.1 Tokens and roles

Each story passes through three tokens with separate duties. On the PC no agent holds a token: a fixed runner makes every call. A token has exactly one role:

| Role (`--role`) | Scopes | Duty |
|---|---|---|
| `research` | `stories:read`, `stories:submit`, `media:submit` | submits packages (and checks them), imports images |
| `verify` | `stories:read`, `stories:verify` | records the independent verification |
| `publish` | `stories:read`, `stories:publish`, `stories:correct`, `stories:unpublish` | publishes, corrects, unpublishes, restores |

* **Creating tokens.** Only the owner creates them, on the server: `php artisan newsroom:token create <name> --role=research|verify|publish [--days=90] [--plain]`.
  * `--plain` prints the secret alone on standard output and nothing else.
  * The secret is never logged. The audit records name, role, scopes and days.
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
  * 403 `forbidden`: wrong scope, audited as `newsroom.scope_refused`.
  * 503 `no_account`: the system account is missing or switched off.
* **Rate limits.**
  * 60 requests a minute per token.
  * Failed authentications: 20 a minute per IP address. Only requests with an invalid token are counted and blocked; a valid token is never stopped by this limit.
  * Both limits answer 429 `rate_limited` with `Retry-After`.
* **Idempotency.** Every POST needs an `Idempotency-Key` header: 1–128 characters from `[A-Za-z0-9._:-]`, otherwise 400 `idempotency_key_required`. Keys are kept per token for 7 days; `newsroom:prune` runs daily at 03:35.
  * Same key, same route and same body: the stored answer is replayed with `Idempotent-Replayed: true`.
  * Same key, different body: 409 `idempotency_key_reused`.
  * Same key while the first request is still running: 409 `idempotency_in_progress`. A key left in progress for more than 5 minutes (a crashed request) is taken over by the next request with the same route and body.
  * Only 2xx and 422 answers are stored. Any other answer (401, 403, 404, 409, 423, 429, 5xx) releases the key, so it can be retried.

### 5.3 Endpoints

| Method | Path | Scope | Success | Other answers |
|---|---|---|---|---|
| GET | `/status` | any valid token | 200 | — |
| GET | `/stories?since=&ai=` | `stories:read` | 200 | 422 for a bad `since` or `ai` |
| POST | `/media` | `media:submit` | 201 new, 200 already imported | 422 `refused` or `licence`, 409 `duplicate` or `previously_rejected`, 502 `commons_unavailable` |
| POST | `/packages/check` | `stories:submit` | 200 (`ok` true or false) | 422 `too_many_sources`, 422 validation |
| POST | `/packages` | `stories:submit` | 201 `submitted` | 422 `refused` (stored), 422 `too_many_sources`, 422 validation |
| POST | `/packages/{id}/verification` | `stories:verify` | 200 `verified` | 422 `refused`, 403 `same_token`, 409 `wrong_status`, 409 `hash_mismatch`, 404 `not_found` |
| POST | `/packages/{id}/publish` | `stories:publish` | 200 `published`, 202 `review` | 422 refused, 423 `desk_disabled` or `desk_paused`, 429 `daily_limit` or `min_gap` (package `held`), 403 `same_token`, 409 `wrong_status`, 404, 503 `no_account` |
| POST | `/stories/{id}/corrections` | `stories:correct` | 201 | 403 `forbidden`, 404, 422 validation |
| POST | `/stories/{id}/unpublish` | `stories:unpublish` | 200 | 403 `forbidden` or `staff_edited`, 404, 422 validation |
| POST | `/stories/{id}/restore` | `stories:correct` | 200 | 403 `forbidden` or `staff_edited`, 404 (story or revision), 422 (validation or a revision conflict) |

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

**POST /media**
* Request: `{"file_url": "https://commons.wikimedia.org/wiki/File:…", "alt": "5–300 characters", "caption": "optional, up to 500"}`.
* The server reads the licence and author from the Commons API itself.
  * It accepts CC0, public domain, CC BY and CC BY-SA.
  * NC, ND and unknown licences: 422 `licence`, audited as `newsroom.media_refused`.
* It downloads only from `upload.wikimedia.org`, and the image then goes through MediaIngestor (scan and re-encoding). The image is approved only when the scan allows.
* The credit reads "Photo: <author>, <licence>, via Wikimedia Commons". Credit, licence, alt, caption and address are cut, multibyte-safe, to their column lengths (200, 200, 300, 500, 2048).
* A file an editor rejected is refused with 409 `previously_rejected`, matched by:
  * its Commons title, before any network call (`commons.m.`, `%20` and `_` spellings count as the same file);
  * or its sha256, after the download.
* The same bytes uploaded by a person answer 409 `duplicate`.
* Response:
```json
{"media": {"id": 7, "status": "approved", "approved": true, "licence": "CC BY-SA 4.0",
           "credit": "Photo: Jane Example, CC BY-SA 4.0, via Wikimedia Commons", "alt": "…",
           "source_url": "https://commons.wikimedia.org/wiki/File:…", "scan_status": "clean"},
 "created": true}
```

**The package** (body of `POST /packages` and `POST /packages/check`). Unknown keys are refused.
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
* `content_hash` is the sha256 of the canonical JSON of the validated package. The verification must quote it.

**POST /packages/check** is a dry run. It runs exactly the submission gates and answers 200:
```json
{"ok": false,
 "gates": {"G1": {"pass": true, "reasons": [], "grounding": {"S1": "found", "S2": "found"}}, "G2": {"pass": true, "reasons": []},
           "G3": {…}, "G4": {…}, "G5": {…}, "G7": {"pass": false, "reasons": ["the headline has 9 characters; 30 to 110 are required"]},
           "duplicate": {"pass": true, "reasons": []}},
 "reasons": ["G7: the headline has 9 characters; 30 to 110 are required"],
 "content_hash": "…64 hex…"}
```
Nothing is stored and nothing is audited. A failing check does not count toward the refusals that pause the desk.

**POST /packages** stores the package and runs G1–G5, G7 and the duplicate check. A passing package answers 201 with status `submitted`. A failing one answers 422 with status `refused`; it is stored with its report, audited, and counted toward the refusal pause.
```json
{"package": {"id": 12, "status": "submitted", "content_hash": "…", "reason": null,
             "gates": {"submission": {"passed": true, "gates": {"G1": {"pass": true, "reasons": [], "grounding": {"S1": "found", "S2": "found"}}, "…": {}}}},
             "article_id": null, "created_at": "…", "published_at": null}}
```

**POST /packages/{id}/verification** must come from a token other than the submitter's.
* Request: `{"verdict": "pass|fail", "unsupported_statements": [], "neutrality_notes": "optional", "content_hash": "…"}`.
* It answers 200 `{package}` with status `verified`, or 422 `{package}` with status `refused` when the verdict is fail or unsupported statements are listed.
* The refusals `same_token`, `wrong_status` and `hash_mismatch` are audited as `newsroom.verification_refused`.

**POST /packages/{id}/publish** has an empty body and must come from a token that neither submitted nor verified the package.
* It runs every gate again, plus G6 and the G8 checks (switch, pause, daily limit, gap). G1 does not fetch again at this stage: it requires the grounding recorded at submission and repeats it in the report.
* Response:
```json
{"outcome": "published", "package": {…, "status": "published", "gates": {"submission": {…}, "verification": {…}, "publication": {…}}},
 "article": {"id": 42, "slug": "…", "status": "published", "revision": 3, "url": "…", "ai_generated": true, "lead_media_id": 7}}
```
* Outcome `review` answers 202 (only when independent approval is switched on).
* Outcome `held` answers 423 or 429, with the package and `{"error": {"code": "desk_paused|desk_disabled|daily_limit|min_gap", "message": "…"}}`, plus `Retry-After` for 429. A held package can be published later.
* A gate failure answers 422 `{"outcome": "refused", "package": {…}}`.
* The 403 `same_token` and the other refusals under 500 are audited as `newsroom.publish_refused`.

**The story endpoints** (corrections, unpublish, restore) work only on the desk's own `ai_generated` stories. Any other story answers 403 `forbidden`, audited as `newsroom.forbidden`.

**POST /stories/{id}/corrections**
* Request: `{"type": "correction|clarification|update|editors_note|retraction", "note": "10–3000 characters"}`.
* Response, 201: `{"correction": {"id": 3, "type": "correction", "published_at": "…"}, "desk_paused": false}`.
* Corrections stay possible after a person has edited the story.

**POST /stories/{id}/unpublish**
* Request: `{"reason": "10–1000 characters", "retraction": false}`.
* The story is archived and its page answers 410.
* `retraction: true` also publishes a retraction, which pauses the desk.
* Response, 200: `{"article": {…}, "desk_paused": false}`.

**POST /stories/{id}/restore**
* Request: `{"revision_id": 5}`.
* That revision's content is restored as a new revision.
* Response, 200: `{"article": {…}}`.

**Staff edits.** Once a person has saved a content revision of an AI story, unpublish and restore answer 403 `staff_edited`, audited as `newsroom.forbidden` with reason `staff_edited`. A content revision means one of these, made by an account that is not a system account:
* a revision that changed the content hash;
* adding or removing a source;
* posting a live update.

Status-only changes do not count. `ArticleWorkflow` refuses the system account the same way, independently of the API. The reader notice "later edited by our staff" follows the same rule.

### 5.4 What the gates check at submission (and again at publication)

* **G1 sources.**
  * Every source is https, on a public host name and not blocklisted; the sources span at least 2 registrable domains.
  * At submission each page is fetched one after another through SafeFetcher (SSRF-safe), with these limits:
    * at most 2 MB per page;
    * 15 s per request;
    * 45 s for all the fetches of one package (`deadline_exceeded`);
    * HTML, feeds and plain text only.
  * Each `excerpt` must appear in the page's visible text as a contiguous run of words. Before comparing, the server:
    * removes scripts, styles, comments and the head;
    * decodes entities and applies NFKC;
    * removes invisible characters;
    * lower-cases the text and ignores punctuation.
  * A miss is reported per source as `source S2: excerpt_not_found: …`.
  * The result per source (`found`, `excerpt_not_found`, `unreachable`, `deadline_exceeded`) is stored as `gates.G1.grounding`.
* **G2 dates.**
  * The event and the sources are not dated in the future.
  * News is no older than 72 h; other kinds no older than 365 days.
  * A news package needs at least one source with `published_at` within the last 72 h.
* **G3 corroboration.** Every consequential claim cites sources on two different domains.
* **G4 figures.** Every figure, date and vague quantity in the headline, summary and body must appear in some excerpt, with the same value and unit.
  * Before the check, the server removes link addresses, bare URLs, the "Sources:" line and the AI disclosure line.
  * "5-billion" reads like "5 billion".
  * Texts are compared after NFKC, removal of invisible characters (zero-width, direction marks, soft hyphen) and conversion of non-ASCII digits.
* **G5 rights.**
  * No 12-word run is copied from any excerpt outside attributed quotations.
  * Every declared quote is under 15 words, is in its source's excerpt and names a speaker.
  * Every quoted span in the headline, summary or body is under 15 words and is part of a declared quote or found in a source's excerpt. Quoted spans are those in `"…"`, `“…”`, `„…“`, `«…»`, or in single quotes around 3 or more words; apostrophes are not quotes.
  * At most one quote per source.
  * The image (if any) is the desk's own, not rejected, freely licensed, credited and has alt text.
* **G7 metadata and links.**
  * Lengths, section, kind and slug are valid.
  * An `opinion` headline starts with "Editorial:".
  * The neutrality checklist is complete and all true for politics and accountability (with their sub-sections) and for every opinion piece.
  * The body embeds no media.
  * The body is rendered with the site's own Markdown renderer, and every `<a href>` must be one of:
    * a source address (normalised);
    * `https://` on this site's host, with or without `www.`;
    * a path on this site.
  * `javascript:`, `data:` and `vbscript:` addresses, empty, protocol-relative, `http:` and `mailto:` links are refused.
* **Duplicates.**
  * A story counts when it is published or scheduled with a publication time in the last 14 days.
  * A package counts when it is submitted, verified, held or in review and was created in the last 48 h.
  * Refused packages are ignored.
  * Addresses are compared with lower-case host, no `www.`, no fragment and no trailing slash. These parameters are dropped: `utm_*`, `fbclid`, `gclid`, `mc_cid`, `mc_eid`, `ref`, `ref_src`, `amp` and `outputType=amp`.
* **G6 (publication only).** A passing verification from a second token, bound to the current content hash; a third token publishes; neutrality is checked as in G7.

**Publishing.** Everything happens in one transaction through `ArticleWorkflow`:
1. The article is created (`ai_generated=true`, byline "The Naija Mirror Newsroom").
2. The sources are added.
3. The article moves to Published. In single-editor mode this step also records the system account's approval of that exact version.

**Audit chain.** Every audit record takes a row lock (`audit_chain_locks`, SELECT … FOR UPDATE) that lasts until its transaction commits. Writers therefore append one after another, and the hash chain cannot fork. This was tested with two sessions on MariaDB.

**Owner screen.** It lives at `/admin/newsroom-desk` and needs the permission `newsroom.ai_manage`. It shows:
* the switch, the limits and resume;
* unpublish;
* the latest packages with their gate reports;
* the token list with each token's role (no secrets).

**Deviations from the plan above:**
1. The system role holds no `articles.publish`. A separate permission, `newsroom.ai_publish`, lets it publish only its own `ai_generated` stories.
2. A package can end in `review` instead of `published` when `NEWSROOM_INDEPENDENT_APPROVAL` is true. Production runs false.
3. Three tokens per story (submit, verify, publish), enforced at authentication, at each endpoint and in G6.
4. Refused packages are stored, so the owner can read why. Checks (`/packages/check`) are not stored.
5. `unpublish` takes `retraction`.
6. `GET /stories` hides people's drafts.
7. Fact-check, live, sponsored and podcast are not allowed kinds. Opinion is allowed only as a labelled house editorial.
8. G4 also refuses vague quantities ("thousands", "most") and numbers written as words that no excerpt contains, ported from StoryChecks. This may be strict.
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
