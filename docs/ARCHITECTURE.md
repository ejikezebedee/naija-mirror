# Architecture and decision record

## Layout

| Area | Location |
|---|---|
| Routes | `routes/web.php` (public + auth), `routes/admin.php` (newsroom), `routes/politics.php` (political database), `routes/console.php` (commands + schedule) |
| Permissions | `app/Enums/Role.php` (role → ability matrix), Gates registered in `AppServiceProvider`, `app/Policies/ArticlePolicy.php` |
| Editorial write path | `app/Services/Editorial/ArticleWorkflow.php` — the only code that creates/updates articles |
| Rendering | `app/Services/Content/ContentRenderer.php` (+ `Renderers/`) |
| Media | `app/Services/Media/` (ingest, scan, publish) |
| SEO | `app/Services/Seo/` (schema, sitemaps, auditor, redirect validation), `ResolveRedirects` middleware |
| Analytics | `app/Services/Analytics/BotDetector.php`, `app/Jobs/SyncGoogleData.php`, `app/Services/Google/GoogleClient.php` |
| Audit | `app/Services/AuditLogger.php`, `app/Models/AuditLog.php` |
| Reader comments | `app/Http/Controllers/Public/CommentController.php`, `app/Http/Controllers/Admin/CommentModerationController.php`, `app/Services/Comments/` (`CommentGuard`, `TurnstileVerifier`, `CommentRetention`), `app/Support/CommentText.php`, `config/comments.php`, `public/assets/comments.js`, owner guide `docs/COMMENTS.md` |
| Cache | `app/Services/ContentCache.php` (versioned keys + `Cache::flexible`) |
| Politics module | `app/Models/{Country,PoliticalParty,…}`, `app/Http/Controllers/{Politics,Admin/Politics}`, `docs/modules/POLITICS.md` |

## Decisions

**ADR-1 Continue the existing app; reformat touched files to PSR-12.** The original used dense one-line PHP. Files that were changed were rewritten in standard formatting for reviewability; behaviour was preserved and the original seven tests still pass (adapted to the new helpers).

**ADR-2 Additive migrations.** The original migration is untouched; nine new migrations extend it, each with a `down()` verified by a rollback round-trip on SQLite and MariaDB 13.0.2. Legacy free-text corrections are migrated into the corrections timeline.

**ADR-3 Structured text instead of a WYSIWYG HTML editor.** Article bodies use a CommonMark subset rendered server-side with raw HTML escaped. This removes the need for an HTML sanitiser on untrusted rich HTML, works without JavaScript, diff-friendly in revisions, and is safe under a strict CSP. The newsroom gets a toolbar, image picker and server-rendered preview. Legacy plain-text articles keep `body_format=text` until an editor converts them. Trade-off: journalists see markup, not WYSIWYG.

**ADR-4 Approval bound to a content hash.** An approval records the SHA-256 of everything readers see: headline, standfirst, body, format, free-text sources, type, section, SEO title/description, illustration, lead image, the attached tag ids and the source records. Publishing requires an approval whose hash matches what will go live and whose approver neither authored the article nor changed its content since the previous approved version (determined from revision snapshots). Every review decision bumps the revision so stale forms cannot slip through. Distribution flags (featured, indexable, comments) are editor-only and do not need re-approval. (Tightened after the independent review NM-REV-1.) Edits to already-visible articles do not need re-approval by default (`NEWSROOM_APPROVAL_FOR_PUBLISHED_EDITS=false`) so corrections are fast; every edit is revisioned and audited. Set it to true for stricter control.

**ADR-5 Optimistic concurrency by compare-and-swap.** `UPDATE … WHERE id=? AND revision=?` with `revision = revision + 1`. `SELECT … FOR UPDATE` was dropped because SQLite ignores it; CAS behaves identically on both databases.

**ADR-6 Request-time visibility plus a normaliser.** Scheduled articles become public when `publish_at` (and any embargo) passes, without waiting for cron. `articles:publish-due` normalises stored status and records the event.

**ADR-7 Session revocation by epoch.** `users.session_epoch` is stored in the session at login; incrementing it ends every existing session on its next request, independent of the session driver.

**ADR-8 MFA verified before authentication.** The password step stores only a short-lived pending id; the session becomes authenticated after TOTP/recovery verification. Staff without MFA are forced to enrol before any newsroom page.

**ADR-9 Media: private staging, public derivatives.** Originals never leave the private disk. Approved images are re-encoded by GD (metadata stripped) into AVIF/WebP/JPEG at 480/800/1200/1600 px and copied to the public disk. Approval requires a clean scan (or an explicit local-only override), alt text, credit and licence.

**ADR-10 Versioned cache with stale-while-revalidate.** A single `content:version` counter is bumped on any public change; keys include it, so invalidation works on any cache store. `Cache::flexible` serves stale values while one request refreshes, preventing stampedes.

