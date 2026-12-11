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
* **System identity (from feature/ai-desk):** role `ai_desk` with `is_system`, login refused, granted only `articles.create` and `articles.publish` **for its own AI stories** (never edit-any of human stories, never homepage, users, ads or newsletters). Articles carry `ai_generated=true` and a reader notice.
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

## 5. API (`/api/newsroom/v1`)

All requests: `Authorization: Bearer <token>`, JSON, `Idempotency-Key` required on every POST (stored 7 days; same key + same body → same response; same key + different body → 409). Rate limit 60/min per token.

| Method | Path | Scope | Purpose |
|---|---|---|---|
| GET | `/status` | any | desk state, limits left today, paused reason |
| GET | `/stories?since=` | `stories:read` | recent stories (titles, slugs, source URLs) for duplicate checks |
| POST | `/media` | `media:submit` | image by Wikimedia file URL (server downloads, verifies licence, runs MediaIngestor) |
| POST | `/packages` | `stories:submit` | candidate package → stored, server gates G1–G5,G7 run, returns gate report |
| POST | `/packages/{id}/verification` | `stories:verify` | verifier result (G6); must be a different token |
| POST | `/packages/{id}/publish` | `stories:publish` | publish if all gates pass (G8 automatic) |
| POST | `/stories/{id}/corrections` | `stories:correct` | correction / clarification / update (public, permanent) |
| POST | `/stories/{id}/unpublish` | `stories:unpublish` | archive (410) with reason; retraction → auto-pause |
| POST | `/stories/{id}/restore` | `stories:correct` | roll back to an earlier revision as a new revision |

Tokens are created and revoked only on the server by the owner (`php artisan newsroom:token`), shown once, stored hashed (sha256). The PC keeps them in `%USERPROFILE%\.naija-mirror\tokens\*.token` with a user-only ACL; agents never print them.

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