**ADR-11 Redirects only on 404.** Managed redirects are consulted by global middleware only when a GET would otherwise 404, so normal requests pay nothing. 410 entries return "Gone"; archived articles return 410 automatically.

**ADR-12 Sitemap index with id-range shards.** Shards of 10,000 ids keep each file stable and under Google's limits; news sitemap covers 48 hours / 1,000 URLs; image entries included; nothing listed while indexing is off.

**ADR-13 Analytics sources kept separate.** First-party request counts (with a heuristic automated-traffic split), Search Console and GA4 are shown side by side with definitions and freshness, never merged or estimated. Google integrations are read-only, owner-only and inactive until configured.

**ADR-14 Hash-chained audit log.** Detects tampering through the application or ad-hoc SQL; offsite JSONL exports are the defence against a full rewrite. Context keys are canonicalised because MySQL's JSON type reorders keys.

**ADR-15 Politics data: provenance before publication.** Records need an official source and a named verifier before they appear; edits clear verification. No political data is seeded or invented.

**ADR-16 First-party advertising only.** Placements show an approved image, sponsor and link with an "Advertisement" label; no third-party scripts or tracking. Networks need a separate approval and consent review.

**ADR-17 Podcast episodes are articles; audio uploads in parts.** An episode is an article of kind `podcast` with an `audio_id`, so the workflow, revisions, approvals (the audio id and episode fields are in the content hash; they are hashed only when set, so existing hashes and approvals did not change), audit, scheduling, sitemap and one-page publishing apply unchanged; `ArticleWorkflow` refuses to make a podcast public without audio. Audio files (`podcast_audios`) are immutable rows on the public disk under a UUID directory, served by nginx (Range requests), reused by sha256. Unlike images there is no private staging step: the file is public (at an unguessable URL) as soon as it is stored, which matters only for embargoed episodes. The form uploads audio in 4 MB parts because the Traefik proxy ends requests that take longer than 60 s to arrive and a 300 MB body limit on every route would invite abuse; without JavaScript the plain file field still works up to the PHP limit (16 MB). The feed (`/podcast/feed.xml`) follows Apple's RSS requirements and the Podcasting 2.0 `podcast:guid`.

**ADR-18 Reader comments: anonymous, pre-moderated until trusted, self-hosted defences.** There are no reader accounts, so a commenter is identified by a keyed HMAC of their email address (never stored or shown); the IP is stored the same way (IPv6 per /64) and cleared after 90 days. The first comment per email hash is held; once one is approved, later comments publish at once unless a rule holds them (links > `max_links`, review patterns, personal data, cross-commenter duplicate, missing proof-of-work, optional Turnstile failure, 3 reports). Refused outright: honeypot (silently), blocked patterns, bans, same-person duplicates, rate limits (1/30 s and 10/h per IP hash and per email hash, `RateLimiter`) and a bad form token. The token is `article.issued.nonce.HMAC`, rendered into every article page; it must be 3 s–6 h old, match the article and is single-use (nonce in the cache). It doubles as the proof-of-work challenge: `public/assets/comments.js` finds N with SHA-256(`token:N`) starting with 14 zero bits (WebCrypto, external script, CSP `script-src 'self'` unchanged); without JavaScript the comment is held, never refused. Bodies are plain text: direction overrides and control characters stripped, everything escaped, only http(s) URLs linked with `rel="nofollow ugc noopener noreferrer"`. Per-article closing lives in `comment_threads`, not on `articles`, so it is a moderation action outside `ArticleWorkflow` (no revision or re-approval); `comments_enabled` remains the editor's article flag. Comments are read per request and never cached, so a comment never bumps the site-wide `content:version`. Moderation actions are audited. Turnstile is coded but off (`COMMENTS_TURNSTILE`), and adds `challenges.cloudflare.com` to the CSP only when on. *Review update:* limits are reserved (counted) before the content checks run, inside one short `Cache::lock` because the file store's `increment` is read-then-write; the same text per email is claimed with `Cache::add`, and the token is consumed only just before the insert. IP is a shared signal, not a person: per-IP limits are looser than per-email ones and hold before they refuse, and same-person duplicates match the email hash only. A wider-network code (`net_hash`: IPv6 /48, IPv4 as is) keys report counting (one per comment, counted only with proof-of-work, 10 hides per network per day), the held-comment cap and `network` bans. All word, link and phone checks run on `CommentText::forChecks()` (Cf characters removed except ZWJ/ZWNJ, then NFKC). Bans are answered like a held comment. A moderator's reopen sets `comment_threads.reopened_at`, which overrides closing by age.

## Not built (deferred, needs decisions)
- Newsletter campaign sending (provider choice and approval first).
- Paid subscriptions (requires separate approval).
- Translated routes / hreflang (only after translations exist).
- WebAuthn passkeys; staff email notifications.
- Image focal-point cropping; video.
